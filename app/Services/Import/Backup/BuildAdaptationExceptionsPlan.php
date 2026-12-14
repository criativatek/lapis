<?php

namespace App\Services\Import\Backup;

use App\Models\AssessmentAdaptationException;
use App\Models\Organization;
use App\Models\User;
use App\Services\Import\Backup\Concerns\ResolvesBackupReferences;
use Illuminate\Support\Collection;

/**
 * Schema v51 — the plan tier for `assessment_adaptation_exceptions` (what did not go as planned
 * with an adaptation, in an element of assessment). Runs after the instruments, the enrolments
 * and the measures it points at.
 *
 * The same rules as the private comments: a row is written only when all three references are
 * restorable here; one that exists, by its ulid or by what it is about, is never overwritten — a
 * different content is a `conflict`.
 */
class BuildAdaptationExceptionsPlan
{
    use ResolvesBackupReferences;

    /**
     * @param  array<int, array<string, mixed>>  $rowsIn
     * @param  Collection<string, array<string, mixed>>  $instrumentsByUlid
     * @param  Collection<string, array<string, mixed>>  $enrollmentsByUlid
     * @param  Collection<string, array<string, mixed>>  $measuresByUlid  the measures of the classes and of the accompaniments
     * @return array{rows: array{assessment_adaptation_exceptions: list<array<string, mixed>>}}
     */
    public function build(array $rowsIn, Organization $destination, User $actor, Collection $instrumentsByUlid, Collection $enrollmentsByUlid, Collection $measuresByUlid): array
    {
        $lookups = $this->ulidLookups(AssessmentAdaptationException::class, collect($rowsIn)->pluck('ulid'), $destination);
        $instrumentIds = $instrumentsByUlid->pluck('existing_id')->filter();
        $byKey = $rowsIn === [] || $instrumentIds->isEmpty()
            ? collect()
            : AssessmentAdaptationException::query()->where('organization_id', $destination->getKey())->whereIn('instrument_id', $instrumentIds)->get()
                ->keyBy(fn (AssessmentAdaptationException $row): string => $this->key($row->instrument_id, $row->enrollment_id, $row->intervention_id, $row->adaptation_code));

        $rows = collect($rowsIn)->map(function (array $row) use ($instrumentsByUlid, $enrollmentsByUlid, $measuresByUlid, $lookups, $byKey, $actor): array {
            $references = [$instrumentsByUlid->get($row['instrument_ulid']), $enrollmentsByUlid->get($row['enrollment_ulid']), $measuresByUlid->get($row['measure_ulid'])];

            foreach ($references as $reference) {
                if ($this->isDeleted($reference)) {
                    return $this->inheritedDeletedRow($row['ulid']);
                }
            }

            $ids = array_map(fn (?array $reference): ?int => isset($reference['existing_id']) && in_array($reference['classification'], ['existing', 'conflict'], true) ? (int) $reference['existing_id'] : null, $references);
            $match = $lookups['existing']->get($row['ulid']);

            if ($match !== null && $ids !== [(int) $match->instrument_id, (int) $match->enrollment_id, (int) $match->intervention_id]) {
                return ['ulid' => $row['ulid'], 'classification' => 'conflict', 'reason' => $this->t('Já existe uma exceção com esta identidade, associada a outro elemento, aluno ou medida.'), 'existing_id' => $match->getKey()];
            }

            if ($match === null && ! in_array(null, $ids, true)) {
                $match = $byKey->get($this->key($ids[0], $ids[1], $ids[2], $row['adaptation_code']));
            }

            if ($match !== null) {
                $diverges = $match->outcome->value !== $row['outcome'] || $match->note !== $row['note'] || $match->adaptation_code !== $row['adaptation_code'];

                return ['ulid' => $row['ulid'], 'classification' => $diverges ? 'conflict' : 'existing', 'reason' => $diverges ? $this->conflictReason() : null, 'existing_id' => $match->getKey()];
            }

            foreach ($references as $reference) {
                if ($reference === null || ! in_array($reference['classification'], ['new', 'existing'], true)) {
                    return ['ulid' => $row['ulid'], 'classification' => 'invalid', 'reason' => $this->t('O elemento de avaliação, o aluno ou a medida desta exceção não pode ser restaurado.')];
                }
            }

            $createdBy = $this->resolveAuthor($row['created_by_email'], $actor);
            $updatedBy = $this->resolveAuthor($row['updated_by_email'], $actor);
            $unresolved = $createdBy === null || ($row['updated_by_email'] !== null && $updatedBy === null);

            return [
                ...$row, 'classification' => 'new', 'reason' => null,
                'preserve_ulid' => ! $lookups['elsewhere']->has($row['ulid']),
                'created_by' => $createdBy, 'updated_by' => $updatedBy,
                'author_unresolved' => $unresolved,
                'notice' => $unresolved ? $this->unresolvedAuthorNotice('desta exceção') : null,
            ];
        })->all();

        return ['rows' => ['assessment_adaptation_exceptions' => array_values($rows)]];
    }

    private function key(int|string|null $instrument, int|string|null $enrollment, int|string|null $measure, string $code): string
    {
        return "{$instrument}:{$enrollment}:{$measure}:{$code}";
    }
}
