<?php

namespace App\Services\Classes;

use App\Models\ClassStatus;
use App\Models\ClassSubstitution;
use App\Models\ClassSubstitutionEndReason;
use App\Models\ClassSubstitutionKind;
use App\Models\ClassTeacher;
use App\Models\ClassTeachingEndReason;
use App\Models\ClassTeachingStartReason;
use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Classes\ClassSubstitutionException;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * SUBSTITUIÇÃO DE DOCENTES NUMA TURMA de uma instituição (product-direction §2.1 e §2.7).
 *
 * NÃO CRIA PERMISSÕES NEM PAPÉIS. Um substituto é uma ligação `co_teacher` em
 * `class_teachers` — as permissões de quem leciona sem ser titular, tal como
 * `SchoolClassPolicy` já as dá —, e quem fica em passagem de testemunho é uma ligação
 * `observer` (só consulta). O que distingue essas ligações de um coprofessor ou de um
 * observador comuns é a linha de `class_substitutions`, que diz de que tipo são e até quando.
 * `class_teachers` continua a ser a única fonte de acesso: o acesso cessa quando a ligação é
 * apagada.
 *
 * O FIM EFETIVO (`ends_on`) é o último dia de acesso, inclusivo, no dia civil da organização.
 * Passado esse dia, `expireDue()` apaga a ligação. Chamam-no o comando diário
 * (`classes:end-due-substitutions`) e, para a própria pessoa, o middleware
 * `EndDueClassSubstitutions` em cada pedido autenticado — por isso o acesso cessa mesmo que o
 * agendador não corra: a pessoa não chega a fazer um pedido com a ligação fora de prazo.
 *
 * O FIM PREVISTO (`expected_end_on`) nunca retira nada: é informação e pendência.
 *
 * Tudo fica no histórico da responsabilidade (`ClassTeachingHistory`), com as razões próprias,
 * e na auditoria, só com identificadores e datas.
 */
class ClassSubstitutions
{
    public function __construct(
        protected ClassTeachingHistory $history,
        protected AuditLog $audit,
        protected CurrentOrganization $currentOrganization,
    ) {}

    /**
     * Começa uma substituição temporária: o substituto passa a lecionar a turma, hoje; o
     * titular mantém a titularidade e o acesso.
     */
    public function start(SchoolClass $class, User $substitute, ?string $expectedEndOn, ?string $endsOn, User $by): ClassSubstitution
    {
        return DB::transaction(function () use ($class, $substitute, $expectedEndOn, $endsOn, $by): ClassSubstitution {
            [$organization, $locked] = $this->lock($class);
            $today = $organization->today();

            if (! $locked->teachers()->wherePivot('role', 'owner')->exists()) {
                throw ClassSubstitutionException::classWithoutTitular();
            }

            $this->guardMember($organization, $substitute);

            if ($locked->teachers()->whereKey($substitute->getKey())->exists()) {
                throw ClassSubstitutionException::alreadyInClass();
            }

            $this->guardNotPast($today, $expectedEndOn, $endsOn);

            $this->history->starting(
                ClassTeachingStartReason::Substitution,
                $by,
                fn () => $locked->teachers()->attach($substitute, ['role' => ClassSubstitutionKind::Temporary->role()]),
            );

            $substitution = ClassSubstitution::query()->create([
                'class_id' => $locked->getKey(),
                'user_id' => $substitute->getKey(),
                'kind' => ClassSubstitutionKind::Temporary,
                'starts_on' => $today->toDateString(),
                'expected_end_on' => $expectedEndOn,
                'ends_on' => $endsOn,
                'created_by' => $by->getKey(),
            ]);

            $this->audit->record('class.substitution_started', $locked, causer: $by, properties: $this->properties($substitution));

            return $substitution;
        });
    }

