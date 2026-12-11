<?php

namespace App\Services\Classes;

use App\Models\ClassTeacher;
use App\Models\ClassTeachingEndReason;
use App\Models\ClassTeachingPeriod;
use App\Models\ClassTeachingStartReason;
use App\Models\User;
use Closure;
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

        $this->close($pivot, ClassTeachingEndReason::RoleChanged, $this->actorId, $now);
        $this->open($pivot, ClassTeachingStartReason::RoleChanged, $this->actorId, $now);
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
