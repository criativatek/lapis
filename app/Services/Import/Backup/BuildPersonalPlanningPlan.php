<?php

namespace App\Services\Import\Backup;

use App\Models\AcademicCalendarException;
use App\Models\AcademicYear;
use App\Models\CalendarEvent;
use App\Models\LessonSequence;
use App\Models\LessonSequenceItem;
use App\Models\Organization;
use App\Models\User;
use App\Services\Import\Backup\Concerns\ResolvesBackupReferences;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Schema v62 — o plano do calendário e das sequências: os acontecimentos do calendário e as sequências
 * de aulas do exportador, e as exceções do calendário escolar (feriados, interrupções, dias não
 * letivos) dos anos que o ficheiro leva.
 *
 * O QUE É PESSOAL VOLTA SÓ PARA A MESMA CONTA (como os descritores e os lembretes): um acontecimento
 * ou uma sequência de outra conta fica `invalid`, com o motivo.
 *
 * AS EXCEÇÕES SÃO A ESTRUTURA DO ANO, como os períodos: gere-as quem gere o ano (o responsável da
 * organização). Só entram quando quem restaura é o responsável do destino, num ano que o restauro
 * cria ou num ano que ainda pode ser editado, e sempre dentro das datas do ano. Uma exceção com o
 * mesmo tipo e as mesmas datas de uma que o ano já tem é `existing`.
 *
 * Só inserção, como todo o restauro: nada do que o destino já tem é alterado.
 */
class BuildPersonalPlanningPlan
{
    use ResolvesBackupReferences;

    /**
     * @param  array<string, mixed>  $canonical
     * @param  Collection<string, array<string, mixed>>  $classesByUlid
     * @param  array<int, array<string, mixed>>  $academicYearRows  the plan rows of the academic years
     * @param  array<int, array<string, mixed>>  $subjectRows  the plan rows of the subjects
     * @return array{rows: array{calendar_events: list<array<string, mixed>>, academic_calendar_exceptions: list<array<string, mixed>>, lesson_sequences: list<array<string, mixed>>}}
     */
    public function build(array $canonical, Organization $destination, User $actor, Collection $classesByUlid, array $academicYearRows, array $subjectRows): array
    {
        $yearsByUlid = $this->byUlid($academicYearRows);
        $subjectsByUlid = $this->byUlid($subjectRows);
        $fileYears = collect(is_array($canonical['academic_years'] ?? null) ? $canonical['academic_years'] : [])->filter(fn (mixed $row): bool => is_array($row))->keyBy('ulid');

        return ['rows' => [
            'calendar_events' => $this->events($this->list($canonical['calendar_events'] ?? []), $destination, $actor, $classesByUlid),
            'academic_calendar_exceptions' => $this->exceptions($this->list($canonical['academic_calendar_exceptions'] ?? []), $destination, $actor, $yearsByUlid, $fileYears),
            'lesson_sequences' => $this->sequences($this->list($canonical['lesson_sequences'] ?? []), $destination, $actor, $yearsByUlid, $subjectsByUlid),
        ]];
    }

