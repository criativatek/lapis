<?php

namespace App\Actions\DataImports;

use App\Actions\DataImports\Concerns\ResolvesWrittenReferences;
use App\Models\Organization;
use App\Models\TimetableActivity;
use App\Models\TimetableActivityParticipant;

/**
 * Writes the `timetable_activities` tier a validated backup's plan already
 * classified (schema v17). Only rows classified `new` are ever written —
 * `existing`/`conflict`/`invalid` are all skipped, like every other writer in
 * this pipeline.
 *
 * `user_id` is the account confirming the import: the plan only classifies a
 * row `new` after proving the backup's `author_email` is that account's, so
 * nothing is ever placed in anyone else's timetable. The class is optional
 * and resolved through the classes map (new ∪ existing); an unresolved class
 * leaves the activity without one rather than losing it. Nothing here creates
 * a lesson: an activity is not a lesson.
 */
class WriteTimetableActivities
{
    use ResolvesWrittenReferences;

    /**
     * Source ulid → destination id of every activity this restore can point a
     * session at: those just created and those already there. Read by
     * `WriteTimetableActivitySessions` (schema v19), which runs after this.
     *
     * @var array<string, int>
     */
    public array $idsByUlid = [];

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, int>  $classesByUlid  new ∪ existing classes
     * @param  array<int, array<string, mixed>>  $canonical  the snapshot's activities: the participants are read from here by ulid (the plan rows never carry them)
     * @param  array<string, int>  $studentsByUlid  the students this restore wrote or found
     * @param  SupportStudentResolver|null  $resolver  the SAME instance for the whole restore: one student is created once
     */
    public function write(array $rows, array $classesByUlid, array $canonical = [], array $studentsByUlid = [], ?Organization $organization = null, ?SupportStudentResolver $resolver = null): int
    {
        $details = collect($canonical)->keyBy('ulid');
        $created = 0;
        $this->idsByUlid = [];

        foreach ($rows as $row) {
            if ($row['classification'] === 'existing' && isset($row['existing_id'])) {
                $this->idsByUlid[(string) $row['ulid']] = (int) $row['existing_id'];
            }

            if ($row['classification'] !== 'new') {
                continue;
            }

            $classUlid = $row['class_ulid'] ?? null;
            $activity = new TimetableActivity;

            $activity->forceFill([
                'ulid' => $this->writableUlid($row),
                'user_id' => $row['user_id'],
                'class_id' => $classUlid === null ? null : $this->resolveId($classUlid, $classesByUlid),
                'kind' => $row['kind'],
                'title' => $row['activity_title'],
                'day_of_week' => $row['day_of_week'],
                'starts_at' => $row['starts_at'],
                'ends_at' => $row['ends_at'],
                'starts_on' => $row['starts_on'],
                'ends_on' => $row['ends_on'],
                'numbering_enabled' => $row['numbering_enabled'] ?? false,
                'numbering_start' => $row['numbering_start'] ?? 1,
                'modality' => $row['modality'] ?? null,
                'location' => $details->get($row['ulid'])['location'] ?? null,
            ]);
            $activity->save();

            // Schema v34: the participants with their entry and exit dates. The plan only
            // classifies a row with students `new` in a personal organization.
            if ($organization !== null && $resolver !== null) {
                foreach ($details->get($row['ulid'])['participants'] ?? [] as $participant) {
                    $entry = new TimetableActivityParticipant;
                    $entry->forceFill([
                        'timetable_activity_id' => $activity->getKey(),
                        'student_id' => $resolver->resolve($participant['student'], $studentsByUlid, $organization),
                        'starts_on' => $participant['starts_on'],
                        'ends_on' => $participant['ends_on'],
                    ])->save();
                }
            }

            $this->idsByUlid[(string) $row['ulid']] = (int) $activity->getKey();
            $created++;
        }

        return $created;
    }
}
