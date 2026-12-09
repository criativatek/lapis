<?php

namespace App\Policies;

use App\Models\ClassGroup;
use App\Models\SchoolClass;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Quem manda nos grupos de uma turma é quem a ensina — a mesma resposta que
 * RecurringLessonSlotPolicy e LessonPolicy já dão, e de propósito: um grupo só
 * existe para o horário, e seria incoerente que alguém pudesse criar «T1» e
 * não pudesse depois atribuí-lo a um tempo.
 *
 * A fronteira da organização não é repetida aqui: o global scope de
 * SchoolClass já a desenha, e uma turma de outra organização nunca chega a ser
 * resolvida pela rota.
 */
class ClassGroupPolicy
{
    public function viewAny(User $user, SchoolClass $schoolClass): bool
    {
        return $this->teaches($user, $schoolClass);
    }

    /** Criar, alterar e apagar grupos recusam uma turma arquivada (só se consulta). */
    public function create(User $user, SchoolClass $schoolClass): Response
    {
        return $this->writeUnlessArchived($user, $schoolClass);
    }

    public function update(User $user, ClassGroup $classGroup): Response
    {
        return $this->writeUnlessArchived($user, $classGroup->schoolClass);
    }

    public function delete(User $user, ClassGroup $classGroup): Response
    {
        return $this->writeUnlessArchived($user, $classGroup->schoolClass);
    }

    private function writeUnlessArchived(User $user, SchoolClass $schoolClass): Response
    {
        if (! $this->teachesAndWrites($user, $schoolClass)) {
            return Response::deny();
        }

        return $schoolClass->isArchived()
            ? Response::deny(SchoolClassPolicy::consultationMessage())
            : Response::allow();
    }

    protected function teaches(User $user, SchoolClass $schoolClass): bool
    {
        return $schoolClass->teachers()->whereKey($user->getKey())->exists();
    }

    /** Os observadores consultam os grupos (viewAny) mas não os alteram. */
    protected function teachesAndWrites(User $user, SchoolClass $schoolClass): bool
    {
        return $schoolClass->teachers()
            ->whereKey($user->getKey())
            ->wherePivot('role', '!=', 'observer')
            ->exists();
    }
}