    /**
     * @param  list<array<string, mixed>>  $rowsIn
     * @param  Collection<string, array<string, mixed>>  $classesByUlid
     * @return list<array<string, mixed>>
     */
    private function events(array $rowsIn, Organization $destination, User $actor, Collection $classesByUlid): array
    {
        if ($rowsIn === []) {
            return [];
        }

        $lookups = $this->ulidLookups(CalendarEvent::class, collect($rowsIn)->pluck('ulid'), $destination);
        $mine = CalendarEvent::query()->where('organization_id', $destination->getKey())->where('user_id', $actor->getKey())->get()
            ->keyBy(fn (CalendarEvent $event): string => $this->eventKey($event->type->value, $event->title, $event->starts_on->toDateString(), $event->ends_on->toDateString()));

        return array_map(function (array $row) use ($lookups, $mine, $classesByUlid, $actor): array {
            if ($this->resolveAuthor($row['author_email'] ?? null, $actor) === null) {
                return $this->invalid($row, $this->t('Este acontecimento do calendário é de outra conta e não é restaurado: cada professor tem o seu calendário.'));
            }

            $existing = $lookups['existing']->get($row['ulid']);

            if ($existing instanceof CalendarEvent && (int) $existing->user_id === (int) $actor->getKey()) {
                return $this->sameEvent($existing, $row) ? $this->existing($row, $existing) : $this->conflict($row, $existing, $this->t('Este acontecimento já existe no seu calendário, com outros dados. Fica o que está na conta.'));
            }

            $match = $mine->get($this->eventKey($row['type'], $row['title'], $row['starts_on'], $row['ends_on']));

            if ($match instanceof CalendarEvent) {
                return $this->sameEvent($match, $row) ? $this->existing($row, $match) : $this->conflict($row, $match, $this->t('Já tem no calendário um acontecimento com este título e estas datas, com outros dados. Fica o que está na conta.'));
            }

            $classUlids = array_values(array_filter($row['class_ulids'], fn (string $ulid): bool => in_array($classesByUlid->get($ulid)['classification'] ?? null, ['new', 'existing'], true)));
            $dropped = count($row['class_ulids']) - count($classUlids);

            return [
                'ulid' => $row['ulid'], 'classification' => 'new', 'reason' => null,
                'preserve_ulid' => ! $existing instanceof CalendarEvent && ! $lookups['elsewhere']->has($row['ulid']),
                'class_ulids' => $classUlids,
                'warning' => $dropped > 0 ? $this->t('Restaurado sem a ligação a :count turma(s) que não vêm neste restauro.', ['count' => (string) $dropped]) : null,
            ];
        }, $rowsIn);
    }

    /**
     * @param  list<array<string, mixed>>  $rowsIn
     * @param  array<string, array<string, mixed>>  $yearsByUlid
     * @param  Collection<array-key, mixed>  $fileYears
     * @return list<array<string, mixed>>
     */
    private function exceptions(array $rowsIn, Organization $destination, User $actor, array $yearsByUlid, Collection $fileYears): array
    {
        if ($rowsIn === []) {
            return [];
        }

        $lookups = $this->ulidLookups(AcademicCalendarException::class, collect($rowsIn)->pluck('ulid'), $destination);
        $existingYearIds = collect($yearsByUlid)->filter(fn (array $year): bool => ($year['classification'] ?? null) === 'existing' && isset($year['existing_id']))->pluck('existing_id')->map(fn (mixed $id): int => (int) $id);
        $existingYears = AcademicYear::query()->whereIn('id', $existingYearIds)->get()->keyBy('id');
        $byKey = AcademicCalendarException::query()->whereIn('academic_year_id', $existingYearIds)->get()
            ->keyBy(fn (AcademicCalendarException $exception): string => "{$exception->academic_year_id}:{$exception->type->value}:{$exception->starts_on->toDateString()}:{$exception->ends_on->toDateString()}");
        $owner = $actor->owns($destination);

        return array_map(function (array $row) use ($lookups, $yearsByUlid, $existingYears, $byKey, $fileYears, $owner): array {
            $base = ['year_ulid' => $row['academic_year_ulid']];
            $existing = $lookups['existing']->get($row['ulid']);

            if ($existing instanceof AcademicCalendarException) {
                return $base + $this->existing($row, $existing);
            }

            $year = $yearsByUlid[$row['academic_year_ulid']] ?? null;
            $classification = $year['classification'] ?? null;

            if (! in_array($classification, ['new', 'existing'], true)) {
                return $base + $this->invalid($row, $this->t('O ano letivo desta exceção do calendário não pode ser restaurado.'));
            }

            if (! $owner) {
                return $base + $this->invalid($row, $this->t('O calendário escolar desta organização é gerido pelo responsável: esta exceção não é restaurada.'));
            }

            if ($classification === 'existing') {
                $destinationYear = $existingYears->get((int) ($year['existing_id'] ?? 0));

                if (! $destinationYear instanceof AcademicYear) {
                    return $base + $this->invalid($row, $this->t('O ano letivo desta exceção do calendário não pode ser restaurado.'));
                }

                $match = $byKey->get("{$destinationYear->getKey()}:{$row['type']}:{$row['starts_on']}:{$row['ends_on']}");

                if ($match instanceof AcademicCalendarException) {
                    return $base + $this->existing($row, $match);
                }

                if (! $destinationYear->isEditable()) {
                    return $base + $this->invalid($row, $this->t('O ano letivo desta exceção já não pode ser alterado nesta conta: a exceção não é restaurada.'));
                }

                [$startsOn, $endsOn] = [$destinationYear->starts_on->toDateString(), $destinationYear->ends_on->toDateString()];
            } else {
                $fileYear = $fileYears->get($row['academic_year_ulid']);
                [$startsOn, $endsOn] = [(string) ($fileYear['starts_on'] ?? ''), (string) ($fileYear['ends_on'] ?? '')];
            }

            if ($row['starts_on'] < $startsOn || $row['ends_on'] > $endsOn) {
                return $base + $this->invalid($row, $this->t('Esta exceção do calendário fica fora das datas do ano letivo e não é restaurada.'));
            }

            return $base + ['ulid' => $row['ulid'], 'classification' => 'new', 'reason' => null, 'preserve_ulid' => ! $lookups['elsewhere']->has($row['ulid'])];
        }, $rowsIn);
    }

