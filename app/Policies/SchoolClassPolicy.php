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
     * Consolidar, retificar ou anular um momento histórico da avaliação (E08):
     * o professor titular e os coprofessores. Os observadores da turma consultam
     * e comparam momentos, mas não os criam nem os alteram. É a ÚNICA porta para
     * as três ações (mesmo padrão de `LessonPolicy`): a regra fina de
     * «autorização de avaliação» — quem, entre os coprofessores, pode avaliar —
     * fica para a E09 e faz-se aqui, sem mexer nos controladores.
     */
    public function manageAssessmentMoments(User $user, SchoolClass $class): bool
    {
        return $class->teachers()
            ->whereKey($user->getKey())
            ->wherePivot('role', '!=', 'observer')
            ->exists();
    }

    /**
     * Aplicar a uma turma uma versão do perfil de avaliação (trocar o perfil, ou
     * confirmar a migração depois da pré-visualização de impacto): muda a regra
     * pela qual a turma é avaliada.
     *
     * REGRA RESTRITIVA (decisão 9.5): SÓ O PROFESSOR TITULAR da turma (papel
     * `owner` na ligação turma–professor), nas organizações pessoais e nas
     * institucionais. Os coprofessores e os observadores não; e o responsável
     * de uma instituição que não leciona a turma também não, porque abriria as
     * turmas dos colegas. A pré-visualização de impacto é a página dessa decisão
     * e usa a mesma porta.
     *
     * Numa organização PESSOAL, uma turma sem titular (nenhum professor com papel
     * `owner`) cai de volta no dono da organização, se lecionar a turma e não for
     * observador — para que nenhuma turma fique sem quem possa aplicar. Nunca
     * acontece numa turma criada pela aplicação, que nasce sempre com titular.
     *
     * Alargar esta regra numa instituição (coprofessores, o responsável, um papel
     * delegado) é uma decisão de produto por tomar e muda-se aqui, num só sítio.
     */
    public function applyProfileVersion(User $user, SchoolClass $class): bool
    {
        if ($this->isTitular($user, $class)) {
            return true;
        }

        $organization = Organization::query()->findOrFail($class->organization_id);

        return $organization->isPersonal()
            && $user->owns($organization)
            && ! $class->teachers()->wherePivot('role', 'owner')->exists()
            && $this->manageAssessmentMoments($user, $class);
    }

    protected function isTitular(User $user, SchoolClass $class): bool
    {
        return $class->teachers()
            ->whereKey($user->getKey())
            ->wherePivot('role', 'owner')
            ->exists();
    }

    /**
     * As autorizações excecionais sobre uma inscrição que já não está ativa
     * (E09): lançar avaliações após a saída, reativar a inscrição e registar a
     * data de saída.
     *
     * Quem as dá depende do contexto, e É ESTE O ÚNICO SÍTIO onde isso se diz:
     *  - organização PESSOAL: quem leciona a turma e não é observador, porque aí
     *    quem leciona é quem responde por ela;
     *  - INSTITUIÇÃO: o responsável da organização a que a turma pertence
     *    (`$user->owns()`), ensine ou não a turma — tal como em `reviewRectifications`,
     *    lido da organização da turma e não da do utilizador. Os restantes membros
     *    nunca, nem o titular da turma.
     *
     * Uma delegação futura (outro papel institucional) muda só este método;
     * não há matriz de papéis. Dar esta porta ao responsável NÃO lhe dá `view`:
     * a turma dos colegas continua fechada, e a página própria das exceções
     * mostra apenas o que é preciso para decidir.
     */
    public function grantEnrollmentExceptions(User $user, SchoolClass $class): bool
    {
        $organization = Organization::query()->findOrFail($class->organization_id);

        if ($organization->isPersonal()) {
            return $this->manageAssessmentMoments($user, $class);
        }

        return $user->owns($organization);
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
