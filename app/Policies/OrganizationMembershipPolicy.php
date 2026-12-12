<?php

namespace App\Policies;

use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\User;

class OrganizationMembershipPolicy
{
    public function remove(User $user, Organization $organization): bool
    {
        return $this->manages($user, $organization);
    }

    public function transferOwnership(User $user, Organization $organization): bool
    {
        return $this->manages($user, $organization);
    }

    public function viewReassignments(User $user, Organization $organization): bool
    {
        return $this->manages($user, $organization);
    }

    /**
     * Substituições de docentes e passagem de titularidade das turmas (product-direction §2.7):
     * iniciar, alterar e terminar é do responsável da organização, numa só habilidade — o sítio
     * onde uma delegação futura se fará, como a `reassign` dos acompanhamentos. Não depende do
     * professor ausente, e não abre ao responsável as turmas dos colegas.
     */
    public function manageSubstitutions(User $user, Organization $organization): bool
    {
        return $this->manages($user, $organization);
    }

    /** The «Retificações» list: the head of the institution the user is working in. */
    public function viewRectifications(User $user, Organization $organization): bool
    {
        return $this->manages($user, $organization);
    }

    public function requestClosure(User $user, Organization $organization): bool
    {
        return $this->manages($user, $organization);
    }

    public function cancelClosure(User $user, Organization $organization): bool
    {
        return $this->manages($user, $organization);
    }

    protected function manages(User $user, Organization $organization): bool
    {
        return $organization->type === OrganizationType::Institutional
            && $user->owns($organization);
    }
}