    /**
     * Altera o fim previsto e o fim efetivo de uma substituição em vigor (ou só o fim efetivo
     * de uma passagem de testemunho, que o tem sempre).
     */
    public function changeDates(ClassSubstitution $substitution, ?string $expectedEndOn, ?string $endsOn, User $by): ClassSubstitution
    {
        return DB::transaction(function () use ($substitution, $expectedEndOn, $endsOn, $by): ClassSubstitution {
            $locked = ClassSubstitution::query()->whereKey($substitution->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->isCurrent()) {
                throw ClassSubstitutionException::alreadyEnded();
            }

            $class = SchoolClass::withoutGlobalScope('organization')->findOrFail($locked->class_id);
            $organization = Organization::query()->findOrFail($class->organization_id);

            if ($locked->kind === ClassSubstitutionKind::Handover) {
                $expectedEndOn = null;

                if ($endsOn === null) {
                    throw ClassSubstitutionException::handoverNeedsEnd();
                }
            }

            $this->guardNotPast($organization->today(), $expectedEndOn, $endsOn);

            $before = $this->properties($locked);
            $locked->forceFill(['expected_end_on' => $expectedEndOn, 'ends_on' => $endsOn])->save();

            $this->audit->record('class.substitution_changed', $class, causer: $by, properties: [
                ...$this->properties($locked),
                'previous_expected_end_on' => $before['expected_end_on'],
                'previous_ends_on' => $before['ends_on'],
            ]);

            return $locked;
        });
    }

    /**
     * Termina já uma substituição ou uma passagem de testemunho: a ligação é apagada e o
     * acesso cessa. `$by` nulo = ninguém (chegou o fim efetivo).
     */
    public function end(ClassSubstitution $substitution, ClassSubstitutionEndReason $reason, ?User $by): void
    {
        DB::transaction(function () use ($substitution, $reason, $by): void {
            $locked = ClassSubstitution::query()->whereKey($substitution->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->isCurrent()) {
                return;
            }

            $class = SchoolClass::withoutGlobalScope('organization')->findOrFail($locked->class_id);
            $organization = Organization::query()->findOrFail($class->organization_id);

            // Primeiro a linha, depois a ligação: quando a ligação sai, já não há substituição
            // em vigor para `linkRemoved()` fechar com a razão genérica.
            $locked->forceFill([
                'ended_at' => Carbon::now(),
                'end_reason' => $reason,
                'ended_by' => $by?->getKey(),
            ])->save();

            $this->history->ending(
                $locked->kind === ClassSubstitutionKind::Handover
                    ? ClassTeachingEndReason::HandoverEnded
                    : ClassTeachingEndReason::SubstitutionEnded,
                $by,
                fn () => $class->teachers()->detach($locked->user_id),
            );

            $this->currentOrganization->runFor($organization, function () use ($class, $locked, $by): void {
                $properties = $this->properties($locked);

                if ($by === null) {
                    $this->audit->recordWithoutCauser('class.substitution_ended', $class, properties: $properties);
                } else {
                    $this->audit->record('class.substitution_ended', $class, causer: $by, properties: $properties);
                }
            });
        });
    }

