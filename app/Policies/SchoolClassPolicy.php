<?php

namespace App\Policies;

use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\SchoolClass;
use App\Models\User;

/**
 * "Only my classes" (§23, the menu's central principle). Beyond tenant isolation,
 * a teacher may only see and edit classes they are assigned to (class_teachers).
 */
class SchoolClassPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, SchoolClass $class): bool
    {
        return $this->teaches($user, $class);
    }

    /**
     * The «Retificações» page of one class: the head of the INSTITUTION that owns
     * the class, whether or not they teach it. Read from the class's own
     * organization, never the user's current one; a personal account has no head.
     * Deliberately not `view`, which stays «only my classes». What may then be
     * rectified is still the classification's policy (RectificationAccess).
     */
    public function reviewRectifications(User $user, SchoolClass $class): bool
    {
        $organization = Organization::query()->findOrFail($class->organization_id);

        return $organization->type === OrganizationType::Institutional
            && $user->owns($organization);
    }

    /**
     * Retificar ou anular um momento histórico da avaliação (E08): o professor
     * responsável pela avaliação — quem leciona a turma —, e não necessariamente
     * quem o consolidou. É a ÚNICA porta para estas duas ações: quando houver
     * outros profissionais expressamente autorizados (E09), alarga-se aqui e os
     * controladores não mudam.
     */
    public function rectifyAssessmentMoments(User $user, SchoolClass $class): bool
    {
        // IGUAL A `update`, DE PROPÓSITO: guardar a pauta, criar intercalares e
        // publicar classificações (que consolidam momentos) são autorizados por
        // `update`, que inclui os observadores. Retificar e anular não podem ser
        // mais estreitos do que consolidar. A distinção entre os papéis da turma
        // na avaliação fica para a E09, que a faz aqui, de forma coerente.
        return $this->teaches($user, $class);
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, SchoolClass $class): bool
    {
        return $this->teaches($user, $class);
    }

    public function delete(User $user, SchoolClass $class): bool
    {
        // Authorization only — WHO may attempt a permanent delete. Whether the
        // class is actually archived, retention-eligible, and free of
        // pedagogical history is a business rule checked by the controller
        // (never a raw 403 — the teacher gets a readable explanation instead).
        return $class->teachers()
            ->wherePivot('role', 'owner')
            ->whereKey($user->getKey())
            ->exists();
    }

    public function archive(User $user, SchoolClass $class): bool
    {
        return $this->teaches($user, $class);
    }

    public function restore(User $user, SchoolClass $class): bool
    {
        return $this->teaches($user, $class);
    }

    public function assignTeacher(User $user, SchoolClass $class): bool
    {
        return $user->ownsCurrentOrganization()
            && $class->teachers()->doesntExist();
    }

    protected function teaches(User $user, SchoolClass $class): bool
    {
        return $class->teachers()->whereKey($user->getKey())->exists();
    }
}
