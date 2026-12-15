<?php

namespace App\Services\Import\Backup;

use App\Models\AssessmentMoment;
use App\Models\AssessmentProfileVersion;
use App\Models\EvaluationSheetExport;
use App\Models\Organization;
use App\Models\User;
use App\Services\Import\Backup\Concerns\ResolvesBackupReferences;
use Illuminate\Support\Collection;

/**
 * Schema v25 (E08) — the plan tier for the saved Pautas (`evaluation_sheet_exports`)
 * and the consolidation moments that group them (`assessment_moments`)
 * (docs/backup-schema.md). Runs AFTER the classes, the periods, the profile versions
 * and the interim assessments have been classified: a moment points at every one of
 * them.
 *
 * NOTHING IS REBUILT. A Pauta and a moment are immutable documents with a hash, and
 * ValidateAssessmentMomentRows has already verified both. The plan decides only whether
 * each one is written, and a written one carries exactly the payload, basis and hashes
 * the file had — a restore never recalculates, consolidates or rectifies anything.
 *
 * THE DESTINATION ALWAYS WINS. A moment that exists is `existing` and is never
 * rewritten, even if the account has it in another state (valid in the file,
 * superseded in the account because it was rectified after the export): a superseded
 * version is never resurrected and a chain never gets a second valid version.
 *
 * A CHAIN OF VERSIONS IS RESTORED WHOLE OR NOT AT ALL, root first. A chain none of
 * whose versions the destination has is restored whole when every version resolves,
 * and not at all otherwise — a restored chain with a link missing is a history with a
 * hole, and one without its valid version is a moment nothing stands behind. A chain
 * the destination already has in part is never completed: the versions it lacks are a
 * `conflict`, because the account's own chain has moved on (or not) without them, and
 * writing one would either repeat a successor (`rectifies_id` is unique) or make a
 * second version valid.
 *
 * A Pauta that belongs to a moment is restored only with that moment: restoring the
 * companion of a moment that did not come back would leave a loose entry in a history
 * that has the header for it in the file.
 *
 * AUTHORSHIP follows the rule of every other collection: the author is the account
 * that confirms the import only when the email is that account's; otherwise the column
 * stays empty and the row says so. Nothing is attributed to whoever imports.
 */
class BuildAssessmentMomentsPlan
{
    use ResolvesBackupReferences;

    /**
     * @param  array<int, array<string, mixed>>  $sheetsIn
     * @param  array<int, array<string, mixed>>  $momentsIn
     * @param  Collection<string, array<string, mixed>>  $classesByUlid
     * @param  Collection<string, array<string, mixed>>  $periodsByUlid
     * @param  Collection<string, array<string, mixed>>  $profileVersionsByUlid
     * @param  Collection<string, array<string, mixed>>  $interimByUlid  the interim assessments, as classified
     * @return array{rows: array{evaluation_sheet_exports: array<int, array<string, mixed>>, assessment_moments: array<int, array<string, mixed>>}}
     */
    public function build(
        array $sheetsIn,
        array $momentsIn,
        Organization $destination,
        User $actor,
        Collection $classesByUlid,
        Collection $periodsByUlid,
        Collection $profileVersionsByUlid,
        Collection $interimByUlid,
    ): array {
        if ($sheetsIn === [] && $momentsIn === []) {
            return ['rows' => ['evaluation_sheet_exports' => [], 'assessment_moments' => []]];
        }

        $sheetRows = $this->classifySheets($sheetsIn, $destination, $actor, $classesByUlid, $periodsByUlid, $interimByUlid);
        $momentRows = $this->classifyMoments($momentsIn, $destination, $actor, $classesByUlid, $periodsByUlid, $profileVersionsByUlid, $interimByUlid, $sheetRows);

        return ['rows' => [
            'evaluation_sheet_exports' => $this->withoutOrphanCompanions($sheetRows, $momentsIn, $momentRows),
            'assessment_moments' => $momentRows,
        ]];
    }

