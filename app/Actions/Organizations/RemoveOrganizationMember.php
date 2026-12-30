<?php

namespace App\Actions\Organizations;

use App\Actions\Accompaniments\EndAccompaniment;
use App\Actions\Sharing\CrossAccountShares;
use App\Actions\Timetable\CloseMemberSupports;
use App\Models\ClassTeachingEndReason;
use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Classes\ClassTeachingHistory;
use App\Support\HigherEducation\FirstAccess;
use App\Support\Organizations\MembershipException;
use App\Support\Sharing\InstrumentSharing;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Support\Facades\DB;

class RemoveOrganizationMember
{
    public function __construct(
        protected AuditLog $audit,
        protected CurrentOrganization $currentOrganization,
        protected EndAccompaniment $endAccompaniments,
        protected CloseMemberSupports $closeSupports,
        protected ClassTeachingHistory $teachingHistory,
        protected InstrumentSharing $sharing,
        protected CrossAccountShares $accountShares,
    ) {}

    public function remove(Organization $organization, User $actingOwner, User $target): void
    {
        $this->guard($organization, $actingOwner, $target);

        DB::transaction(function () use ($organization, $actingOwner, $target): void {
            $lockedOrganization = Organization::query()
                ->whereKey($organization->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->guard($lockedOrganization, $actingOwner, $target);

            $this->currentOrganization->runFor($lockedOrganization, function () use ($lockedOrganization, $actingOwner, $target): void {
                // A ligação sai; o período fica no histórico da responsabilidade, terminado
                // agora, com a razão e quem removeu.
                $this->teachingHistory->ending(
                    ClassTeachingEndReason::MemberRemoved,
                    $actingOwner,
                    fn () => SchoolClass::query()
                        ->whereHas('teachers', fn ($query) => $query->whereKey($target->getKey()))
                        ->get()
                        ->each(fn (SchoolClass $class) => $class->teachers()->detach($target)),
                );

                // Os acompanhamentos do membro terminam, nunca se apagam: ficam como
                // história da instituição, com a autoria original (E13, D8).
                $this->endAccompaniments->forProfessional($target, $actingOwner, 'member_removed');

                // Os apoios com alunos fecham, e as sessões ficam como história da
                // instituição (E13, D8): quem sai deixa de poder escrevê-los.
                $this->closeSupports->forMember($target, (int) $lockedOrganization->getKey());

                // As partilhas de elementos feitas e recebidas por este membro ficam retiradas de vez:
                // voltar a entrar não as reativa (InstrumentSharing).
                $this->sharing->revokeForDepartingMember($target, $actingOwner);

                // As partilhas com outras contas, À ESPERA DE RESPOSTA, de elementos desta instituição
                // terminam; as aceites ficam (as cópias são independentes).
                $this->accountShares->endPendingFromDepartingMember($target, (int) $lockedOrganization->getKey(), $actingOwner);

                $lockedOrganization->members()->detach($target);

                // Quem deixa a instituição não passa a ver a pergunta do primeiro acesso.
                FirstAccess::answered($target);

                $this->audit->record(
                    'organization.member_removed',
                    $target,
                    causer: $actingOwner,
                    summary: "{$target->name} foi removido/a da organização.",
                );
            });
        });
    }

    protected function guard(Organization $organization, User $actingOwner, User $target): void
    {
        if ($organization->type !== OrganizationType::Institutional) {
            throw MembershipException::institutionalOnly();
        }

        if (! $actingOwner->owns($organization)) {
            throw MembershipException::notOwner();
        }

        if (! $organization->members()->whereKey($target->getKey())->exists()) {
            throw MembershipException::notAMember();
        }

        if ($target->owns($organization)) {
            throw MembershipException::ownerCannotBeRemoved();
        }

        if ($target->getKey() === $actingOwner->getKey()) {
            throw MembershipException::cannotRemoveSelf();
        }
    }
}
