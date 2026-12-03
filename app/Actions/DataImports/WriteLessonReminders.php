<?php

namespace App\Actions\DataImports;

use App\Actions\DataImports\Concerns\ResolvesWrittenReferences;
use App\Models\LessonReminder;
use Illuminate\Support\Carbon;

/**
 * Writes the `lesson_reminders` tier a validated backup's plan already
 * classified (schema v24, issue #76). Only rows classified `new` are ever
 * written. The owner (`user_id`) was fixed by the plan — the account that
 * imports — and is never NULL here.
 *
 * Runs after `WriteLessons`: each reminder points at a lesson through the map
 * that writer built (new ∪ existing).
 */
class WriteLessonReminders
{
    use ResolvesWrittenReferences;

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, int>  $lessonsByUlid
     */
    public function write(array $rows, array $lessonsByUlid, int $organizationId): int
    {
        $created = 0;

        foreach ($rows as $row) {
            if ($row['classification'] !== 'new') {
                continue;
            }

            $lessonId = $this->resolveId($row['lesson_ulid'], $lessonsByUlid);

            if ($lessonId === null || ! isset($row['user_id'])) {
                continue;
            }

            $createdAt = $this->databaseDateTime($row['created_at'] ?? null) ?? $this->databaseDateTime(now());
            $updatedAt = $this->databaseDateTime($row['updated_at'] ?? null) ?? $createdAt;

            $reminder = new LessonReminder;
            $reminder->timestamps = false;
            $reminder->forceFill([
                'ulid' => $this->writableUlid($row),
                'organization_id' => $organizationId,
                'lesson_id' => $lessonId,
                'user_id' => (int) $row['user_id'],
                'body' => $row['body'],
                'created_at' => $createdAt,
                'updated_at' => $updatedAt,
            ]);
            $reminder->save();
            $created++;
        }

        return $created;
    }

    /**
     * With `timestamps = false` nothing formats the dates on the way in, so the
     * value is handed over as a plain wall-clock time in the app's time zone —
     * the same fix as `WriteResultsAnalysisNotes`.
     */
    private function databaseDateTime(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Carbon::parse($value)->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s');
    }
}
