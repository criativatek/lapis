<?php

namespace App\Services\Evidence\Followup;

use App\Models\Enrollment;
use App\Models\SchoolClass;
use Illuminate\Http\Request;

/**
 * «Registos neste período» on the student's Evolução: the SAME five indicators
 * the class panorama shows for this student, in the window the teacher chose.
 *
 * Not a second way of counting. The numbers are the student's row of
 * ClassRecordPanorama (RecordFollowupCounter + ConsolidatedAbsences), so for
 * the same student and window they are the panorama's numbers to the unit —
 * including «sem informação» (`no_data`), «não aplicável» and «fora da
 * turma» (`outside`). No ranking, no verdict, nothing sent to the AI context
 * or to the print.
 *
 * The window comes from its own query parameters (`reg_mode`, `reg_period`,
 * `reg_from`, `reg_to`), because the page already has a `period` of its own
 * (the assessment's) that this must neither read nor change.
 */
final class StudentRecordIndicators
{
    public const array KEYS = ['mode' => 'reg_mode', 'period' => 'reg_period', 'from' => 'reg_from', 'to' => 'reg_to'];

    /** The indicators, in the order the panorama shows them. */
    private const array INDICATORS = ['homework_not_done', 'missing_material', 'lateness', RecordFollowupCounter::INCIDENTS, ClassRecordPanorama::ABSENCES];

    public function __construct(private readonly ClassRecordPanorama $panorama) {}

    /**
     * @return array<string, mixed>
     */
    public function for(Request $request, SchoolClass $class, Enrollment $enrollment, bool $attendanceApplicable): array
    {
        $class->loadMissing('academicYear');
        $year = $class->academicYear;
        $resolved = FollowupWindowResolver::resolve($request, $year, self::KEYS);
        $window = $resolved->window;

        $payload = [
            'window' => [
                'mode' => $resolved->mode,
                'period' => $resolved->period?->ulid,
                'from' => $resolved->from?->format('Y-m-d'),
                'to' => $resolved->to?->format('Y-m-d'),
                'label' => $window?->label(),
                'is_current' => $resolved->periodIsCurrent,
                'needs_window' => $window === null,
                'problem' => $resolved->invalid['range'] ?? null,
                'periods' => $resolved->timeline->periods()->map(fn ($period): array => [
                    'ulid' => $period->ulid,
                    'label' => $period->label,
                    'starts_on' => $period->starts_on->format('Y-m-d'),
                    'ends_on' => $period->ends_on->format('Y-m-d'),
                ])->values()->all(),
            ],
            'indicators' => null,
            'partial' => false,
            'absence_days' => 0,
            'links' => ['panorama' => $this->panoramaHref($class, $resolved)],
        ];

        if ($window === null) {
            return $payload;
        }

        $row = collect($this->panorama->for($class, $window, $attendanceApplicable)['rows'])
            ->first(fn (array $candidate): bool => $candidate['ulid'] === $enrollment->ulid);

        $enrolledOn = $enrollment->enrolled_on->format('Y-m-d');
        $leftOn = $enrollment->left_on?->format('Y-m-d');
        $unlisted = $enrolledOn > $window->to()->toDateString() || ($leftOn !== null && $leftOn < $window->from()->toDateString())
            ? ClassRecordPanorama::OUTSIDE
            : ClassRecordPanorama::NO_DATA;
        $indicators = [];

        foreach (self::INDICATORS as $key) {
            // A student the panorama does not list (out of the class for the
            // whole window with nothing counted, or an inactive enrollment
            // with no leaving date) has nothing to read: «sem informação»,
            // never a «0».
            $count = $row['counts'][$key] ?? null;
            $state = $row['missing'][$key] ?? ($row === null ? $unlisted : ClassRecordPanorama::STATE_OK);

            if ($key === ClassRecordPanorama::ABSENCES && ! $attendanceApplicable) {
                $state = ClassRecordPanorama::NOT_APPLICABLE;
            }

            $indicators[$key] = [
                'state' => $state,
                'count' => $state === ClassRecordPanorama::STATE_OK ? (int) $count : null,
                'href' => $state === ClassRecordPanorama::STATE_OK && (int) $count > 0 ? $this->caseHref($class, $enrollment, $resolved, $key) : null,
            ];
        }

        $payload['indicators'] = $indicators;
        $payload['partial'] = (bool) ($row['partial'] ?? false);
        $payload['absence_days'] = (int) ($row['absence_days'] ?? 0);

        return $payload;
    }

    /**
     * The Registos query that reproduces this window — the same four keys the
     * panorama reads.
     *
     * @return array<string, string>
     */
    private function windowQuery(SchoolClass $class, ResolvedFollowupWindow $resolved): array
    {
        $query = ['tab' => 'panorama', 'class' => $class->ulid, 'year' => $class->academicYear->ulid];

        if ($resolved->mode === RecordConsultationScope::MODE_YEAR) {
            $query['mode'] = 'year';
        } elseif ($resolved->mode === RecordConsultationScope::MODE_RANGE) {
            $query['mode'] = 'range';

            if ($resolved->from !== null && $resolved->to !== null) {
                $query['from'] = $resolved->from->format('Y-m-d');
                $query['to'] = $resolved->to->format('Y-m-d');
            }
        } elseif ($resolved->period !== null) {
            $query['period'] = $resolved->period->ulid;
        }

        return $query;
    }

    private function panoramaHref(SchoolClass $class, ResolvedFollowupWindow $resolved): string
    {
        return route('records.index', $this->windowQuery($class, $resolved), false);
    }

    private function caseHref(SchoolClass $class, Enrollment $enrollment, ResolvedFollowupWindow $resolved, string $key): string
    {
        return route('records.index', [
            ...$this->windowQuery($class, $resolved),
            'case_class' => $class->ulid,
            'case_student' => $enrollment->ulid,
            'case_category' => $key,
        ], false);
    }
}