    /**
     * @param  list<array<string, mixed>>  $rowsIn
     * @param  array<string, array<string, mixed>>  $yearsByUlid
     * @param  array<string, array<string, mixed>>  $subjectsByUlid
     * @return list<array<string, mixed>>
     */
    private function sequences(array $rowsIn, Organization $destination, User $actor, array $yearsByUlid, array $subjectsByUlid): array
    {
        if ($rowsIn === []) {
            return [];
        }

        $lookups = $this->ulidLookups(LessonSequence::class, collect($rowsIn)->pluck('ulid'), $destination);
        // Any item ulid already taken, anywhere: the steps of that sequence get new ones.
        $takenItemUlids = LessonSequenceItem::query()->withoutGlobalScopes()
            ->whereIn('ulid', collect($rowsIn)->flatMap(fn (array $row): array => array_column($row['items'], 'ulid')))
            ->pluck('ulid')->flip();
        $mine = LessonSequence::query()->where('organization_id', $destination->getKey())->where('user_id', $actor->getKey())->get();
        $higherYearIds = array_flip(AcademicYear::query()->where('organization_id', $destination->getKey())->forHigherEducation()->pluck('id')->all());

        return array_map(function (array $row) use ($lookups, $actor, $yearsByUlid, $subjectsByUlid, $takenItemUlids, $mine, $higherYearIds): array {
            $base = ['year_ulid' => $row['academic_year_ulid']];

            if ($this->resolveAuthor($row['author_email'] ?? null, $actor) === null) {
                return $base + $this->invalid($row, $this->t('Esta sequência de aulas é de outra conta e não é restaurada: cada professor tem as suas sequências.'));
            }

            $existing = $lookups['existing']->get($row['ulid']);

            if ($existing instanceof LessonSequence && (int) $existing->user_id === (int) $actor->getKey()) {
                return $base + ($this->sameSequence($existing, $row) ? $this->existing($row, $existing) : $this->conflict($row, $existing, $this->t('Esta sequência de aulas já existe na conta, com outros passos. Fica a que está na conta.')));
            }

            $year = $yearsByUlid[$row['academic_year_ulid']] ?? null;
            $subject = $subjectsByUlid[$row['subject_ulid']] ?? null;

            if (! $this->resolvable($year) || ! $this->resolvable($subject)) {
                return $base + $this->invalid($row, $this->t('O ano letivo ou a disciplina desta sequência de aulas não pode ser restaurado.'));
            }

            // The sequences are a school tool (LessonSequenceRequest: years and subjects `forSchool`).
            if (($year['level'] ?? 'school') === 'higher' || isset($higherYearIds[(int) ($year['existing_id'] ?? 0)])) {
                return $base + $this->invalid($row, $this->t('Este ano letivo é do Ensino Superior: as sequências de aulas não são restauradas nele.'));
            }

            // The same sequence by name, in the same year and subject: already here.
            $yearId = $this->existingId($year);
            $subjectId = $this->existingId($subject);

            if ($yearId !== null && $subjectId !== null) {
                $match = $mine->first(fn (LessonSequence $sequence): bool => (int) $sequence->academic_year_id === $yearId
                    && (int) $sequence->subject_id === $subjectId && mb_strtolower($sequence->name) === mb_strtolower((string) $row['name'])
                    && $sequence->grade_level === $row['grade_level']);

                if ($match instanceof LessonSequence) {
                    return $base + ($this->sameSequence($match, $row) ? $this->existing($row, $match) : $this->conflict($row, $match, $this->t('Já tem uma sequência de aulas com este nome neste ano e nesta disciplina, com outros passos. Fica a que está na conta.')));
                }
            }

            $itemsTaken = false;

            foreach (is_array($row['items']) ? $row['items'] : [] as $item) {
                $itemsTaken = $itemsTaken || (is_array($item) && $takenItemUlids->has($item['ulid'] ?? ''));
            }

            return $base + [
                'ulid' => $row['ulid'], 'classification' => 'new', 'reason' => null,
                'preserve_ulid' => ! $existing instanceof LessonSequence && ! $lookups['elsewhere']->has($row['ulid']),
                'preserve_item_ulids' => ! $itemsTaken,
            ];
        }, $rowsIn);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, array<string, mixed>>
     */
    private function byUlid(array $rows): array
    {
        $byUlid = [];

        foreach ($rows as $row) {
            if (is_string($row['ulid'] ?? null)) {
                $byUlid[$row['ulid']] = $row;
            }
        }

        return $byUlid;
    }

    /**
     * @param  array<string, mixed>|null  $row
     */
    private function resolvable(?array $row): bool
    {
        return $row !== null && in_array($row['classification'] ?? null, ['new', 'existing'], true);
    }

    /**
     * @param  array<string, mixed>|null  $row
     */
    private function existingId(?array $row): ?int
    {
        return $row !== null && ($row['classification'] ?? null) === 'existing' && isset($row['existing_id']) ? (int) $row['existing_id'] : null;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function sameEvent(CalendarEvent $event, array $row): bool
    {
        return $event->type->value === $row['type'] && $event->title === $row['title']
            && $event->starts_on->toDateString() === $row['starts_on'] && $event->ends_on->toDateString() === $row['ends_on']
            && $this->hourMinute($event->starts_at) === $row['starts_at'] && $this->hourMinute($event->ends_at) === $row['ends_at']
            && $event->description === $row['description'];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function sameSequence(LessonSequence $sequence, array $row): bool
    {
        $items = is_array($row['items']) ? array_values($row['items']) : [];
        $current = $sequence->items()->get();

        if ($sequence->name !== $row['name'] || $sequence->grade_level !== $row['grade_level'] || $current->count() !== count($items)) {
            return false;
        }

        foreach ($current->values() as $index => $item) {
            $other = $items[$index] ?? [];

            if (! is_array($other) || $item->summary !== ($other['summary'] ?? null) || $item->private_notes !== ($other['private_notes'] ?? null)
                || $item->resources !== ($other['resources'] ?? null) || $item->homework !== ($other['homework'] ?? null)) {
                return false;
            }
        }

        return true;
    }

    private function hourMinute(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? substr($value, 0, 5) : null;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function conflict(array $row, Model $existing, string $reason): array
    {
        return ['ulid' => $row['ulid'], 'classification' => 'conflict', 'reason' => $reason, 'existing_id' => (int) $existing->getKey()];
    }

    private function eventKey(string $type, string $title, string $startsOn, string $endsOn): string
    {
        return $type.'|'.mb_strtolower(trim($title)).'|'.$startsOn.'|'.$endsOn;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function existing(array $row, Model $existing): array
    {
        return ['ulid' => $row['ulid'], 'classification' => 'existing', 'reason' => null, 'existing_id' => (int) $existing->getKey()];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function invalid(array $row, string $reason): array
    {
        return ['ulid' => $row['ulid'], 'classification' => 'invalid', 'reason' => $reason];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function list(mixed $rows): array
    {
        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }
}
