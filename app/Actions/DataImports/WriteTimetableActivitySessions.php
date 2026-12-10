<?php

namespace App\Actions\DataImports;

use App\Actions\DataImports\Concerns\ResolvesWrittenReferences;
use App\Models\AcademicYear;
use App\Models\DiaryTag;
use App\Models\Intervention;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\TimetableActivitySession;
use App\Models\TimetableActivitySessionParticipant;
use Illuminate\Support\Collection;

/**
 * Writes the `timetable_activity_occurrences` tier a validated backup's plan
 * already classified (schema v19). Only rows classified `new` are ever written —
 * `existing`/`conflict`/`invalid` are all skipped, like every other writer in
 * this pipeline.
 *
 * Runs AFTER the activities writer: a session points at its activity through
 * the map that writer built (new ∪ existing). An activity that is not in the
 * map leaves the session an orphan, identified by the copy it carries — the
 * text is never lost for want of a block.
 *
 * `user_id` is the account confirming the import: the plan only classifies a
 * row `new` after proving the backup's `author_email` is that account's. The
 * academic year is NOT carried by the backup: it is derived exactly as when a
 * session is created — the class's year if there is one, else the organization's
 * year that contains the date. Nothing here creates a lesson, and nothing here
 * renumbers: the `session_number` the teacher saw is the one restored.
 */
class WriteTimetableActivitySessions
{
    use ResolvesWrittenReferences;

    /**
     * Schema v36 — the sessions this restore wrote or found, by the FILE's ulid (also when they
     * were written under a fresh one): the observations of the individual goals point at them.
     *
     * @var array<string, int>
     */
    public array $writtenByUlid = [];

    /**
     * Schema v37 — the personal diary tags this restore wrote or found, by the FILE's ulid
     * (WriteDiaryTags runs first). A system tag is resolved by its stable code.
     *
     * @var array<string, int>
     */
    public array $diaryTagsByUlid = [];

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, int>  $classesByUlid  new ∪ existing classes
     * @param  array<string, int>  $activitiesByUlid  new ∪ existing activities
     * @param  array<int, array<string, mixed>>  $canonical  the snapshot's sessions: the diary and the per-student lines are read from here by ulid (the plan rows never carry them)
     * @param  array<string, int>  $studentsByUlid  the students this restore wrote or found
     * @param  SupportStudentResolver|null  $resolver  the SAME instance for the whole restore: one student is created once
     */
    public function write(array $rows, array $classesByUlid, array $activitiesByUlid, array $canonical = [], array $studentsByUlid = [], ?Organization $organization = null, ?SupportStudentResolver $resolver = null): int
    {
        $created = 0;
        $details = collect($canonical)->keyBy('ulid');
        /** @var array<string, int> $idsByUlid */
        $idsByUlid = [];
        /** @var array<int, string> $rescheduledFrom */
        $rescheduledFrom = [];

        foreach ($rows as $row) {
            if ($row['classification'] === 'existing' && isset($row['existing_id'])) {
                $this->writtenByUlid[(string) $row['ulid']] = (int) $row['existing_id'];
            }

            if ($row['classification'] !== 'new') {
                continue;
            }

            $classId = $this->resolveId($row['class_ulid'] ?? null, $classesByUlid);
            $session = new TimetableActivitySession;

            $detail = $details->get($row['ulid']) ?? [];
            $participants = $organization === null || $resolver === null ? [] : ($detail['participants'] ?? []);

            $session->forceFill([
                'ulid' => $this->writableUlid($row),
                'user_id' => $row['user_id'],
                'timetable_activity_id' => $this->resolveId($row['activity_ulid'] ?? null, $activitiesByUlid),
                'activity_kind' => $row['activity_kind'],
                'activity_title' => $row['activity_title'],
                'class_id' => $classId,
                'academic_year_id' => $this->academicYearId($classId, (string) $row['occurs_on']),
                'occurs_on' => $row['occurs_on'],
                'starts_at' => $row['starts_at'],
                'ends_at' => $row['ends_at'],
                // `has_participants` BEFORE `summary`: it decides whether the text is stored enciphered.
                'has_participants' => $participants !== [],
                'summary' => $participants === [] ? $row['summary'] : ($detail['summary'] ?? null),
                'status' => $row['status'],
                'session_number' => $row['sequence_number'],
                // Schema v34 — the intervention diary.
                'duration_minutes' => $detail['duration_minutes'] ?? null,
                'next_steps' => $detail['next_steps'] ?? null,
                'share_next_steps' => $detail['share_next_steps'] ?? false,
                'not_held_reason' => $detail['not_held_reason'] ?? null,
            ]);
            $session->save();
            $created++;
            $idsByUlid[(string) $row['ulid']] = (int) $session->getKey();
            $this->writtenByUlid[(string) $row['ulid']] = (int) $session->getKey();

            if (($detail['rescheduled_from_ulid'] ?? null) !== null) {
                $rescheduledFrom[(int) $session->getKey()] = (string) $detail['rescheduled_from_ulid'];
            }

            if ($organization !== null && $resolver !== null) {
                foreach ($participants as $participant) {
                    $line = new TimetableActivitySessionParticipant;
                    $line->forceFill([
                        'timetable_activity_session_id' => $session->getKey(),
                        'student_id' => $resolver->resolve($participant['student'], $studentsByUlid, $organization),
                        'presence' => $participant['presence'],
                        'observation' => $participant['observation'],
                        'share_with_class_teachers' => $participant['share'],
                        // Schema v37 — the qualitative appraisal (absent in a backup ≤36).
                        'appraisal' => $participant['appraisal'] ?? null,
                    ])->save();
                }

                // The link to the measures: kept only where the measure exists here.
                $measureIds = Intervention::query()->whereIn('ulid', $detail['intervention_ulids'] ?? [])->pluck('id')->all();

                if ($measureIds !== [] && $participants !== []) {
                    $session->interventions()->sync($measureIds);
                }
            }
        }

        // Schema v37 — the diary tags of the sessions written here: the system ones by code, the
        // exporter's own through the map WriteDiaryTags built. Nothing is guessed.
        $this->attachTags($details, $idsByUlid);

        // A rescheduled session points at the one it came from — written in this same
        // restore. The link is dropped when the original was not (never guessed).
        foreach ($rescheduledFrom as $sessionId => $originalUlid) {
            if (isset($idsByUlid[$originalUlid])) {
                TimetableActivitySession::query()->whereKey($sessionId)->update(['rescheduled_from_id' => $idsByUlid[$originalUlid]]);
            }
        }

        return $created;
    }