    /**
     * Passa a titularidade de uma turma que tem professor a outro membro. O anterior titular
     * sai da turma ou, com `$handoverEndsOn`, fica com acesso só de consulta até esse dia
     * (inclusivo), para a passagem de testemunho.
     */
    public function transferOwnership(SchoolClass $class, User $newOwner, ?string $handoverEndsOn, User $by): void
    {
        DB::transaction(function () use ($class, $newOwner, $handoverEndsOn, $by): void {
            [$organization, $locked] = $this->lock($class);
            $today = $organization->today();

            if (! $locked->teachers()->exists()) {
                throw ClassSubstitutionException::classWithoutTeacher();
            }

            $this->guardMember($organization, $newOwner);
            $this->guardNotPast($today, null, $handoverEndsOn);

            /** @var array<int, string> $roles */
            $roles = DB::table('class_teachers')->where('class_id', $locked->getKey())->pluck('role', 'user_id')->all();
            $newOwnerId = (int) $newOwner->getKey();

            if (($roles[$newOwnerId] ?? null) === 'owner') {
                throw ClassSubstitutionException::alreadyTitular();
            }

            $previousOwners = array_keys(array_filter($roles, fn (string $role): bool => $role === 'owner'));

            // Quem era titular: sai, ou fica a consultar por um período delimitado.
            foreach ($previousOwners as $previousId) {
                if ($handoverEndsOn === null) {
                    $this->history->ending(
                        ClassTeachingEndReason::OwnershipTransfer,
                        $by,
                        fn () => $locked->teachers()->detach($previousId),
                    );

                    continue;
                }

                $this->history->changing(
                    ClassTeachingEndReason::OwnershipTransfer,
                    ClassTeachingStartReason::Handover,
                    $by,
                    fn () => $locked->teachers()->updateExistingPivot($previousId, ['role' => ClassSubstitutionKind::Handover->role()]),
                );

                ClassSubstitution::query()->create([
                    'class_id' => $locked->getKey(),
                    'user_id' => $previousId,
                    'kind' => ClassSubstitutionKind::Handover,
                    'starts_on' => $today->toDateString(),
                    'ends_on' => $handoverEndsOn,
                    'created_by' => $by->getKey(),
                ]);
            }

            // O novo titular: se já estava na turma (substituto, coprofessor, observador), muda
            // de papel; a substituição que tivesse termina por ter passado a titular.
            if (isset($roles[$newOwnerId])) {
                $own = ClassSubstitution::query()->current()
                    ->where('class_id', $locked->getKey())
                    ->where('user_id', $newOwnerId)
                    ->first();

                $own?->forceFill([
                    'ended_at' => Carbon::now(),
                    'end_reason' => ClassSubstitutionEndReason::BecameOwner,
                    'ended_by' => $by->getKey(),
                ])->save();

                $this->history->changing(
                    match ($own?->kind) {
                        ClassSubstitutionKind::Temporary => ClassTeachingEndReason::SubstitutionEnded,
                        ClassSubstitutionKind::Handover => ClassTeachingEndReason::HandoverEnded,
                        null => ClassTeachingEndReason::RoleChanged,
                    },
                    ClassTeachingStartReason::OwnershipTransfer,
                    $by,
                    fn () => $locked->teachers()->updateExistingPivot($newOwnerId, ['role' => 'owner']),
                );
            } else {
                $this->history->starting(
                    ClassTeachingStartReason::OwnershipTransfer,
                    $by,
                    fn () => $locked->teachers()->attach($newOwner, ['role' => 'owner']),
                );
            }

            $this->audit->record('class.ownership_transferred', $locked, causer: $by, properties: [
                'to_id' => $newOwnerId,
                'from_ids' => array_map('intval', $previousOwners),
                'handover_until' => $handoverEndsOn,
            ]);
        });
    }

    /**
     * Apaga as ligações cujo fim efetivo já passou — de uma pessoa, ou de todas. Devolve
     * quantas terminou. É a ÚNICA regra de «quando cessa»: o último dia de acesso é `ends_on`,
     * no dia civil da organização da turma.
     */
    public function expireDue(?User $user = null): int
    {
        // Pré-filtro largo, pela data mais adiantada que «hoje» pode ser em qualquer fuso; a
        // decisão é tomada linha a linha, com o dia da organização.
        $candidates = ClassSubstitution::query()
            ->current()
            ->whereNotNull('ends_on')
            ->where('ends_on', '<', CarbonImmutable::now('UTC')->addDay()->toDateString())
            ->when($user !== null, fn ($query) => $query->where('user_id', $user?->getKey()))
            ->get();

        if ($candidates->isEmpty()) {
            return 0;
        }

        $timezones = DB::table('classes')
            ->join('organizations', 'organizations.id', '=', 'classes.organization_id')
            ->whereIn('classes.id', $candidates->pluck('class_id')->unique()->all())
            ->pluck('organizations.timezone', 'classes.id');

        $ended = 0;

        foreach ($candidates as $substitution) {
            $timezone = $timezones[$substitution->class_id] ?? null;

            if (! is_string($timezone) || ! $substitution->isDueOn(CarbonImmutable::now($timezone)->startOfDay())) {
                continue;
            }

            $this->end($substitution, ClassSubstitutionEndReason::Expired, null);
            $ended++;
        }

        return $ended;
    }

