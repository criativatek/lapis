<?php

namespace App\Services\Classes;

use App\Models\ClassSubstitution;
use App\Models\ClassSubstitutionKind;
use App\Models\ClassTeacher;
use App\Models\ClassTeachingEndReason;
use App\Models\ClassTeachingPeriod;
use App\Models\ClassTeachingStartReason;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/**
 * O HISTÓRICO DA RESPONSABILIDADE POR UMA TURMA — quem o escreve e quem o lê.
 *
 * ESCREVE-SE NUM SÓ SÍTIO: os eventos do modelo pivot `ClassTeacher`. Criar a ligação abre um
 * período; apagá-la fecha o que estava em vigor; mudar o papel fecha um e abre outro. Assim,
 * qualquer caminho que associe ou desassocie um professor pela relação
 * `SchoolClass::teachers()` fica registado sem se lembrar de o pedir — criar turma, reatribuir,
 * restaurar uma cópia, sair, ser removido.
 *
 * A RAZÃO E O AUTOR vêm do caminho, que é quem os conhece, e passam por `starting()` e
 * `ending()`: valem só enquanto a operação corre e são repostos no fim, mesmo que ela falhe.
 * Um caminho que não diga nada fica com a razão `other` e sem autor — o período é registado na
 * mesma.
 *
 * NÃO É REGRA DE ACESSO. Nada aqui é lido por uma política: um período terminado é memória, e
 * «quem leciona hoje» continua a ser `class_teachers`.
 *
 * O QUE NÃO PASSA POR AQUI, e porquê não precisa: a eliminação definitiva de uma turma leva os
 * períodos dela em cascata na base de dados, como leva `class_teachers`. Um `insert` ou
 * `delete` à mão em `class_teachers` não dispara eventos — não o faças (ver `ClassTeacher`);
 * se acontecer, o fecho seguinte regista o período a partir da data da própria ligação.
 */
class ClassTeachingHistory
{
    private ?ClassTeachingStartReason $startReason = null;

    private ?ClassTeachingEndReason $endReason = null;

    private ?int $actorId = null;

    /**
     * Corre `$operation` dizendo porque começam os períodos que ela abrir, e quem praticou o ato.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $operation
     * @return TReturn
     */
    public function starting(ClassTeachingStartReason $reason, ?User $by, Closure $operation): mixed
    {
        return $this->during($reason, $this->endReason, $by, $operation);
    }

    /**
     * Corre `$operation` dizendo porque terminam os períodos que ela fechar, e quem praticou o ato.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $operation
     * @return TReturn
     */
    public function ending(ClassTeachingEndReason $reason, ?User $by, Closure $operation): mixed
    {
        return $this->during($this->startReason, $reason, $by, $operation);
    }

    /**
     * Corre `$operation` dizendo as duas razões de uma vez — para uma mudança de papel, que
     * fecha um período e abre outro (passar a titular, ficar em passagem de testemunho).
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $operation
     * @return TReturn
     */
    public function changing(ClassTeachingEndReason $end, ClassTeachingStartReason $start, ?User $by, Closure $operation): mixed
    {
        return $this->during($start, $end, $by, $operation);
    }

    /** A ligação foi criada: começa um período. */
    public function opened(ClassTeacher $pivot): void
    {
        $now = Carbon::now();

        // Um período em vigor sem ligação (alguém apagou a linha à mão) não pode ficar em vigor
        // ao lado do novo: termina aqui, com a razão genérica.
        $this->close($pivot, ClassTeachingEndReason::Other, null, $now);

        $this->open($pivot, $this->startReason ?? ClassTeachingStartReason::Other, $this->actorId, $now);
    }

    /** A ligação foi apagada: termina o período em vigor. */
    public function closed(ClassTeacher $pivot): void
    {
        $now = Carbon::now();
        $reason = $this->endReason ?? ClassTeachingEndReason::Other;

        if ($this->close($pivot, $reason, $this->actorId, $now) > 0) {
            return;
        }

        // A ligação existia sem período (foi escrita fora do modelo): regista-se o que a própria
        // ligação sabe — desde quando existia —, para que a saída não fique sem memória.
        $linkedAt = $pivot->getRawOriginal('created_at');
        $startedAt = is_string($linkedAt) && $linkedAt !== '' ? Carbon::parse($linkedAt) : $now;

        ClassTeachingPeriod::query()->create([
            'class_id' => (int) $pivot->class_id,
            'user_id' => (int) $pivot->user_id,
            'role' => (string) $pivot->getOriginal('role', $pivot->role),
            'started_at' => $startedAt->lessThanOrEqualTo($now) ? $startedAt : $now,
            'ended_at' => $now,
            'start_reason' => ClassTeachingStartReason::Other,
            'end_reason' => $reason,
            'ended_by' => $this->actorId,
        ]);
    }

    /** O papel mudou: o período com o papel anterior termina e começa outro. */
    public function roleChanged(ClassTeacher $pivot): void
    {
        $now = Carbon::now();

        // Sem razão dita pelo caminho, é só «o papel mudou».
        $this->close($pivot, $this->endReason ?? ClassTeachingEndReason::RoleChanged, $this->actorId, $now);
        $this->open($pivot, $this->startReason ?? ClassTeachingStartReason::RoleChanged, $this->actorId, $now);
    }

