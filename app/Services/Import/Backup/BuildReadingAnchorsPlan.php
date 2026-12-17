<?php

namespace App\Services\Import\Backup;

use App\Models\AssessmentMoment;
use App\Models\InterventionReadingAnchor;
use App\Models\Organization;
use App\Models\User;
use App\Services\Import\Backup\Concerns\ResolvesBackupReferences;
use Illuminate\Support\Collection;

/**
 * Schema v53 — the plan tier for `intervention_reading_anchors` (E17, P2): the observation that
 * grounded a measure. Runs after the measures, the consolidated moments and the domains it points at.
 *
 * INSERT-ONLY, LIKE THE MOMENTS. An anchor is immutable: one the destination already holds for the
 * measure is never overwritten — the same content is `existing`, a different one is a `conflict`. A
 * measure the destination holds WITHOUT an anchor receives the file's: it is what the teacher saw.
 *
 * A row is written only when every reference is restorable here. A moment that is neither in the file
 * nor in the destination (the file left the Pautas out) makes the row `invalid`: the anchor of a moment
 * has nothing else to rest on, and the measure itself is not affected.
 */
class BuildReadingAnchorsPlan
{
    use ResolvesBackupReferences;

    /**
     * @param  array<int, array<string, mixed>>  $rowsIn
     * @param  Collection<string, array<string, mixed>>  $measuresByUlid  the measures of the classes
     * @param  Collection<string, array<string, mixed>>  $momentsByUlid  the moments of the file
     * @param  Collection<string, array<string, mixed>>  $domainsByUlid
     * @param  Collection<string, array<string, mixed>>  $enrollmentsByUlid
     * @return array{rows: array{intervention_reading_anchors: list<array<string, mixed>>}}
     */
    public function build(array $rowsIn, Organization $destination, User $actor, Collection $measuresByUlid, Collection $momentsByUlid, Collection $domainsByUlid, Collection $enrollmentsByUlid): array
    {
        $lookups = $this->ulidLookups(InterventionReadingAnchor::class, collect($rowsIn)->pluck('ulid'), $destination);

        $measureIds = $measuresByUlid->pluck('existing_id')->filter();
        $byMeasure = $rowsIn === [] || $measureIds->isEmpty()
            ? collect()
            : InterventionReadingAnchor::query()->where('organization_id', $destination->getKey())->whereIn('intervention_id', $measureIds)->get()->keyBy('intervention_id');

        // The moments the file does not carry but the destination holds.
        $missingMoments = collect($rowsIn)->pluck('moment_ulid')->filter()->unique()->reject(fn (string $ulid): bool => $momentsByUlid->has($ulid));
        $heldMoments = $missingMoments->isEmpty()
            ? collect()
            : AssessmentMoment::query()->where('organization_id', $destination->getKey())->whereIn('ulid', $missingMoments)->get()->keyBy('ulid');

        $rows = collect($rowsIn)->map(function (array $row) use ($measuresByUlid, $momentsByUlid, $domainsByUlid, $enrollmentsByUlid, $lookups, $byMeasure, $heldMoments, $actor): array {
            $measure = $measuresByUlid->get($row['measure_ulid']);

            if ($this->isDeleted($measure)) {
                return $this->inheritedDeletedRow($row['ulid']);
            }

            if ($measure === null || ! in_array($measure['classification'], ['new', 'existing', 'conflict'], true)) {
                return ['ulid' => $row['ulid'], 'classification' => 'invalid', 'reason' => $this->t('A medida desta âncora de leitura não pode ser restaurada.')];
            }

            $momentId = null;
            if ($row['moment_ulid'] !== null) {
                $moment = $momentsByUlid->get($row['moment_ulid']);

                if ($moment !== null) {
                    $restorable = in_array($moment['classification'], ['new', 'existing', 'conflict'], true);
                    $momentId = in_array($moment['classification'], ['existing', 'conflict'], true) ? (int) ($moment['existing_id'] ?? 0) : null;
                } else {
                    $held = $heldMoments->get($row['moment_ulid']);
                    $restorable = $held !== null;
                    $momentId = $held?->getKey();
                }

                if (! $restorable) {
                    return ['ulid' => $row['ulid'], 'classification' => 'invalid', 'reason' => $this->t('O momento consolidado desta âncora de leitura não pode ser restaurado.')];
                }
            }

            $domain = $row['domain_ulid'] === null ? null : $domainsByUlid->get($row['domain_ulid']);

            if ($row['domain_ulid'] !== null && ($domain === null || ! in_array($domain['classification'], ['new', 'existing'], true))) {
                return ['ulid' => $row['ulid'], 'classification' => 'invalid', 'reason' => $this->t('O domínio desta âncora de leitura não pode ser restaurado.')];
            }

            // One anchor per measure: the destination's, if it has one, wins.
            $held = isset($measure['existing_id']) && $measure['classification'] !== 'new' ? $byMeasure->get($measure['existing_id']) : null;
            $match = $held ?? $lookups['existing']->get($row['ulid']);

            if ($match !== null) {
                $same = $match->source_kind->value === $row['source_kind']
                    && $match->criterion->value === $row['criterion']
                    && $match->read_on->toDateString() === $row['read_on']
                    && ($match->assessment_moment_id === null ? $momentId === null : $momentId === (int) $match->assessment_moment_id);

                return ['ulid' => $row['ulid'], 'classification' => $same ? 'existing' : 'conflict', 'reason' => $same ? null : $this->conflictReason(), 'existing_id' => $match->getKey()];
            }

            $createdBy = $this->resolveAuthor($row['created_by_email'], $actor);
            $unresolved = $row['created_by_email'] !== null && $createdBy === null;

            // The students the destination will have: the others are not restored, and neither is their value.
            $values = $row['student_values'] === null ? null : array_values(array_filter(
                $row['student_values'],
                fn (array $entry): bool => in_array($enrollmentsByUlid->get($entry['enrollment_ulid'])['classification'] ?? null, ['new', 'existing'], true),
            ));

            return [
                ...$row, 'student_values' => $values, 'classification' => 'new', 'reason' => null,
                'preserve_ulid' => ! $lookups['elsewhere']->has($row['ulid']),
                'created_by' => $createdBy,
                'author_unresolved' => $unresolved,
                'notice' => $unresolved ? $this->unresolvedAuthorNotice('desta âncora de leitura') : null,
            ];
        })->all();

        return ['rows' => ['intervention_reading_anchors' => array_values($rows)]];
    }
}