    /**
     * A ligação foi apagada por outro caminho (a pessoa saiu ou foi removida da organização,
     * ou a ligação foi desfeita): a substituição que a explicava deixa de estar em vigor.
     */
    public function linkRemoved(ClassTeacher $pivot): void
    {
        ClassSubstitution::query()
            ->current()
            ->where('class_id', (int) $pivot->class_id)
            ->where('user_id', (int) $pivot->user_id)
            ->update([
                'ended_at' => Carbon::now(),
                'end_reason' => ClassSubstitutionEndReason::LinkRemoved->value,
                'updated_at' => Carbon::now(),
            ]);
    }

    /**
     * Quem está ligado a cada turma, pela ordem em que entrou, com o papel por palavras: um
     * substituto não é um coprofessor, e quem está em passagem de testemunho não é um
     * observador qualquer. Uma conta encerrada e anonimizada sai sem nome.
     *
     * Só para turmas que o chamador já filtrou pela organização — é dele o isolamento.
     *
     * @param  array<int, int|string>  $classIds
     * @return array<int, list<array{id: int, name: string|null, role: string, label: string}>> por id de turma
     */
    public function teamsOf(array $classIds): array
    {
        if ($classIds === []) {
            return [];
        }

        $kinds = [];

        foreach (ClassSubstitution::query()->current()->whereIn('class_id', $classIds)->get() as $substitution) {
            $kinds[(int) $substitution->class_id][(int) $substitution->user_id] = $substitution->kind;
        }

        $teams = [];

        $links = DB::table('class_teachers')
            ->join('users', 'users.id', '=', 'class_teachers.user_id')
            ->whereIn('class_teachers.class_id', $classIds)
            ->orderBy('class_teachers.id')
            ->get(['class_teachers.class_id', 'class_teachers.role', 'users.id', 'users.name', 'users.anonymized_at']);

        foreach ($links as $link) {
            $classId = (int) $link->class_id;
            $userId = (int) $link->id;
            $role = (string) $link->role;

            $teams[$classId][] = [
                'id' => $userId,
                'name' => $link->anonymized_at === null ? (string) $link->name : null,
                'role' => $role,
                'label' => match (true) {
                    ($kinds[$classId][$userId] ?? null) === ClassSubstitutionKind::Temporary => 'Substituto(a)',
                    ($kinds[$classId][$userId] ?? null) === ClassSubstitutionKind::Handover => 'Passagem de testemunho (consulta)',
                    $role === 'owner' => 'Titular',
                    $role === 'co_teacher' => 'Coprofessor(a)',
                    default => 'Observador(a)',
                },
            ];
        }

        return $teams;
    }