    /**
     * Quem lecionou por último cada turma: o período terminado mais recente de um titular ou
     * coprofessor (e os que tenham terminado no mesmo instante), com a pessoa carregada.
     *
     * Só para turmas que o chamador já filtrou pela organização — é dele o isolamento.
     *
     * @param  array<int, int|string>  $classIds
     * @return array<int, list<ClassTeachingPeriod>> por id de turma
     */
    public function lastTeachersOf(array $classIds): array
    {
        if ($classIds === []) {
            return [];
        }

        $periods = ClassTeachingPeriod::query()
            ->ended()
            ->whereIn('class_id', $classIds)
            ->whereIn('role', ClassTeachingPeriod::TEACHING_ROLES)
            ->with('user')
            ->orderByDesc('ended_at')
            ->orderByDesc('id')
            ->get();

        $latest = [];

        foreach ($periods as $period) {
            $classId = (int) $period->class_id;

            if (! isset($latest[$classId])) {
                $latest[$classId] = [$period];

                continue;
            }

            if ($period->ended_at !== null && $period->ended_at->equalTo($latest[$classId][0]->ended_at)) {
                $latest[$classId][] = $period;
            }
        }

        return $latest;
    }

    /**
     * O histórico completo da responsabilidade por cada turma, do período mais antigo ao mais
     * recente, pronto a mostrar ao responsável da organização: quem, com que papel, de quando
     * a quando e porquê. Fica completo enquanto a turma existir. Uma conta encerrada e
     * anonimizada já não identifica ninguém: sai sem nome.
     *
     * Só para turmas que o chamador já filtrou pela organização — é dele o isolamento.
     *
     * @param  array<int, int|string>  $classIds
     * @return array<int, list<array{name: string|null, role: string, started_on: string, ended_on: string|null, start_reason: string, end_reason: string|null}>> por id de turma
     */
    public function timelinesOf(array $classIds, string $timezone): array
    {
        if ($classIds === []) {
            return [];
        }

        $timelines = [];
        $substitutions = ClassSubstitution::query()->whereIn('class_id', $classIds)->whereNotNull('ended_at')->get();

        $periods = ClassTeachingPeriod::query()
            ->whereIn('class_id', $classIds)
            ->with('user')
            ->orderBy('started_at')
            ->orderBy('id')
            ->get();

        foreach ($periods as $period) {
            $timelines[(int) $period->class_id][] = [
                'name' => $period->user !== null && $period->user->anonymized_at === null ? $period->user->name : null,
                'role' => $period->roleLabel(),
                'started_on' => $period->started_at->copy()->setTimezone($timezone)->toDateString(),
                'ended_on' => $period->ended_at?->copy()->setTimezone($timezone)->toDateString(),
                'start_reason' => $period->start_reason->label(),
                'end_reason' => $this->endLabel($period, $substitutions),
            ];
        }

        return $timelines;
    }

    /**
     * Porque terminou o período. O período só guarda «a substituição terminou»; como terminou —
     * na data marcada, por decisão do responsável ou da própria pessoa — está na linha da
     * substituição, fechada na mesma operação. Sem essa linha, fica o texto genérico.
     *
     * @param  Collection<int, ClassSubstitution>  $substitutions
     */
    private function endLabel(ClassTeachingPeriod $period, Collection $substitutions): ?string
    {
        $label = $period->end_reason?->label();
        $endedAt = $period->ended_at;
        $kind = match ($period->end_reason) {
            ClassTeachingEndReason::SubstitutionEnded => ClassSubstitutionKind::Temporary,
            ClassTeachingEndReason::HandoverEnded => ClassSubstitutionKind::Handover,
            default => null,
        };

        if ($kind === null || $endedAt === null) {
            return $label;
        }

        // As duas escritas são da mesma transação, com segundos de diferença no máximo.
        $distance = fn (ClassSubstitution $substitution): float => abs($endedAt->diffInSeconds($substitution->ended_at));

        $detail = $substitutions
            ->filter(fn (ClassSubstitution $substitution): bool => (int) $substitution->class_id === (int) $period->class_id
                && (int) $substitution->user_id === (int) $period->user_id
                && $substitution->kind === $kind
                && $distance($substitution) <= 60)
            ->sortBy($distance)
            ->first()?->end_reason?->detail();

        return $detail === null ? $label : "{$label}, {$detail}";
    }

    private function open(ClassTeacher $pivot, ClassTeachingStartReason $reason, ?int $by, Carbon $now): void
    {
        ClassTeachingPeriod::query()->create([
            'class_id' => (int) $pivot->class_id,
            'user_id' => (int) $pivot->user_id,
            'role' => (string) $pivot->role,
            'started_at' => $now,
            'start_reason' => $reason,
            'started_by' => $by,
        ]);
    }

    /**
     * Termina os períodos em vigor desta pessoa nesta turma. Devolve quantos terminou.
     */
    private function close(ClassTeacher $pivot, ClassTeachingEndReason $reason, ?int $by, Carbon $now): int
    {
        $current = ClassTeachingPeriod::query()
            ->current()
            ->where('class_id', (int) $pivot->class_id)
            ->where('user_id', (int) $pivot->user_id)
            ->get();

        foreach ($current as $period) {
            $period->forceFill([
                // Nunca antes do início: um relógio que ande para trás não pode inverter o intervalo.
                'ended_at' => $period->started_at->greaterThan($now) ? $period->started_at : $now,
                'end_reason' => $reason,
                'ended_by' => $by,
            ])->save();
        }

        return $current->count();
    }

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $operation
     * @return TReturn
     */
    private function during(?ClassTeachingStartReason $start, ?ClassTeachingEndReason $end, ?User $by, Closure $operation): mixed
    {
        [$previousStart, $previousEnd, $previousActor] = [$this->startReason, $this->endReason, $this->actorId];

        $this->startReason = $start;
        $this->endReason = $end;
        $this->actorId = $by?->getKey() === null ? null : (int) $by->getKey();

        try {
            return $operation();
        } finally {
            $this->startReason = $previousStart;
            $this->endReason = $previousEnd;
            $this->actorId = $previousActor;
        }
    }
}