    /**
     * @param  Collection<string, array<string, mixed>>  $details
     * @param  array<string, int>  $idsByUlid  sessions written here, by the file's ulid
     */
    private function attachTags(Collection $details, array $idsByUlid): void
    {
        $codes = [];

        foreach ($idsByUlid as $fileUlid => $sessionId) {
            foreach ((array) ($details->get($fileUlid)['system_tag_codes'] ?? []) as $code) {
                $codes[(string) $code] = true;
            }
        }

        $system = $codes === [] ? collect() : DiaryTag::query()->whereNull('user_id')->whereIn('code', array_keys($codes))->pluck('id', 'code');

        foreach ($idsByUlid as $fileUlid => $sessionId) {
            $detail = $details->get($fileUlid) ?? [];
            $ids = [];

            foreach ((array) ($detail['system_tag_codes'] ?? []) as $code) {
                if ($system->has((string) $code)) {
                    $ids[] = (int) $system->get((string) $code);
                }
            }

            foreach ((array) ($detail['tag_ulids'] ?? []) as $ulid) {
                if (isset($this->diaryTagsByUlid[(string) $ulid])) {
                    $ids[] = $this->diaryTagsByUlid[(string) $ulid];
                }
            }

            if ($ids !== []) {
                TimetableActivitySession::query()->whereKey($sessionId)->firstOrFail()->tags()->syncWithoutDetaching(array_values(array_unique($ids)));
            }
        }
    }

    private function academicYearId(?int $classId, string $date): ?int
    {
        if ($classId !== null) {
            $classYear = SchoolClass::query()->whereKey($classId)->value('academic_year_id');

            if ($classYear !== null) {
                return (int) $classYear;
            }
        }

        return AcademicYear::containing($date)?->getKey();
    }
}
