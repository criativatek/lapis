<?php

namespace App\Actions\DataImports;

use App\Actions\DataImports\Concerns\ResolvesWrittenReferences;
use App\Models\AcademicCalendarException;
use App\Models\CalendarEvent;
use App\Models\LessonSequence;
use App\Models\LessonSequenceItem;
use App\Models\Organization;
use App\Models\User;

/**
 * Escreve o que BuildPersonalPlanningPlan classificou como `new` (schema v62): os acontecimentos do
 * calendário e as sequências de aulas da conta que restaura (o plano já provou que são dela), e as
 * exceções do calendário escolar dos anos que o restauro resolveu.
 *
 * Só inserção. Os textos leem-se do instantâneo canónico pelo ulid. Uma sequência volta com os passos
 * pela ordem do ficheiro (posições 1…n, como a aplicação as grava). Nenhuma aula é criada nem mudada:
 * aplicar uma sequência continua a ser um gesto do professor, e as exceções só contam para as aulas que
 * se materializarem depois.
 */
class WritePersonalPlanning
{
    use ResolvesWrittenReferences;

    /** The rows planned as `new` that, at write time, were already there (counted, never silent). */
    public int $skipped = 0;

    /**
     * @param  array<string, array<int, array<string, mixed>>>  $rows
     * @param  array<string, mixed>  $canonical
     * @param  array<string, int>  $classesByUlid
     * @param  array<string, int>  $academicYearsByUlid
     * @param  array<string, int>  $subjectsByUlid
     * @return array{calendar_events: int, academic_calendar_exceptions: int, lesson_sequences: int}
     */
    public function write(array $rows, array $canonical, Organization $organization, User $actor, array $classesByUlid, array $academicYearsByUlid, array $subjectsByUlid): array
    {
        $organizationId = (int) $organization->getKey();

        return [
            'calendar_events' => $this->events($rows['calendar_events'] ?? [], $this->details($canonical, 'calendar_events'), $classesByUlid, $organizationId, $actor),
            'academic_calendar_exceptions' => $this->exceptions($rows['academic_calendar_exceptions'] ?? [], $this->details($canonical, 'academic_calendar_exceptions'), $academicYearsByUlid, $organizationId),
            'lesson_sequences' => $this->sequences($rows['lesson_sequences'] ?? [], $this->details($canonical, 'lesson_sequences'), $academicYearsByUlid, $subjectsByUlid, $organizationId, $actor),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, array<mixed>>  $details
     * @param  array<string, int>  $classesByUlid
     */
    private function events(array $rows, array $details, array $classesByUlid, int $organizationId, User $actor): int
    {
        $created = 0;

        foreach ($this->newRows($rows) as $row) {
            $detail = $details[$row['ulid']] ?? null;

            if ($detail === null) {
                continue;
            }

            $event = new CalendarEvent;
            $event->forceFill([
                'ulid' => $this->writableUlid($row),
                'organization_id' => $organizationId,
                'user_id' => $actor->getKey(),
                'type' => $detail['type'],
                'title' => $detail['title'],
                'starts_on' => $detail['starts_on'],
                'ends_on' => $detail['ends_on'],
                'starts_at' => $detail['starts_at'],
                'ends_at' => $detail['ends_at'],
                'description' => $detail['description'],
            ])->save();

            $classIds = array_values(array_unique(array_filter(array_map(fn (string $ulid): ?int => $classesByUlid[$ulid] ?? null, $row['class_ulids'] ?? []))));

            if ($classIds !== []) {
                $event->schoolClasses()->sync($classIds);
            }

            $created++;
        }

        return $created;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, array<mixed>>  $details
     * @param  array<string, int>  $academicYearsByUlid
     */
    private function exceptions(array $rows, array $details, array $academicYearsByUlid, int $organizationId): int
    {
        $created = 0;

        foreach ($this->newRows($rows) as $row) {
            $detail = $details[$row['ulid']] ?? null;
            $yearId = $detail === null ? null : $this->resolveId($detail['academic_year_ulid'], $academicYearsByUlid);

            if ($detail === null || $yearId === null) {
                continue;
            }

            $taken = AcademicCalendarException::query()->where('academic_year_id', $yearId)->where('type', $detail['type'])
                ->whereDate('starts_on', $detail['starts_on'])->whereDate('ends_on', $detail['ends_on'])->exists();

            if ($taken) {
                $this->skipped++;

                continue;
            }

            (new AcademicCalendarException)->forceFill([
                'ulid' => $this->writableUlid($row),
                'organization_id' => $organizationId,
                'academic_year_id' => $yearId,
                'type' => $detail['type'],
                'title' => $detail['title'],
                'starts_on' => $detail['starts_on'],
                'ends_on' => $detail['ends_on'],
                'note' => $detail['note'],
                'source' => $detail['source'],
            ])->save();
            $created++;
        }

        return $created;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, array<mixed>>  $details
     * @param  array<string, int>  $academicYearsByUlid
     * @param  array<string, int>  $subjectsByUlid
     */
    private function sequences(array $rows, array $details, array $academicYearsByUlid, array $subjectsByUlid, int $organizationId, User $actor): int
    {
        $created = 0;

        foreach ($this->newRows($rows) as $row) {
            $detail = $details[$row['ulid']] ?? null;
            $yearId = $detail === null ? null : $this->resolveId($detail['academic_year_ulid'], $academicYearsByUlid);
            $subjectId = $detail === null ? null : $this->resolveId($detail['subject_ulid'], $subjectsByUlid);

            if ($detail === null || $yearId === null || $subjectId === null) {
                continue;
            }

            $sequence = new LessonSequence;
            $sequence->forceFill([
                'ulid' => $this->writableUlid($row),
                'organization_id' => $organizationId,
                'user_id' => $actor->getKey(),
                'subject_id' => $subjectId,
                'academic_year_id' => $yearId,
                'grade_level' => $detail['grade_level'],
                'name' => $detail['name'],
            ])->save();

            foreach (array_values($detail['items']) as $index => $item) {
                (new LessonSequenceItem)->forceFill([
                    'ulid' => ($row['preserve_item_ulids'] ?? true) === true ? $item['ulid'] : null,
                    'organization_id' => $organizationId,
                    'lesson_sequence_id' => $sequence->getKey(),
                    'position' => $index + 1,
                    'summary' => $item['summary'],
                    'private_notes' => $item['private_notes'],
                    'resources' => $item['resources'],
                    'homework' => $item['homework'],
                ])->save();
            }

            $created++;
        }

        return $created;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function newRows(array $rows): array
    {
        return array_values(array_filter($rows, fn (array $row): bool => ($row['classification'] ?? null) === 'new' && is_string($row['ulid'] ?? null)));
    }

    /**
     * @param  array<string, mixed>  $canonical
     * @return array<string, array<mixed>>
     */
    private function details(array $canonical, string $domain): array
    {
        $byUlid = [];

        foreach (is_array($canonical[$domain] ?? null) ? $canonical[$domain] : [] as $row) {
            if (is_array($row) && is_string($row['ulid'] ?? null)) {
                $byUlid[$row['ulid']] = $row;
            }
        }

        return $byUlid;
    }
}
