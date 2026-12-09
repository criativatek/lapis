<?php

namespace App\Policies;

use App\Models\RecurringLessonSlot;
use App\Models\SchoolClass;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class RecurringLessonSlotPolicy
{
    /** O horário de uma turma arquivada só se consulta: criar, alterar e apagar tempos recusam-na. */
    public function create(User $user, SchoolClass $schoolClass): Response
    {
        return $this->writeUnlessArchived($user, $schoolClass);
    }

    public function update(User $user, RecurringLessonSlot $recurringLessonSlot): Response
    {
        return $this->writeUnlessArchived($user, $recurringLessonSlot->schoolClass);
    }

    public function delete(User $user, RecurringLessonSlot $recurringLessonSlot): Response
    {
        return $this->writeUnlessArchived($user, $recurringLessonSlot->schoolClass);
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

    /** Quem leciona a turma e não é observador: o horário é dado partilhado da turma. */
    protected function teachesAndWrites(User $user, SchoolClass $schoolClass): bool
    {
        return $schoolClass->teachers()
            ->whereKey($user->getKey())
            ->wherePivot('role', '!=', 'observer')
            ->exists();
    }
}
