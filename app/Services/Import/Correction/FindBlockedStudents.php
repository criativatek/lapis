<?php

namespace App\Services\Import\Correction;

use App\Models\Enrollment;
use Carbon\CarbonInterface;

/**
 * Which rows of a correction import cannot be imported because the student no
 * longer attends the class and nothing proves the instrument predates the exit
 * (E09, `Enrollment::scoreRefusalFor`).
 *
 * The preview lists them and the importer leaves them out, both through this
 * one class, so the screen and the door cannot disagree. It decides nothing by
 * itself: a row is blocked exactly when RecordScores would refuse it.
 */
class FindBlockedStudents
{
    /**
     * @param  array<string, int>  $enrollmentBySourceKey  source row key => the enrollment it was matched to
     * @return list<array{source_key: string, enrollment_id: int, class_number: int|null, reason: string, message: string}>
     */
    public function for(array $enrollmentBySourceKey, ?CarbonInterface $appliedOn): array
    {
        if ($enrollmentBySourceKey === []) {
            return [];
        }

        $enrollments = Enrollment::query()
            ->whereKey(array_values(array_unique($enrollmentBySourceKey)))
            ->get()
            ->keyBy('id');

        $blocked = [];

        foreach ($enrollmentBySourceKey as $sourceKey => $enrollmentId) {
            $enrollment = $enrollments->get($enrollmentId);
            $refusal = $enrollment?->scoreRefusalFor($appliedOn);

            if ($enrollment === null || $refusal === null) {
                continue;
            }

            $blocked[] = [
                'source_key' => (string) $sourceKey,
                'enrollment_id' => (int) $enrollmentId,
                'class_number' => $enrollment->class_number,
                'reason' => $refusal->value,
                'message' => $refusal->explain($enrollment),
            ];
        }

        return $blocked;
    }
}