    /**
     * O que quem leciona a turma vê sobre as substituições em vigor nela — `null` quando não
     * há nenhuma. Só apresentação, para a faixa do topo das páginas da turma: os professores
     * da turma com o papel por palavras («Titular», «Substituto(a)»…), e, para quem é o
     * substituto ou está em passagem de testemunho, a sua própria situação.
     *
     * @return array{mine: array{kind: string, titular: string|null, expected_end_on: string|null, ends_on: string|null}|null, team: list<array{name: string|null, role: string, self: bool}>}|null
     */
    public function noticeFor(User $user, SchoolClass $class): ?array
    {
        $current = ClassSubstitution::query()->current()->where('class_id', $class->getKey())->get();

        if ($current->isEmpty()) {
            return null;
        }

        $team = $this->teamsOf([$class->getKey()])[(int) $class->getKey()] ?? [];
        $mine = $current->firstWhere('user_id', $user->getKey());
        $titular = null;
        $shown = [];

        foreach ($team as $teacher) {
            if ($teacher['role'] === 'owner' && $titular === null) {
                $titular = $teacher['name'];
            }

            $shown[] = ['name' => $teacher['name'], 'role' => $teacher['label'], 'self' => $teacher['id'] === (int) $user->getKey()];
        }

        return [
            'mine' => $mine === null ? null : [
                'kind' => $mine->kind->value,
                'titular' => $titular,
                'expected_end_on' => $mine->expected_end_on?->toDateString(),
                'ends_on' => $mine->ends_on?->toDateString(),
            ],
            'team' => $shown,
        ];
    }

    /**
     * As turmas que esta pessoa leciona hoje em substituição, com o fim previsto e o efetivo —
     * a mesma situação que `noticeFor()` diz dentro da turma, para a lista de turmas. A
     * passagem de testemunho não entra: é consulta, não substituição.
     *
     * @return array<int, array{expected_end_on: string|null, ends_on: string|null}> por id de turma
     */
    public function substitutedBy(User $user): array
    {
        return ClassSubstitution::query()
            ->current()
            ->where('user_id', $user->getKey())
            ->where('kind', ClassSubstitutionKind::Temporary)
            ->get()
            ->mapWithKeys(fn (ClassSubstitution $substitution): array => [(int) $substitution->class_id => [
                'expected_end_on' => $substitution->expected_end_on?->toDateString(),
                'ends_on' => $substitution->ends_on?->toDateString(),
            ]])
            ->all();
    }

    /**
     * A organização e a turma, bloqueadas pela ordem de sempre (organização, depois turma),
     * e só se a turma for de uma instituição e estiver aberta.
     *
     * @return array{Organization, SchoolClass}
     */
    private function lock(SchoolClass $class): array
    {
        $organization = Organization::query()->whereKey($class->organization_id)->lockForUpdate()->firstOrFail();

        if ($organization->type !== OrganizationType::Institutional) {
            throw ClassSubstitutionException::institutionalOnly();
        }

        $locked = SchoolClass::withoutGlobalScope('organization')->whereKey($class->getKey())->lockForUpdate()->firstOrFail();

        if ($locked->isArchived() || ! in_array($locked->status, [ClassStatus::Preparation, ClassStatus::Active], true)) {
            throw ClassSubstitutionException::classNotOpen();
        }

        return [$organization, $locked];
    }

    private function guardMember(Organization $organization, User $user): void
    {
        if (! $organization->members()->whereKey($user->getKey())->exists()) {
            throw ClassSubstitutionException::notAMember();
        }
    }

    private function guardNotPast(CarbonImmutable $today, ?string ...$dates): void
    {
        foreach ($dates as $date) {
            if ($date !== null && $date < $today->toDateString()) {
                throw ClassSubstitutionException::dateInThePast();
            }
        }
    }

    /**
     * Só identificadores e datas — nunca nomes.
     *
     * @return array{substitution: string, kind: string, user_id: int, starts_on: string, expected_end_on: string|null, ends_on: string|null, end_reason: string|null}
     */
    private function properties(ClassSubstitution $substitution): array
    {
        return [
            'substitution' => $substitution->ulid,
            'kind' => $substitution->kind->value,
            'user_id' => (int) $substitution->user_id,
            'starts_on' => $substitution->starts_on->toDateString(),
            'expected_end_on' => $substitution->expected_end_on?->toDateString(),
            'ends_on' => $substitution->ends_on?->toDateString(),
            'end_reason' => $substitution->end_reason?->value,
        ];
    }
}
