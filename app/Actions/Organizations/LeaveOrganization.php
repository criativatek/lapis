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

class LeaveOrganization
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

    public function leave(Organization $organization, User $user): void
    {
        $this->guardInstitutional($organization);
        $this->guardMember($organization, $user);
        $this->guardNotOwner($organization, $user);

        DB::transaction(function () use ($organization, $user): void {
            $lockedOrganization = Organization::query()
                ->whereKey($organization->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->guardMember($lockedOrganization, $user);
            $this->guardNotOwner($lockedOrganization, $user);

            $this->currentOrganization->runFor($lockedOrganization, function () use ($lockedOrganization, $user): void {
                // A ligação sai; o período fica no histórico da responsabilidade, terminado
                // agora e com a razão (a ligação continua a ser a única fonte de acesso).
                $this->teachingHistory->ending(
                    ClassTeachingEndReason::MemberLeft,
                    $user,
                    fn () => SchoolClass::query()
                        ->whereHas('teachers', fn ($query) => $query->whereKey($user->getKey()))
                        ->get()
                        ->each(fn (SchoolClass $class) => $class->teachers()->detach($user)),
                );

                // Os acompanhamentos terminam, nunca se apagam: ficam como história
                // da instituição, com a autoria original (E13, D8).
                $this->endAccompaniments->forProfessional($user, $user, 'member_left');

                // Os apoios com alunos fecham, e as sessões ficam como história da
                // instituição (E13, D8): quem sai deixa de poder escrevê-los.
                $this->closeSupports->forMember($user, (int) $lockedOrganization->getKey());

                // As partilhas de elementos feitas e recebidas por este membro ficam retiradas de vez:
                // voltar a entrar não as reativa (InstrumentSharing).
                $this->sharing->revokeForDepartingMember($user, $user);

                // As partilhas com outras contas, À ESPERA DE RESPOSTA, de elementos desta instituição
                // terminam; as aceites ficam (as cópias são independentes).
                $this->accountShares->endPendingFromDepartingMember($user, (int) $lockedOrganization->getKey(), $user);

                $lockedOrganization->members()->detach($user);

                // Quem deixa a instituição não passa a ver a pergunta do primeiro acesso.
                FirstAccess::answered($user);

                $this->audit->record(
                    'organization.member_left',
                    $lockedOrganization,
                    causer: $user,
                    summary: "{$user->name} saiu da organização.",
                );
            });
        });
    }

    protected function guardInstitutional(Organization $organization): void
    {
        if ($organization->type !== OrganizationType::Institutional) {
            throw MembershipException::institutionalOnly();
        }
    }

    protected function guardMember(Organization $organization, User $user): void
    {
        if (! $organization->members()->whereKey($user->getKey())->exists()) {
            throw MembershipException::notAMember();
        }
    }

    protected function guardNotOwner(Organization $organization, User $user): void
    {
        if ($user->owns($organization)) {
            throw MembershipException::ownerCannotLeave();
        }
    }
}
