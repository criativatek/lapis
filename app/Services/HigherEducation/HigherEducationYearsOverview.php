<?php

namespace App\Services\HigherEducation;

use App\Models\AcademicYear;
use App\Models\EducationLevel;
use App\Models\HigherEducationRegime;
use App\Models\SchoolClass;
use App\Models\User;

/**
 * As props da lista de anos letivos do ensino superior, com as unidades
 * curriculares em que o utilizador leciona.
 */
class HigherEducationYearsOverview
{
    /**
     * @return list<array{ulid: string, label: string, starts_on: string, ends_on: string, institution_name: string|null, units: list<array<string, mixed>>}>
     */
    public function for(?User $user): array
    {
        $years = AcademicYear::query()
            ->where('education_level', EducationLevel::Higher)
            ->with(['classes' => fn ($classes) => $classes
                ->whereHas('teachers', fn ($teachers) => $teachers->whereKey($user?->getKey()))
                ->with('subject')])
            ->orderByDesc('starts_on')
            ->get();

        return array_values($years->map(fn (AcademicYear $year) => [
            'ulid' => $year->ulid,
            'label' => $year->label,
            'starts_on' => $year->starts_on->toDateString(),
            'ends_on' => $year->ends_on->toDateString(),
            'institution_name' => $year->institution_name,
            'units' => array_values($year->classes->map(fn (SchoolClass $class) => $this->unitSummary($class))->all()),
        ])->all());
    }

    /** Quantas unidades curriculares tem o utilizador no superior: as mesmas da lista de `for()`. */
    public function unitCountFor(User $user): int
    {
        return SchoolClass::query()
            ->whereHas('academicYear', fn ($years) => $years->where('education_level', EducationLevel::Higher))
            ->whereHas('teachers', fn ($teachers) => $teachers->whereKey($user->getKey()))
            ->count();
    }

    /**
     * @return array<string, mixed>
     */
    private function unitSummary(SchoolClass $class): array
    {
        return [
            'ulid' => $class->ulid,
            'name' => $class->subject->name,
            'code' => $class->subject->code,
            'label' => $class->label,
            'students_count' => $class->enrollments()->notAnnulled()->count(),
            'has_regime' => HigherEducationRegime::query()->where('class_id', $class->id)->exists(),
        ];
    }
}
