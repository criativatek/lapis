<?php

namespace App\Services\Import\Backup;

use App\Models\Lesson;
use App\Models\LessonReminder;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Import\Backup\Concerns\ResolvesBackupReferences;
use Illuminate\Support\Collection;

/**
 * Schema v24 — the plan tier for `lesson_reminders` (the teacher's personal
 * reminders on a lesson, issue #76, docs/backup-schema.md). Runs AFTER
 * `BuildLessonsPlan`, because a reminder needs its lesson restorable and, for a
 * backup ≤v23, the summary rows whose `private_notes` it converts.
 *
 * THE OWNER IS ALWAYS THE ACCOUNT THAT IMPORTS. The file is the exporter's
 * personal export and only that teacher downloads it. `owner_email` is read and
 * compared, but it never selects another account: an email inside an uploaded
 * file must not be able to plant private text in a colleague's name (the same
 * reasoning as `resolveAuthor()`). A reminder is never written with a NULL
 * owner.
 *
 * NEVER OVERWRITES: a reminder of the actor on that lesson that already holds a
 * different text is `conflict`; the same text is `existing`.
 *
 * A reminder identified by a ulid that this organization already holds for
 * another lesson or another owner is a `conflict` with a FIXED reason — the text
 * of another teacher's reminder is never read into a plan row.
 *
 * LEGACY (backup ≤v23): `lesson_summaries[].private_notes`. When the summary row
 * is restored as `new` and carries a non-empty text, that text becomes a
 * reminder of the actor on that lesson, with a fresh ulid. A v24 reminder for
 * the same lesson wins over it (the unique index is per lesson and owner).
 * A ≤v23 summary with an EMPTY `content` and only a note (what saving just the
 * note used to create, issue #183) never becomes a summary row: the lessons plan
 * hands its text over as `legacyNotes`, with the same rules and no dependence on
 * a summary being restored as `new`.
 * Nothing is ever written to the dead `lesson_summaries.private_notes` column.
 */
class BuildLessonRemindersPlan
{
    use ResolvesBackupReferences;

