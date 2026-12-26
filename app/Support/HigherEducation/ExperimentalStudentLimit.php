<?php

namespace App\Support\HigherEducation;

use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\SchoolClass;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * O limite próprio do ensino superior na fase experimental: quantos estudantes distintos, com
 * inscrição ativa em unidades curriculares, cabem numa organização. É uma salvaguarda do piloto,
 * configurável (0 = sem limite) e independente do limite de alunos do plano, que não altera.
 * Sem a chave da disponibilização, não faz nada.
 */
final class ExperimentalStudentLimit
{
    /**
     * A chamar antes de uma inscrição passar a ativa, dentro da transação que a grava.
     *
     * @throws ValidationException
     */
    public function assertRoom(SchoolClass $class, ?int $studentId = null): void
    {
        $limit = (int) config('lapis.higher_education.experimental_student_limit');

        if (! SelfService::enabled() || $limit <= 0 || ! $class->academicYear?->isHigherEducation()) {
            return;
        }

        // O mesmo bloqueio da organização que serializa o limite do plano.
        Organization::query()->whereKey($class->organization_id)->lockForUpdate()->firstOrFail();

        $students = Enrollment::query()
            ->active()
            ->whereIn('class_id', DB::table('classes')
                ->join('academic_years', 'academic_years.id', '=', 'classes.academic_year_id')
                ->where('classes.organization_id', $class->organization_id)
                ->where('academic_years.education_level', 'higher')
                ->select('classes.id'));

        // Quem já está noutra unidade curricular não conta duas vezes.
        if ($studentId !== null && (clone $students)->where('student_id', $studentId)->exists()) {
            return;
        }

        if ($students->distinct()->count('student_id') >= $limit) {
            throw ValidationException::withMessages(['limit' => __(
                'Atingiu o limite de :limit estudantes do ensino superior na fase experimental. Os dados existentes são mantidos.',
                ['limit' => $limit],
            )]);
        }
    }
}
