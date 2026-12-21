<?php

namespace App\Services\Evidence\Followup;

use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\RecordFollowupCategory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * THE count of the follow-up — the one place that decides what an
 * occurrence is. Summaries, per-student lists, the detail, the alerts and the
 * Inovar message all ask here; nothing else counts these three things.
 *
 * An occurrence is one logbook row (soft-deleted rows never count) that names
 * one student and belongs to a RecordFollowupCategory, inside the window.
 * Each row counts once: two rows on the same day are two occurrences, and no
 * join here can multiply rows (enrollments is 1:1; groups, timetables and
 * lessons never enter).
 *
 * Callers pass the class ids they are ALLOWED to read; this class does not
 * authorize, it only counts what it is given.
 */
final class RecordFollowupCounter
{
    /**
     * The key of «Ocorrências disciplinares» among the panorama's indicators.
     * An indicator is a count a teacher reads, NOT a follow-up category: an
     * incident has no alert, no case, no Inovar message and no status, and
     * no severity is told apart — only the total.
     */
    public const string INCIDENTS = 'incidents';

    /** Names the indicator of a row already known to be one of the four (indicatorOccurrences). */
    public const string INDICATOR_SQL_EXPRESSION = "CASE WHEN evidence_records.kind = 'incident' THEN 'incidents' ELSE ".RecordFollowupCategory::SQL_EXPRESSION.' END';

    /**
     * `$withIncidents` widens the set to the panorama's indicators and
     * `$onlyIncidents` narrows it to the disciplinary incidents — neither is a
     * follow-up category, and neither is ever used by alerts or summaries.
     *
     * @param  list<int>  $classIds
     * @return Builder<EvidenceRecord>
     */
    public function occurrences(array $classIds, FollowupWindow $window, ?RecordFollowupCategory $category = null, ?int $enrollmentId = null, bool $withIncidents = false, bool $onlyIncidents = false): Builder
    {
        $query = EvidenceRecord::query()
            ->whereIn('evidence_records.class_id', $classIds)
            ->whereNotNull('evidence_records.enrollment_id')
            ->when($enrollmentId !== null, fn (Builder $query) => $query->where('evidence_records.enrollment_id', $enrollmentId));

        $window->applyTo($query);

        if ($onlyIncidents) {
            $query->where('evidence_records.kind', EvidenceKind::Incident->value);
        } elseif ($category !== null) {
            $category->constrain($query);
        } elseif ($withIncidents) {
            $query->where(function (Builder $any): void {
                $any->where('evidence_records.kind', EvidenceKind::Incident->value)
                    ->orWhere(fn (Builder $categories) => RecordFollowupCategory::constrainAny($categories));
            });
        } else {
            RecordFollowupCategory::constrainAny($query);
        }

        return $query;
    }

    /**
     * Students, cases and occurrences per category — every category is
     * present, zeros included.
     *
     * - `students`: distinct STUDENTS by the identity the application keeps
     *   (`enrollments.student_id`) — the same person in two classes counts
     *   once when the application knows it is the same person (a support
     *   class reuses the student; a restored backup keeps it). People are
     *   never matched by name: two regular classes imported from two class
     *   lists are two student records, and count as two.
     * - `cases`: student × class (one enrollment belongs to one class) — the
     *   rows the per-student list shows, and the unit alerts are kept by.
     * - `occurrences`: every logbook row.
     *
     * The join to `enrollments` is 1:1 and cannot multiply rows.
     *
     * @param  list<int>  $classIds
     * @return array<string, array{students: int, cases: int, occurrences: int}>
     */
    public function summary(array $classIds, FollowupWindow $window, ?int $enrollmentId = null): array
    {
        $summary = [];

        foreach (RecordFollowupCategory::cases() as $category) {
            $summary[$category->value] = ['students' => 0, 'cases' => 0, 'occurrences' => 0];
        }

        if ($classIds === []) {
            return $summary;
        }

        $rows = $this->occurrences($classIds, $window, null, $enrollmentId)
            ->join('enrollments', 'enrollments.id', '=', 'evidence_records.enrollment_id')
            ->toBase()
            ->selectRaw(RecordFollowupCategory::SQL_EXPRESSION.' as category')
            ->selectRaw('count(*) as occurrences')
            ->selectRaw('count(distinct evidence_records.enrollment_id) as cases')
            ->selectRaw('count(distinct enrollments.student_id) as students')
            ->groupByRaw(RecordFollowupCategory::SQL_EXPRESSION)
            ->get();

        foreach ($rows as $row) {
            $summary[(string) $row->category] = ['students' => (int) $row->students, 'cases' => (int) $row->cases, 'occurrences' => (int) $row->occurrences];
        }

        return $summary;
    }