    /**
     * @param  array<int, array<string, mixed>>  $remindersIn
     * @param  array<int, array<string, mixed>>  $summaryRows  the classified `lesson_summaries` rows of the lessons plan
     * @param  Collection<string, array<string, mixed>>  $lessonsByUlid
     * @param  list<array{ulid: string, lesson_ulid: string, body: string}>  $legacyNotes  ≤v23 summaries that carried only a private note (never a summary row)
     * @return array{rows: array{lesson_reminders: array<int, array<string, mixed>>}}
     */
    public function build(array $remindersIn, array $summaryRows, Organization $destination, User $actor, Collection $lessonsByUlid, array $legacyNotes = []): array
    {
        $candidates = [];

        foreach ($remindersIn as $row) {
            $candidates[] = ['source' => 'reminder', 'row' => $row, 'ulid' => $row['ulid'], 'lesson_ulid' => $row['lesson_ulid']];
        }

        $coveredLessons = array_flip(array_column($remindersIn, 'lesson_ulid'));

        foreach ($summaryRows as $summary) {
            $notes = $summary['legacy_private_notes'] ?? null;

            if (($summary['classification'] ?? null) !== 'new' || ! is_string($notes) || trim($notes) === '' || isset($coveredLessons[$summary['lesson_ulid']])) {
                continue;
            }

            $candidates[] = [
                'source' => 'legacy_summary', 'ulid' => $summary['ulid'], 'lesson_ulid' => $summary['lesson_ulid'],
                'row' => ['ulid' => $summary['ulid'], 'lesson_ulid' => $summary['lesson_ulid'], 'body' => $notes, 'owner_email' => null, 'created_at' => null, 'updated_at' => null],
            ];
            $coveredLessons[$summary['lesson_ulid']] = true;
        }

        foreach ($legacyNotes as $note) {
            if (trim($note['body']) === '' || isset($coveredLessons[$note['lesson_ulid']])) {
                continue;
            }

            $candidates[] = [
                'source' => 'legacy_summary', 'ulid' => $note['ulid'], 'lesson_ulid' => $note['lesson_ulid'],
                'row' => ['ulid' => $note['ulid'], 'lesson_ulid' => $note['lesson_ulid'], 'body' => $note['body'], 'owner_email' => null, 'created_at' => null, 'updated_at' => null],
            ];
            $coveredLessons[$note['lesson_ulid']] = true;
        }

        if ($candidates === []) {
            return ['rows' => ['lesson_reminders' => []]];
        }

        $reminderUlids = collect($remindersIn)->pluck('ulid');
        $lookups = $this->ulidLookups(LessonReminder::class, $reminderUlids, $destination);

        $lessonIds = $lessonsByUlid->pluck('existing_id')->filter();
        $actorByLesson = $lessonIds->isEmpty()
            ? collect()
            : LessonReminder::query()->where('organization_id', $destination->getKey())
                ->where('user_id', $actor->getKey())
                ->whereIn('lesson_id', $lessonIds)
                ->get()
                ->keyBy('lesson_id');

        // A reminder only lands on an EXISTING lesson of a class the actor
        // teaches: a forged file naming a colleague's lesson by its ulid must not
        // leave anything attached to it (the mere presence of a reminder changes
        // how that lesson is treated — it "carries content").
        $taughtLessonIds = $lessonIds->isEmpty()
            ? collect()
            : Lesson::query()->where('organization_id', $destination->getKey())
                ->whereIn('id', $lessonIds)
                ->whereIn('class_id', SchoolClass::query()->inSchool()->taughtBy($actor)->select('id'))
                ->pluck('id')
                ->flip();

        $rows = [];

        foreach ($candidates as $candidate) {
            $row = $candidate['row'];
            $legacy = $candidate['source'] === 'legacy_summary';
            $lesson = $lessonsByUlid->get($row['lesson_ulid']);
            $lessonResolvable = $lesson !== null && in_array($lesson['classification'], ['new', 'existing'], true);

            $existingByUlid = $legacy ? null : $lookups['existing']->get($row['ulid']);

            if ($existingByUlid !== null) {
                $lessonDestinationId = ($lesson !== null && in_array($lesson['classification'], ['existing', 'conflict'], true) && isset($lesson['existing_id']))
                    ? (int) $lesson['existing_id']
                    : null;

                if ((int) $existingByUlid->user_id !== (int) $actor->getKey() || $lessonDestinationId !== (int) $existingByUlid->lesson_id) {
                    $rows[] = [
                        'ulid' => $row['ulid'], 'classification' => 'conflict',
                        'reason' => $this->t('Já existe um lembrete com esta identidade, associado a outra aula ou a outra conta.'),
                    ];

                    continue;
                }

                $diverges = $existingByUlid->body !== $row['body'];
                $rows[] = [
                    'ulid' => $row['ulid'], 'classification' => $diverges ? 'conflict' : 'existing',
                    'reason' => $diverges ? $this->conflictReason() : null, 'existing_id' => $existingByUlid->getKey(),
                ];

                continue;
            }

            if (! $lessonResolvable) {
                $rows[] = ['ulid' => $row['ulid'], 'classification' => 'invalid', 'reason' => $this->t('A aula deste lembrete não pode ser restaurada.')];

                continue;
            }

            if ($lesson['classification'] === 'existing' && isset($lesson['existing_id']) && ! $taughtLessonIds->has((int) $lesson['existing_id'])) {
                $rows[] = ['ulid' => $row['ulid'], 'classification' => 'invalid', 'reason' => $this->t('A aula deste lembrete pertence a uma turma que não leciona.')];

                continue;
            }

            if ($lesson['classification'] === 'existing' && isset($lesson['existing_id'])) {
                $match = $actorByLesson->get((int) $lesson['existing_id']);

                if ($match !== null) {
                    $diverges = $match->body !== $row['body'];
                    $rows[] = [
                        'ulid' => $row['ulid'], 'classification' => $diverges ? 'conflict' : 'existing',
                        'reason' => $diverges ? $this->conflictReason() : null, 'existing_id' => $match->getKey(),
                    ];

                    continue;
                }
            }

            $ownerMismatch = ! $legacy && is_string($row['owner_email'] ?? null) && strcasecmp($row['owner_email'], $actor->email) !== 0;

            $rows[] = [
                'ulid' => $row['ulid'], 'classification' => 'new', 'reason' => null,
                'preserve_ulid' => ! $legacy && ! $lookups['elsewhere']->has($row['ulid']),
                'lesson_ulid' => $row['lesson_ulid'], 'body' => $row['body'],
                'user_id' => $actor->getKey(),
                'created_at' => $row['created_at'], 'updated_at' => $row['updated_at'],
                'from_legacy_summary' => $legacy,
                'notice' => $ownerMismatch ? $this->t('Este lembrete foi exportado por outra conta; fica como seu, pois só quem o escreveu o pode restaurar.') : null,
            ];
        }

        return ['rows' => ['lesson_reminders' => $rows]];
    }
}
