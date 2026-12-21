<?php

namespace App\Actions\HigherEducation;

use App\Domain\HigherEducation\DecimalString;
use App\Models\Enrollment;
use App\Models\HigherEducationExamAttempt;
use App\Models\HigherEducationRegime;
use App\Models\SchoolClass;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Regista (ou corrige) uma tentativa de exame. Uma falta nunca tem
 * classificação, e a classificação nunca excede a cotação máxima do exame.
 */
class SaveHigherEducationExamAttempt
{
    /**
     * @param  array<string, mixed>  $data  Os dados validados, sem a inscrição.
     */
    public function create(SchoolClass $class, Enrollment $enrollment, array $data, User $recorder): HigherEducationExamAttempt
    {
        $this->validate($class, $data);

        return HigherEducationExamAttempt::create([
            ...$data,
            'enrollment_id' => $enrollment->id,
            'class_id' => $class->id,
            'recorded_by' => $recorder->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data  Os dados validados, sem a inscrição.
     */
    public function update(SchoolClass $class, HigherEducationExamAttempt $attempt, array $data, User $recorder): void
    {
        $this->validate($class, $data);

        $attempt->update([...$data, 'recorded_by' => $recorder->id]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function validate(SchoolClass $class, array $data): void
    {
        $regime = HigherEducationRegime::query()->where('class_id', $class->id)->firstOrFail();
        $score = $data['score'] ?? null;

        if (($data['status'] ?? null) === 'absent' && $score !== null) {
            throw ValidationException::withMessages(['score' => __('Uma falta não pode ter classificação.')]);
        }
        if ($score !== null && bccomp(DecimalString::from($score), $regime->exam_max_score, 2) > 0) {
            throw ValidationException::withMessages(['score' => __('A classificação excede a cotação máxima do exame.')]);
        }
    }
}