    /**
     * One row per (class, enrollment) with at least one occurrence of the
     * category, unsorted — the caller orders it with the names it loads.
     *
     * @param  list<int>  $classIds
     * @param  list<int>|null  $enrollmentIds
     * @return Collection<int, array{class_id: int, enrollment_id: int, occurrences: int, first_at: string, last_at: string}>
     */
    public function perStudent(array $classIds, FollowupWindow $window, RecordFollowupCategory $category, ?array $enrollmentIds = null): Collection
    {
        if ($classIds === [] || $enrollmentIds === []) {
            return collect();
        }

        return $this->occurrences($classIds, $window, $category)
            ->when($enrollmentIds !== null, fn (Builder $query) => $query->whereIn('evidence_records.enrollment_id', $enrollmentIds))
            ->toBase()
            ->select('evidence_records.class_id', 'evidence_records.enrollment_id')
            ->selectRaw('count(*) as occurrences')
            ->selectRaw('min(evidence_records.occurred_at) as first_at')
            ->selectRaw('max(evidence_records.occurred_at) as last_at')
            ->groupBy('evidence_records.class_id', 'evidence_records.enrollment_id')
            ->get()
            ->map(fn (object $row): array => [
                'class_id' => (int) $row->class_id,
                'enrollment_id' => (int) $row->enrollment_id,
                'occurrences' => (int) $row->occurrences,
                'first_at' => (string) $row->first_at,
                'last_at' => (string) $row->last_at,
            ]);
    }

    /**
     * The occurrences of one student in one class, oldest first — the exact
     * set the detail shows, the message covers and a confirmation declares.
     *
     * @return Collection<int, EvidenceRecord>
     */
    public function caseOccurrences(int $classId, int $enrollmentId, RecordFollowupCategory $category, FollowupWindow $window): Collection
    {
        return $this->occurrences([$classId], $window, $category, $enrollmentId)
            ->orderBy('evidence_records.occurred_at')
            ->orderBy('evidence_records.id')
            ->get();
    }

    public function countFor(int $classId, int $enrollmentId, RecordFollowupCategory $category, FollowupWindow $window): int
    {
        return $this->occurrences([$classId], $window, $category, $enrollmentId)->count();
    }

    /**
     * The rows the panorama counts: the three follow-up categories plus the
     * disciplinary incidents, each row once, inside the window. The same base
     * as `occurrences` — only the kind filter widens.
     *
     * @param  list<int>  $classIds
     * @return Builder<EvidenceRecord>
     */
    public function indicatorOccurrences(array $classIds, FollowupWindow $window, ?int $enrollmentId = null): Builder
    {
        return $this->occurrences($classIds, $window, null, $enrollmentId, withIncidents: true);
    }

    /**
     * Occurrences per student and indicator (the three categories and the
     * incidents) in ONE grouped query — never one per student.
     *
     * @param  list<int>  $classIds
     * @return array<int, array<string, int>> enrollment id → indicator → count
     */
    public function indicatorCounts(array $classIds, FollowupWindow $window): array
    {
        $counts = [];

        if ($classIds === []) {
            return $counts;
        }

        $rows = $this->indicatorOccurrences($classIds, $window)
            ->toBase()
            ->select('evidence_records.enrollment_id')
            ->selectRaw(self::INDICATOR_SQL_EXPRESSION.' as indicator')
            ->selectRaw('count(*) as occurrences')
            ->groupBy('evidence_records.enrollment_id')
            ->groupByRaw(self::INDICATOR_SQL_EXPRESSION)
            ->get();

        foreach ($rows as $row) {
            $counts[(int) $row->enrollment_id][(string) $row->indicator] = (int) $row->occurrences;
        }

        return $counts;
    }

    /**
     * The disciplinary incidents of one student in one class, oldest first —
     * what the panorama's detail lists. Dates and descriptions only.
     *
     * @return Collection<int, EvidenceRecord>
     */
    public function incidentOccurrences(int $classId, int $enrollmentId, FollowupWindow $window): Collection
    {
        return $this->occurrences([$classId], $window, null, $enrollmentId, onlyIncidents: true)
            ->orderBy('evidence_records.occurred_at')
            ->orderBy('evidence_records.id')
            ->get();
    }
}
