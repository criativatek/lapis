<?php

namespace App\Policies;

use App\Models\RecurringLessonSlot;
use App\Models\SchoolClass;
use App\Models\User;

class RecurringLessonSlotPolicy
{
    public function create(User $user, SchoolClass $schoolClass): bool
    {
        return $this->teachesAndWrites($user, $schoolClass);
    }

    public function update(User $user, RecurringLessonSlot $recurringLessonSlot): bool
    {
        return $this->teachesAndWrites($user, $recurringLessonSlot->schoolClass);
    }

    public function delete(User $user, RecurringLessonSlot $recurringLessonSlot): bool
    {
        return $this->teachesAndWrites($user, $recurringLessonSlot->schoolClass);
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