    /**
     * @param  array<int, array<string, mixed>>  $sheetsIn
     * @param  Collection<string, array<string, mixed>>  $classesByUlid
     * @param  Collection<string, array<string, mixed>>  $periodsByUlid
     * @param  Collection<string, array<string, mixed>>  $interimByUlid
     * @return array<int, array<string, mixed>>
     */
    private function classifySheets(array $sheetsIn, Organization $destination, User $actor, Collection $classesByUlid, Collection $periodsByUlid, Collection $interimByUlid): array
    {
        $lookups = $this->ulidLookups(EvaluationSheetExport::class, collect($sheetsIn)->pluck('ulid'), $destination);

        $classIds = $classesByUlid->filter(fn (array $row): bool => $row['classification'] === 'existing')->pluck('existing_id')->filter();
        $byBusinessKey = $classIds->isEmpty() || $sheetsIn === []
            ? collect()
            : EvaluationSheetExport::query()->where('organization_id', $destination->getKey())
                ->whereIn('class_id', $classIds)->whereIn('payload_hash', collect($sheetsIn)->pluck('payload_hash'))->get()
                ->keyBy(fn (EvaluationSheetExport $sheet): string => "{$sheet->class_id}:{$sheet->scope->value}:{$sheet->payload_hash}");

        return collect($sheetsIn)->map(function (array $row) use ($lookups, $byBusinessKey, $classesByUlid, $periodsByUlid, $interimByUlid, $actor): array {
            $class = $classesByUlid->get($row['class_ulid']);
            $existing = $lookups['existing']->get($row['ulid']);

            if ($existing !== null) {
                $sameClass = $class !== null && isset($class['existing_id']) && (int) $class['existing_id'] === (int) $existing->class_id;

                if (! $sameClass) {
                    return [
                        'ulid' => $row['ulid'], 'classification' => 'conflict', 'existing_id' => $existing->getKey(),
                        'reason' => $this->t('Já existe uma pauta guardada com esta identidade, de outra turma.'),
                    ];
                }

                $diverges = $existing->payload_hash !== $row['payload_hash'];

                return [
                    'ulid' => $row['ulid'], 'classification' => $diverges ? 'conflict' : 'existing',
                    'reason' => $diverges ? $this->conflictReason() : null, 'existing_id' => $existing->getKey(),
                ];
            }

            $classResolvable = $class !== null && in_array($class['classification'], ['new', 'existing'], true);
            $period = $periodsByUlid->get($row['academic_period_ulid']);
            $periodResolvable = $period !== null && in_array($period['classification'], ['new', 'existing'], true);
            $interim = $row['interim_assessment_ulid'] === null ? null : $interimByUlid->get($row['interim_assessment_ulid']);
            $interimResolvable = $row['interim_assessment_ulid'] === null || ($interim !== null && in_array($interim['classification'], ['new', 'existing'], true));

            if (! $classResolvable || ! $periodResolvable || ! $interimResolvable) {
                return ['ulid' => $row['ulid'], 'classification' => 'invalid', 'reason' => $this->t('A turma, o período ou a avaliação intercalar desta pauta guardada não podem ser restaurados.')];
            }

            if ($lookups['elsewhere']->has($row['ulid']) && $class['classification'] === 'existing') {
                $match = $byBusinessKey->get("{$class['existing_id']}:{$row['scope']}:{$row['payload_hash']}");

                if ($match !== null) {
                    return ['ulid' => $row['ulid'], 'classification' => 'existing', 'reason' => null, 'existing_id' => $match->getKey()];
                }
            }

            $authorId = $this->resolveAuthor($row['exported_by_email'], $actor);

            return [
                'ulid' => $row['ulid'], 'classification' => 'new', 'reason' => null,
                'preserve_ulid' => ! $lookups['elsewhere']->has($row['ulid']),
                'class_ulid' => $row['class_ulid'], 'academic_period_ulid' => $row['academic_period_ulid'],
                'scope' => $row['scope'], 'interim_assessment_ulid' => $row['interim_assessment_ulid'],
                'adapter' => $row['adapter'], 'moment_label' => $row['moment_label'], 'effective_at' => $row['effective_at'],
                'interval_starts_on' => $row['interval_starts_on'] ?? null, 'interval_ends_on' => $row['interval_ends_on'] ?? null,
                'payload' => $row['payload'], 'payload_hash' => $row['payload_hash'],
                'exported_with_warnings' => $row['exported_with_warnings'], 'warning_count' => $row['warning_count'],
                'exported_by' => $authorId, 'exported_at' => $row['exported_at'],
                'author_unresolved' => $authorId === null,
                'notice' => $authorId === null ? $this->unresolvedAuthorNotice('desta pauta guardada') : null,
            ];
        })->values()->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $momentsIn
     * @param  Collection<string, array<string, mixed>>  $classesByUlid
     * @param  Collection<string, array<string, mixed>>  $periodsByUlid
     * @param  Collection<string, array<string, mixed>>  $profileVersionsByUlid
     * @param  Collection<string, array<string, mixed>>  $interimByUlid
     * @param  array<int, array<string, mixed>>  $sheetRows
     * @return array<int, array<string, mixed>> the rows in the order they are written: each chain from its root
     */
    private function classifyMoments(
        array $momentsIn,
        Organization $destination,
        User $actor,
        Collection $classesByUlid,
        Collection $periodsByUlid,
        Collection $profileVersionsByUlid,
        Collection $interimByUlid,
        array $sheetRows,
    ): array {
        if ($momentsIn === []) {
            return [];
        }

        $sheetsByUlid = collect($sheetRows)->keyBy('ulid');
        $lookups = $this->ulidLookups(AssessmentMoment::class, collect($momentsIn)->pluck('ulid'), $destination);

        $classIds = $classesByUlid->filter(fn (array $row): bool => $row['classification'] === 'existing')->pluck('existing_id')->filter();
        $byBusinessKey = $classIds->isEmpty()
            ? collect()
            : AssessmentMoment::query()->where('organization_id', $destination->getKey())
                ->whereIn('class_id', $classIds)->whereIn('basis_hash', collect($momentsIn)->pluck('basis_hash'))->get()
                ->keyBy(fn (AssessmentMoment $moment): string => "{$moment->class_id}:{$moment->basis_hash}:{$moment->version}");

        $ownedContent = $this->contentOwnedInDestination($destination, $sheetsByUlid, $interimByUlid, $momentsIn);

        /** @var array<string, list<int>> $chains the file's chains: root ulid => positions in the file */
        $chains = [];

        foreach ($momentsIn as $position => $row) {
            $chains[(string) ($row['root_ulid'] ?? $row['ulid'])][] = $position;
        }

        $ordered = [];

        foreach ($chains as $positions) {
            usort($positions, fn (int $a, int $b): int => [$momentsIn[$a]['version'], $a] <=> [$momentsIn[$b]['version'], $b]);

            /** @var array<int, array{match: ?array<string, mixed>, blocked: ?string}> $verdicts */
            $verdicts = [];
            $anyInDestination = false;

            foreach ($positions as $position) {
                $row = $momentsIn[$position];
                $class = $classesByUlid->get($row['class_ulid']);
                $existing = $lookups['existing']->get($row['ulid']);

                if ($existing === null && $lookups['elsewhere']->has($row['ulid']) && $class !== null && $class['classification'] === 'existing') {
                    $existing = $byBusinessKey->get("{$class['existing_id']}:{$row['basis_hash']}:{$row['version']}");
                }

                if ($existing !== null) {
                    $anyInDestination = true;
                    $sameClass = $class !== null && isset($class['existing_id']) && (int) $class['existing_id'] === (int) $existing->class_id;
                    $diverges = ! $sameClass || $existing->basis_hash !== $row['basis_hash'];

                    // A different STATE is not a divergence: the account's own version stands.
                    $verdicts[$position] = ['match' => [
                        'ulid' => $row['ulid'], 'classification' => $diverges ? 'conflict' : 'existing',
                        'reason' => $diverges ? $this->conflictReason() : null, 'existing_id' => $existing->getKey(),
                    ], 'blocked' => null];

                    continue;
                }

                $verdicts[$position] = ['match' => null, 'blocked' => $this->unresolvedDependency($row, $classesByUlid, $periodsByUlid, $interimByUlid, $sheetsByUlid, $ownedContent)];
            }

            foreach ($positions as $position) {
                $row = $momentsIn[$position];
                $verdict = $verdicts[$position];

                if ($verdict['match'] !== null) {
                    $ordered[] = $verdict['match'];
                } elseif ($anyInDestination) {
                    // The account's own chain is not completed from a file.
                    $ordered[] = [
                        'ulid' => $row['ulid'], 'classification' => 'conflict',
                        'reason' => $this->t('Esta versão não consta da cadeia que a conta já tem deste momento. Fica a versão da conta; nada é reescrito.'),
                    ];
                } elseif (collect($verdicts)->contains(fn (array $other): bool => $other['blocked'] !== null)) {
                    $ordered[] = ['ulid' => $row['ulid'], 'classification' => 'invalid', 'reason' => $verdict['blocked'] ?? $this->t('Outra versão deste momento não pode ser restaurada: a cadeia só se restaura por inteiro.')];
                } else {
                    $ordered[] = $this->newRow($row, $destination, $actor, $lookups['elsewhere']->has($row['ulid']), $classesByUlid, $profileVersionsByUlid);
                }
            }
        }

        return $ordered;
    }

    /**
     * Why a moment that the destination does not have cannot be written, or null when it can.
     *
     * @param  array<string, mixed>  $row
     * @param  Collection<string, array<string, mixed>>  $classesByUlid
     * @param  Collection<string, array<string, mixed>>  $periodsByUlid
     * @param  Collection<string, array<string, mixed>>  $interimByUlid
     * @param  Collection<string, array<string, mixed>>  $sheetsByUlid
     * @param  array{sheets: array<int, true>, interims: array<int, true>}  $ownedContent
     */
    private function unresolvedDependency(array $row, Collection $classesByUlid, Collection $periodsByUlid, Collection $interimByUlid, Collection $sheetsByUlid, array $ownedContent): ?string
    {
        $class = $classesByUlid->get($row['class_ulid']);

        if ($class === null || ! in_array($class['classification'], ['new', 'existing'], true)) {
            return $this->t('A turma deste momento não pode ser restaurada.');
        }

        if ($row['academic_period_ulid'] !== null) {
            $period = $periodsByUlid->get($row['academic_period_ulid']);

            if ($period === null || ! in_array($period['classification'], ['new', 'existing'], true)) {
                return $this->t('O período deste momento não pode ser restaurado.');
            }
        }

        foreach (['period_sheet_ulid', 'accumulated_sheet_ulid'] as $key) {
            if ($row[$key] === null) {
                continue;
            }

            $sheet = $sheetsByUlid->get($row[$key]);

            if ($sheet === null || ! in_array($sheet['classification'], ['new', 'existing'], true)) {
                return $this->t('Uma das pautas deste momento não pode ser restaurada.');
            }

            if ($sheet['classification'] === 'existing' && isset($ownedContent['sheets'][(int) $sheet['existing_id']])) {
                return $this->t('Uma das pautas deste momento já pertence a outro momento desta conta.');
            }
        }

        if ($row['interim_assessment_ulid'] !== null) {
            $interim = $interimByUlid->get($row['interim_assessment_ulid']);

            if ($interim === null || ! in_array($interim['classification'], ['new', 'existing'], true)) {
                return $this->t('A avaliação intercalar deste momento não pode ser restaurada.');
            }

            if ($interim['classification'] === 'existing' && isset($ownedContent['interims'][(int) $interim['existing_id']])) {
                return $this->t('A avaliação intercalar deste momento já pertence a outro momento desta conta.');
            }
        }

        return null;
    }

    /**
     * The Pautas and interim assessments the destination already attributes to a moment.
     *
     * @param  Collection<string, array<string, mixed>>  $sheetsByUlid
     * @param  Collection<string, array<string, mixed>>  $interimByUlid
     * @param  array<int, array<string, mixed>>  $momentsIn
     * @return array{sheets: array<int, true>, interims: array<int, true>}
     */
    private function contentOwnedInDestination(Organization $destination, Collection $sheetsByUlid, Collection $interimByUlid, array $momentsIn): array
    {
        $sheetIds = collect($momentsIn)->flatMap(fn (array $row): array => [$row['period_sheet_ulid'], $row['accumulated_sheet_ulid']])
            ->filter()->map(fn (string $ulid): mixed => $sheetsByUlid->get($ulid)['existing_id'] ?? null)->filter()->values();
        $interimIds = collect($momentsIn)->pluck('interim_assessment_ulid')->filter()
            ->map(fn (string $ulid): mixed => $interimByUlid->get($ulid)['existing_id'] ?? null)->filter()->values();

        $owned = ['sheets' => [], 'interims' => []];

        if ($sheetIds->isEmpty() && $interimIds->isEmpty()) {
            return $owned;
        }

        AssessmentMoment::query()->where('organization_id', $destination->getKey())
            ->where(function ($query) use ($sheetIds, $interimIds): void {
                $query->whereIn('period_sheet_id', $sheetIds)->orWhereIn('accumulated_sheet_id', $sheetIds)
                    ->orWhereIn('interim_assessment_id', $interimIds);
            })
            ->get(['period_sheet_id', 'accumulated_sheet_id', 'interim_assessment_id'])
            ->each(function (AssessmentMoment $moment) use (&$owned): void {
                foreach ([$moment->period_sheet_id, $moment->accumulated_sheet_id] as $id) {
                    if ($id !== null) {
                        $owned['sheets'][(int) $id] = true;
                    }
                }

                if ($moment->interim_assessment_id !== null) {
                    $owned['interims'][(int) $moment->interim_assessment_id] = true;
                }
            });

        return $owned;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  Collection<string, array<string, mixed>>  $classesByUlid
     * @param  Collection<string, array<string, mixed>>  $profileVersionsByUlid
     * @return array<string, mixed>
     */
    private function newRow(array $row, Organization $destination, User $actor, bool $ulidTakenElsewhere, Collection $classesByUlid, Collection $profileVersionsByUlid): array
    {
        $authorId = $this->resolveAuthor($row['confirmed_by_email'], $actor);
        // The annulling account is resolved exactly like the confirming one: by email, never the
        // account that imports, and null when it cannot be told.
        $annulledBy = $row['status'] === 'annulled' ? $this->resolveAuthor($row['annulled_by_email'], $actor) : null;

        // The profile version the moment was consolidated under: a file's own (new or already
        // there), else one the destination has by ulid, else none — the column is nullable and
        // `basis` keeps the textual identification, so the moment is never refused for it.
        $versionUlid = null;
        $versionId = null;

        if ($row['assessment_profile_version_ulid'] !== null) {
            $version = $profileVersionsByUlid->get($row['assessment_profile_version_ulid']);

            if ($version !== null && in_array($version['classification'], ['new', 'existing'], true)) {
                $versionUlid = $row['assessment_profile_version_ulid'];
            } else {
                $versionId = AssessmentProfileVersion::query()->where('organization_id', $destination->getKey())
                    ->where('ulid', $row['assessment_profile_version_ulid'])->value('id');
            }
        }

        return [
            'ulid' => $row['ulid'], 'classification' => 'new', 'reason' => null,
            'preserve_ulid' => ! $ulidTakenElsewhere,
            'class_ulid' => $row['class_ulid'], 'academic_period_ulid' => $row['academic_period_ulid'],
            'kind' => $row['kind'], 'label' => $row['label'], 'reference_date' => $row['reference_date'],
            'interval_starts_on' => $row['interval_starts_on'], 'interval_ends_on' => $row['interval_ends_on'],
            'origin' => $row['origin'],
            'period_sheet_ulid' => $row['period_sheet_ulid'], 'accumulated_sheet_ulid' => $row['accumulated_sheet_ulid'],
            'interim_assessment_ulid' => $row['interim_assessment_ulid'],
            'assessment_profile_version_ulid' => $versionUlid,
            'assessment_profile_version_id' => $versionId === null ? null : (int) $versionId,
            'basis' => $row['basis'], 'basis_hash' => $row['basis_hash'],
            'synthesis' => $row['synthesis'], 'synthesis_hash' => $row['synthesis_hash'],
            'statistics' => $row['statistics'], 'statistics_hash' => $row['statistics_hash'],
            'version' => $row['version'], 'root_ulid' => $row['root_ulid'], 'rectifies_ulid' => $row['rectifies_ulid'],
            'rectification_reason' => $row['rectification_reason'],
            'status' => $row['status'], 'superseded_at' => $row['superseded_at'],
            'annulled_at' => $row['annulled_at'], 'annulled_by' => $annulledBy, 'annulment_reason' => $row['annulment_reason'],
            'confirmed_by' => $authorId, 'confirmed_at' => $row['confirmed_at'],
            'author_unresolved' => $authorId === null || ($row['status'] === 'annulled' && $annulledBy === null),
            'notice' => $authorId === null || ($row['status'] === 'annulled' && $annulledBy === null) ? $this->unresolvedAuthorNotice('deste momento') : null,
        ];
    }

    /**
     * A Pauta that belongs to a moment of the file is restored only when that moment is
     * written now. One whose moment did not come back (or is already in the destination
     * with its own Pautas) would be a loose entry in the history.
     *
     * @param  array<int, array<string, mixed>>  $sheetRows
     * @param  array<int, array<string, mixed>>  $momentsIn
     * @param  array<int, array<string, mixed>>  $momentRows
     * @return array<int, array<string, mixed>>
     */
    private function withoutOrphanCompanions(array $sheetRows, array $momentsIn, array $momentRows): array
    {
        $classificationOf = collect($momentRows)->pluck('classification', 'ulid');
        $ownerOf = [];

        foreach ($momentsIn as $moment) {
            foreach (['period_sheet_ulid', 'accumulated_sheet_ulid'] as $key) {
                if ($moment[$key] !== null) {
                    $ownerOf[(string) $moment[$key]] = (string) $moment['ulid'];
                }
            }
        }

        return array_map(function (array $row) use ($ownerOf, $classificationOf): array {
            $owner = $ownerOf[(string) $row['ulid']] ?? null;

            if ($row['classification'] !== 'new' || $owner === null || $classificationOf->get($owner) === 'new') {
                return $row;
            }

            return [
                'ulid' => $row['ulid'], 'classification' => 'invalid',
                'reason' => $this->t('Esta pauta pertence a um momento que não é restaurado agora; só se restaura com ele.'),
            ];
        }, $sheetRows);
    }
}
