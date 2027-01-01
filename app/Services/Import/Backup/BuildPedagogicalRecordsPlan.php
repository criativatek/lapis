<?php

namespace App\Services\Import\Backup;

use App\Models\AssessmentMoment;
use App\Models\EvidenceRecord;
use App\Models\InterimAssessment;
use App\Models\Intervention;
use App\Models\InterventionReview;
use App\Models\Organization;
use App\Models\Report;
use App\Models\User;
use App\Services\Import\Backup\Concerns\ResolvesBackupReferences;
use Illuminate\Support\Collection;

/**
 * The pedagogical-follow-up tier of the import plan (§14 of the import
 * brief, docs/backup-schema.md): interim assessments ("avaliações
 * intercalares"), pedagogical records ("Registos"), interventions
 * ("Estratégias e Medidas") and their reviews, and finalized reports. Split
 * out of `BuildImportPlan` purely to keep each file small enough for
 * PHPStan to analyse — see that class for the shared new/existing/
 * conflict/invalid vocabulary.
 *
 * None of these feed `BuildResultsProgression`/`ClassResultsCalculator` —
 * they are independent, parallel restorable domains, not calculation
 * inputs — so they run last, needing only classes/enrollments/periods/
 * domains already resolved by `BuildImportPlan` and
 * `BuildAssessmentStructurePlan`.
 *
 * @phpstan-import-type ScaleResolution from ResolvesBackupReferences
 */
class BuildPedagogicalRecordsPlan
{
    use ResolvesBackupReferences;

    /**
     * @param  array<int, array<string, mixed>>  $interimIn
     * @param  array<int, array<string, mixed>>  $evidenceIn
     * @param  array<int, array<string, mixed>>  $interventionsIn
     * @param  array<int, array<string, mixed>>  $interventionReviewsIn
     * @param  array<int, array<string, mixed>>  $reportsIn
     * @param  Collection<string, array<string, mixed>>  $classesByUlid
     * @param  Collection<string, array<string, mixed>>  $enrollmentsByUlid
     * @param  Collection<string, array<string, mixed>>  $periodsByUlid
     * @param  Collection<string, array<string, mixed>>  $domainsByUlid
     * @param  Collection<string, array<string, mixed>>  $academicYearsByLabel
     * @param  list<string>  $recoverEvidence  ulids of the deleted logbook records the teacher chose to recover
     * @param  list<string>  $recoverInterventions  the same for strategies
     * @param  list<string>  $momentUlidsInFile  the consolidation moments the same file carries (M5)
     * @param  array<string, string>  $momentClassUlidsInFile  the class ulid of each of those moments, by moment ulid
     * @param  ScaleResolution|null  $scaleResolution  the scales this restore will find or write
     * @return array{rows: array<string, array<int, array<string, mixed>>>}
     */
    public function build(
        array $interimIn,
        array $evidenceIn,
        array $interventionsIn,
        array $interventionReviewsIn,
        array $reportsIn,
        Organization $destination,
        User $actor,
        Collection $classesByUlid,
        Collection $enrollmentsByUlid,
        Collection $periodsByUlid,
        Collection $domainsByUlid,
        Collection $academicYearsByLabel,
        array $recoverEvidence = [],
        array $recoverInterventions = [],
        array $momentUlidsInFile = [],
        array $momentClassUlidsInFile = [],
        ?array $scaleResolution = null,
    ): array {
        $interimRows = $this->classifyInterimAssessments($interimIn, $destination, $classesByUlid, $periodsByUlid, $actor);
        $interimByUlid = collect($interimRows)->keyBy('ulid');

        $evidenceRows = $this->classifyEvidenceRecords($evidenceIn, $destination, $classesByUlid, $enrollmentsByUlid, $periodsByUlid, $domainsByUlid, $actor, $recoverEvidence);

        if ($scaleResolution !== null) {
            $evidenceRows = $this->noticeDroppedQuickRatings($evidenceRows, $scaleResolution);
        }

        $interventionRows = $this->classifyInterventions($interventionsIn, $destination, $classesByUlid, $enrollmentsByUlid, $periodsByUlid, $domainsByUlid, $actor, $recoverInterventions);
        $interventionsByUlid = collect($interventionRows)->keyBy('ulid');

        $interventionReviewRows = $this->classifyInterventionReviews($interventionReviewsIn, $destination, $interventionsByUlid, $actor);

        $reportRows = $this->classifyReports($reportsIn, $destination, $classesByUlid, $enrollmentsByUlid, $academicYearsByLabel, $periodsByUlid, $interimByUlid, $actor, $momentUlidsInFile, $momentClassUlidsInFile);

        return [
            'rows' => [
                'interim_assessments' => $interimRows,
                'evidence_records' => $evidenceRows,
                'interventions' => $interventionRows,
                'intervention_reviews' => $interventionReviewRows,
                'reports' => $reportRows,
            ],
        ];
    }

    /**
     * `created_by` is nullable since 0.101.4: an author this import cannot
     * map leaves the column empty and carries a notice, instead of
     * invalidating a genuine record. The snapshot itself is copied
     * verbatim, never recomputed: this model is "written once and never
     * updated" by design (§25).
     *
     * @param  array<int, array<string, mixed>>  $interimIn
     * @param  Collection<string, array<string, mixed>>  $classesByUlid
     * @param  Collection<string, array<string, mixed>>  $periodsByUlid
     * @return array<int, array<string, mixed>>
     */
    private function classifyInterimAssessments(array $interimIn, Organization $destination, Collection $classesByUlid, Collection $periodsByUlid, User $actor): array
    {
        $ulids = collect($interimIn)->pluck('ulid');
        $lookups = $this->ulidLookups(InterimAssessment::class, $ulids, $destination);
        $classIds = $classesByUlid->pluck('existing_id')->filter();
        $byBusinessKey = $classIds->isEmpty() ? collect() : InterimAssessment::query()->where('organization_id', $destination->getKey())->whereIn('class_id', $classIds)->whereIn('snapshot_hash', collect($interimIn)->pluck('snapshot_hash'))->get()
            ->keyBy(fn (InterimAssessment $interim): string => "{$interim->class_id}:{$interim->snapshot_hash}");

        return collect($interimIn)->map(function (array $row) use ($classesByUlid, $periodsByUlid, $actor, $lookups, $byBusinessKey): array {
            $existing = $lookups['existing']->get($row['ulid']);

            if ($existing !== null) {
                return ['ulid' => $row['ulid'], 'classification' => $existing->snapshot_hash === $row['snapshot_hash'] ? 'existing' : 'conflict', 'reason' => $existing->snapshot_hash === $row['snapshot_hash'] ? null : $this->conflictReason(), 'existing_id' => $existing->getKey()];
            }

            $class = $classesByUlid->get($row['class_ulid']);
            $classResolvable = $class !== null && in_array($class['classification'], ['new', 'existing'], true);
            $period = $periodsByUlid->get($row['academic_period_ulid']);
            $periodResolvable = $period !== null && in_array($period['classification'], ['new', 'existing'], true);
            $authorId = $this->resolveAuthor($row['created_by_email'], $actor);

            if (! $classResolvable || ! $periodResolvable) {
                return ['ulid' => $row['ulid'], 'classification' => 'invalid', 'reason' => $this->t('A turma ou o período desta avaliação intercalar não podem ser restaurados.')];
            }

            if ($lookups['elsewhere']->has($row['ulid']) && $class['classification'] === 'existing') {
                $match = $byBusinessKey->get("{$class['existing_id']}:{$row['snapshot_hash']}");

                if ($match !== null) {
                    return ['ulid' => $row['ulid'], 'classification' => $match->snapshot_hash === $row['snapshot_hash'] ? 'existing' : 'conflict', 'reason' => $match->snapshot_hash === $row['snapshot_hash'] ? null : $this->conflictReason(), 'existing_id' => $match->getKey()];
                }
            }

            return [
                'ulid' => $row['ulid'], 'classification' => 'new', 'reason' => null, 'preserve_ulid' => ! $lookups['elsewhere']->has($row['ulid']), 'class_ulid' => $row['class_ulid'],
                'academic_period_ulid' => $row['academic_period_ulid'], 'name' => $row['name'], 'reference_date' => $row['reference_date'],
                'note' => $row['note'], 'snapshot_version' => $row['snapshot_version'], 'snapshot' => $row['snapshot'],
                'snapshot_hash' => $row['snapshot_hash'], 'created_by' => $authorId,
                'author_unresolved' => $authorId === null,
                'notice' => $authorId === null ? $this->unresolvedAuthorNotice('desta avaliação intercalar') : null,
            ];
        })->values()->all();
    }

    /**
     * Um registo cuja escala não vai existir no destino entra sem a apreciação rápida: diz-se antes de confirmar.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  ScaleResolution  $scaleResolution
     * @return array<int, array<string, mixed>>
     */
    private function noticeDroppedQuickRatings(array $rows, array $scaleResolution): array
    {
        return array_map(fn (array $row): array => ($row['classification'] ?? null) === 'new'
            && ! $this->resolveScaleLevelRef($row['quick_rating_scale_level'] ?? null, $scaleResolution)['resolvable']
            ? [...$row, 'quick_rating_dropped' => true, 'warning' => $this->t('A apreciação rápida deste registo não é reposta: a escala não está disponível.')]
            : $row, $rows);
    }

    /**
     * `created_by` follows the same authorship rule as interim
     * assessments. Blank stays blank throughout: every
     * type-specific field (homework_status, participation_level, …) is
     * carried through exactly as validated, never defaulted.
     *
     * @param  array<int, array<string, mixed>>  $recordsIn
     * @param  Collection<string, array<string, mixed>>  $classesByUlid
     * @param  Collection<string, array<string, mixed>>  $enrollmentsByUlid
     * @param  Collection<string, array<string, mixed>>  $periodsByUlid
     * @param  Collection<string, array<string, mixed>>  $domainsByUlid
     * @param  array<array-key, string>  $recover  the ulids of the deleted records the teacher chose to recover
     * @return array<int, array<string, mixed>>
     */
    private function classifyEvidenceRecords(array $recordsIn, Organization $destination, Collection $classesByUlid, Collection $enrollmentsByUlid, Collection $periodsByUlid, Collection $domainsByUlid, User $actor, array $recover = []): array
    {
        $ulids = collect($recordsIn)->pluck('ulid');
        $lookups = $this->ulidLookups(EvidenceRecord::class, $ulids, $destination);
        // Issue #61: a record the teacher deleted in the destination after the
        // export is invisible to the lookup above (SoftDeletes scope); it used to be
        // classified `new` and its INSERT collided with the unique ulid, failing the
        // WHOLE restore. Read the deleted ones too: such a row is `deleted`, never
        // written, and only brought back when the teacher chose to.
        $deleted = $this->trashedByUlid(EvidenceRecord::class, $ulids, $destination);
        $classIds = $classesByUlid->pluck('existing_id')->filter();
        $candidates = $classIds->isEmpty() ? collect() : EvidenceRecord::withTrashed()->where('organization_id', $destination->getKey())->whereIn('class_id', $classIds)->get();

        return collect($recordsIn)->map(function (array $row) use ($classesByUlid, $enrollmentsByUlid, $periodsByUlid, $domainsByUlid, $actor, $lookups, $deleted, $candidates, $recover, $destination): array {
            $deletedSinceExport = $deleted->get($row['ulid']);

            if ($deletedSinceExport !== null) {
                return $this->deletedRow($deletedSinceExport, $row['ulid'], $recover, $actor, $destination);
            }

            $existing = $lookups['existing']->get($row['ulid']);

            if ($existing !== null) {
                return ['ulid' => $row['ulid'], 'classification' => $existing->description === $row['description'] ? 'existing' : 'conflict', 'reason' => $existing->description === $row['description'] ? null : $this->conflictReason(), 'existing_id' => $existing->getKey()];
            }

            $class = $classesByUlid->get($row['class_ulid']);
            $classResolvable = $class !== null && in_array($class['classification'], ['new', 'existing'], true);
            $enrollment = $row['enrollment_ulid'] !== null ? $enrollmentsByUlid->get($row['enrollment_ulid']) : null;
            $enrollmentResolvable = $row['enrollment_ulid'] === null || ($enrollment !== null && in_array($enrollment['classification'], ['new', 'existing'], true));
            $period = $row['academic_period_ulid'] !== null ? $periodsByUlid->get($row['academic_period_ulid']) : null;
            $periodResolvable = $row['academic_period_ulid'] === null || ($period !== null && in_array($period['classification'], ['new', 'existing'], true));
            $domain = $row['domain_ulid'] !== null ? $domainsByUlid->get($row['domain_ulid']) : null;
            $domainResolvable = $row['domain_ulid'] === null || ($domain !== null && in_array($domain['classification'], ['new', 'existing'], true));
            $authorId = $this->resolveAuthor($row['created_by_email'], $actor);

            if (! $classResolvable || ! $enrollmentResolvable || ! $periodResolvable || ! $domainResolvable) {
                return ['ulid' => $row['ulid'], 'classification' => 'invalid', 'reason' => $this->t('A turma, a inscrição, o período ou o domínio deste registo não podem ser restaurados.')];
            }

            if ($lookups['elsewhere']->has($row['ulid']) && $class['classification'] === 'existing'
                && ($enrollment === null || $enrollment['classification'] === 'existing')
                && ($period === null || $period['classification'] === 'existing')
                && ($domain === null || $domain['classification'] === 'existing')) {
                $matches = $candidates->filter(fn (EvidenceRecord $record): bool => $record->class_id === $class['existing_id']
                    && $record->enrollment_id === ($enrollment['existing_id'] ?? null)
                    && $record->academic_period_id === ($period['existing_id'] ?? null)
                    && $record->domain_id === ($domain['existing_id'] ?? null)
                    && $record->kind->value === $row['kind'] && $record->occurred_at->toIso8601String() === $row['occurred_at']
                    && $record->description === $row['description']);
                // A live twin wins over a deleted one.
                $match = $matches->first(fn (EvidenceRecord $record): bool => ! $record->trashed()) ?? $matches->first();

                if ($match !== null && $match->trashed()) {
                    return $this->deletedRow($match, $row['ulid'], $recover, $actor, $destination);
                }

                if ($match !== null) {
                    return ['ulid' => $row['ulid'], 'classification' => $match->description === $row['description'] ? 'existing' : 'conflict', 'reason' => $match->description === $row['description'] ? null : $this->conflictReason(), 'existing_id' => $match->getKey()];
                }
            }

            return [
                'ulid' => $row['ulid'], 'classification' => 'new', 'reason' => null, 'preserve_ulid' => ! $lookups['elsewhere']->has($row['ulid']), 'class_ulid' => $row['class_ulid'],
                'enrollment_ulid' => $row['enrollment_ulid'], 'academic_period_ulid' => $row['academic_period_ulid'],
                'domain_ulid' => $row['domain_ulid'], 'quick_rating_scale_level' => $row['quick_rating_scale_level'],
                'occurred_at' => $row['occurred_at'], 'kind' => $row['kind'],
                'description' => $row['description'], 'activity_include_in_report' => $row['activity_include_in_report'],
                'homework_status' => $row['homework_status'], 'participation_level' => $row['participation_level'],
                'activity_evaluation' => $row['activity_evaluation'], 'disciplinary_severity' => $row['disciplinary_severity'],
                // v57 (Fase 1 dos registos) — absent in a backup ≤56: null and no materials. The
                // materials travel with (and only with) a record written as new: a record that is
                // `existing`, `deleted` or `invalid` never gets materials from the file.
                'unavailability_reason' => $row['unavailability_reason'] ?? null, 'quick_phrases' => $row['quick_phrases'] ?? null,
                'lesson_ulid' => $row['lesson_ulid'] ?? null, 'materials' => $row['materials'] ?? [],
                'severity_scheme' => $row['severity_scheme'] ?? null,
                'created_by' => $authorId,
                'author_unresolved' => $authorId === null,
                'notice' => $authorId === null ? $this->unresolvedAuthorNotice('deste registo') : null,
            ];
        })->values()->all();
    }

    /**
     * `created_by` follows the same authorship rule.
     * `enrollment_id` (legacy single-student) and the participant pivot are
     * both restored, but only the ulids that resolve — an unresolvable
     * participant is dropped from the list rather than blocking the whole
     * intervention, mirroring how a malformed row degrades independently
     * elsewhere in this importer.
     *
     * @param  array<int, array<string, mixed>>  $interventionsIn
     * @param  Collection<string, array<string, mixed>>  $classesByUlid
     * @param  Collection<string, array<string, mixed>>  $enrollmentsByUlid
     * @param  Collection<string, array<string, mixed>>  $periodsByUlid
     * @param  Collection<string, array<string, mixed>>  $domainsByUlid
     * @param  array<array-key, string>  $recover  the ulids of the deleted records the teacher chose to recover
     * @return array<int, array<string, mixed>>
     */
    private function classifyInterventions(array $interventionsIn, Organization $destination, Collection $classesByUlid, Collection $enrollmentsByUlid, Collection $periodsByUlid, Collection $domainsByUlid, User $actor, array $recover = []): array
    {
        $ulids = collect($interventionsIn)->pluck('ulid');
        $lookups = $this->ulidLookups(Intervention::class, $ulids, $destination);
        $deleted = $this->trashedByUlid(Intervention::class, $ulids, $destination);
        $classIds = $classesByUlid->pluck('existing_id')->filter();
        $candidates = $classIds->isEmpty() ? collect() : Intervention::withTrashed()->where('organization_id', $destination->getKey())->whereIn('class_id', $classIds)->get();

        return collect($interventionsIn)->map(function (array $row) use ($classesByUlid, $enrollmentsByUlid, $periodsByUlid, $domainsByUlid, $actor, $lookups, $candidates, $deleted, $recover, $destination): array {
            $deletedSinceExport = $deleted->get($row['ulid']);

            if ($deletedSinceExport !== null) {
                return $this->deletedRow($deletedSinceExport, $row['ulid'], $recover, $actor, $destination, ['title' => $row['title']]);
            }

            $existing = $lookups['existing']->get($row['ulid']);

            if ($existing !== null) {
                return ['ulid' => $row['ulid'], 'classification' => $existing->title === $row['title'] ? 'existing' : 'conflict', 'reason' => $existing->title === $row['title'] ? null : $this->conflictReason(), 'existing_id' => $existing->getKey()];
            }

            $class = $classesByUlid->get($row['class_ulid']);
            $classResolvable = $class !== null && in_array($class['classification'], ['new', 'existing'], true);
            $enrollment = $row['enrollment_ulid'] !== null ? $enrollmentsByUlid->get($row['enrollment_ulid']) : null;
            $enrollmentResolvable = $row['enrollment_ulid'] === null || ($enrollment !== null && in_array($enrollment['classification'], ['new', 'existing'], true));
            $period = $row['academic_period_ulid'] !== null ? $periodsByUlid->get($row['academic_period_ulid']) : null;
            $periodResolvable = $row['academic_period_ulid'] === null || ($period !== null && in_array($period['classification'], ['new', 'existing'], true));
            $domain = $row['domain_ulid'] !== null ? $domainsByUlid->get($row['domain_ulid']) : null;
            $domainResolvable = $row['domain_ulid'] === null || ($domain !== null && in_array($domain['classification'], ['new', 'existing'], true));
            $authorId = $this->resolveAuthor($row['created_by_email'], $actor);

            if (! $classResolvable || ! $enrollmentResolvable || ! $periodResolvable || ! $domainResolvable) {
                return ['ulid' => $row['ulid'], 'classification' => 'invalid', 'reason' => $this->t('A turma, a inscrição, o período ou o domínio desta estratégia não podem ser restaurados.')];
            }

            if ($lookups['elsewhere']->has($row['ulid']) && $class['classification'] === 'existing'
                && ($enrollment === null || $enrollment['classification'] === 'existing')
                && ($period === null || $period['classification'] === 'existing')
                && ($domain === null || $domain['classification'] === 'existing')) {
                $matches = $candidates->filter(fn (Intervention $intervention): bool => $intervention->class_id === $class['existing_id']
                    && $intervention->enrollment_id === ($enrollment['existing_id'] ?? null)
                    && $intervention->academic_period_id === ($period['existing_id'] ?? null)
                    && $intervention->domain_id === ($domain['existing_id'] ?? null)
                    && $intervention->target_type->value === $row['target_type'] && $intervention->title === $row['title']
                    && $intervention->description === $row['description'] && $intervention->started_on->toDateString() === $row['started_on']);
                $match = $matches->first(fn (Intervention $intervention): bool => ! $intervention->trashed()) ?? $matches->first();

                if ($match !== null && $match->trashed()) {
                    return $this->deletedRow($match, $row['ulid'], $recover, $actor, $destination, ['title' => $row['title']]);
                }

                if ($match !== null) {
                    return ['ulid' => $row['ulid'], 'classification' => $match->title === $row['title'] ? 'existing' : 'conflict', 'reason' => $match->title === $row['title'] ? null : $this->conflictReason(), 'existing_id' => $match->getKey()];
                }
            }

            $participantUlids = $row['participant_enrollment_ulids'];
            $resolvableParticipants = is_array($participantUlids)
                ? collect($participantUlids)
                    ->filter(fn (string $ulid): bool => in_array($enrollmentsByUlid->get($ulid)['classification'] ?? null, ['new', 'existing'], true))
                    ->values()->all()
                : [];
            $notRestorable = (is_array($participantUlids) ? count($participantUlids) : 0) - count($resolvableParticipants);

            return [
                'ulid' => $row['ulid'], 'classification' => 'new', 'reason' => null, 'preserve_ulid' => ! $lookups['elsewhere']->has($row['ulid']), 'class_ulid' => $row['class_ulid'],
                'warning' => $notRestorable > 0 ? $this->t(':count participante(s) desta estratégia não podem ser associados, porque a inscrição não pode ser restaurada.', ['count' => (string) $notRestorable]) : null,
                'enrollment_ulid' => $row['enrollment_ulid'], 'participant_enrollment_ulids' => $resolvableParticipants,
                'academic_period_ulid' => $row['academic_period_ulid'], 'domain_ulid' => $row['domain_ulid'],
                'target_type' => $row['target_type'], 'intervention_type' => $row['intervention_type'], 'motive_code' => $row['motive_code'],
                'motive_label' => $row['motive_label'], 'strategy_code' => $row['strategy_code'], 'strategy_label' => $row['strategy_label'],
                'objective' => $row['objective'], 'domain_relation' => $row['domain_relation'], 'title' => $row['title'],
                'description' => $row['description'], 'description_source' => $row['description_source'], 'status' => $row['status'],
                'started_on' => $row['started_on'], 'expected_end_on' => $row['expected_end_on'], 'concluded_on' => $row['concluded_on'],
                'review_on' => $row['review_on'], 'available_for_reports' => $row['available_for_reports'], 'include_in_report' => $row['include_in_report'] ?? false,
                'intervention_type_label' => $row['intervention_type_label'] ?? null, 'purpose' => $row['purpose'] ?? null, 'frequency' => $row['frequency'] ?? null,
                'tracking_indicator' => $row['tracking_indicator'] ?? null, 'origin' => $row['origin'] ?? null,
                'support_measure_level' => $row['support_measure_level'], 'support_measure_code' => $row['support_measure_code'],
                'evaluation_adaptation_code' => $row['evaluation_adaptation_code'], 'legal_mapping_source' => $row['legal_mapping_source'],
                // Carried through the plan or the write never sees it: the
                // writer reads the PLAN row, not the validated row, so a field
                // that stops here is silently null on restore — which left the
                // pivot stamped and the intervention itself not.
                'legal_framework_code' => $row['legal_framework_code'] ?? null,
                'created_batch_ulid' => $row['created_batch_ulid'] ?? null, 'support_measures' => $row['support_measures'] ?? [],
                // v50 (EE06) — pela mesma razão: o que não passa pelo plano não se restaura.
                'curricular_changes' => $row['curricular_changes'] ?? null,
                'curricular_expectations' => $row['curricular_expectations'] ?? null,
                'curricular_assessment' => $row['curricular_assessment'] ?? null,
                'created_by' => $authorId,
                'author_unresolved' => $authorId === null,
                'notice' => $authorId === null ? $this->unresolvedAuthorNotice('desta estratégia') : null,
            ];
        })->values()->all();
    }

    /**
     * `reviewed_by` follows the same authorship rule.
     *
     * @param  array<int, array<string, mixed>>  $reviewsIn
     * @param  Collection<string, array<string, mixed>>  $interventionsByUlid
     * @return array<int, array<string, mixed>>
     */
    private function classifyInterventionReviews(array $reviewsIn, Organization $destination, Collection $interventionsByUlid, User $actor): array
    {
        $ulids = collect($reviewsIn)->pluck('ulid');
        $lookups = $this->ulidLookups(InterventionReview::class, $ulids, $destination);
        $interventionIds = $interventionsByUlid->pluck('existing_id')->filter();
        $candidates = $interventionIds->isEmpty() ? collect() : InterventionReview::query()->where('organization_id', $destination->getKey())->whereIn('intervention_id', $interventionIds)->get();

        return collect($reviewsIn)->map(function (array $row) use ($interventionsByUlid, $actor, $lookups, $candidates): array {
            if ($this->isDeleted($interventionsByUlid->get($row['intervention_ulid']))) {
                return $this->inheritedDeletedRow($row['ulid']);
            }

            $existing = $lookups['existing']->get($row['ulid']);

            if ($existing !== null) {
                return ['ulid' => $row['ulid'], 'classification' => $existing->reviewed_on->toDateString() === $row['reviewed_on'] ? 'existing' : 'conflict', 'reason' => $existing->reviewed_on->toDateString() === $row['reviewed_on'] ? null : $this->conflictReason(), 'existing_id' => $existing->getKey()];
            }

            $intervention = $interventionsByUlid->get($row['intervention_ulid']);
            $resolvable = $intervention !== null && in_array($intervention['classification'], ['new', 'existing'], true);
            $authorId = $this->resolveAuthor($row['reviewed_by_email'], $actor);

            if (! $resolvable) {
                return ['ulid' => $row['ulid'], 'classification' => 'invalid', 'reason' => $this->t('A estratégia desta revisão não pode ser restaurada.')];
            }

            if ($lookups['elsewhere']->has($row['ulid']) && $intervention['classification'] === 'existing') {
                $match = $candidates->first(fn (InterventionReview $review): bool => $review->intervention_id === $intervention['existing_id']
                    && $review->reviewed_on->toDateString() === $row['reviewed_on'] && $review->effectiveness?->value === $row['effectiveness']
                    && $review->implementation?->value === $row['implementation'] && $review->adequacy?->value === $row['adequacy']
                    && $review->decision?->value === $row['decision']
                    && $review->notes === $row['notes']);

                if ($match !== null) {
                    return ['ulid' => $row['ulid'], 'classification' => 'existing', 'reason' => null, 'existing_id' => $match->getKey()];
                }
            }

            return [
                'ulid' => $row['ulid'], 'classification' => 'new', 'reason' => null, 'preserve_ulid' => ! $lookups['elsewhere']->has($row['ulid']), 'intervention_ulid' => $row['intervention_ulid'],
                'reviewed_on' => $row['reviewed_on'], 'effectiveness' => $row['effectiveness'],
                'implementation' => $row['implementation'], 'adequacy' => $row['adequacy'], 'decision' => $row['decision'], 'notes' => $row['notes'], 'reviewed_by' => $authorId,
                'author_unresolved' => $authorId === null,
                'notice' => $authorId === null ? $this->unresolvedAuthorNotice('desta revisão') : null,
            ];
        })->values()->all();
    }

    /**
     * `created_by` follows the same authorship rule; `finalized_by` has
     * always been nullable and is simply left empty when unmappable.
     * Only finalized reports ever reach this method (GenerateDataExport
     * never exports a draft) — `document`/`document_hash` are the frozen
     * artifact of record and are copied verbatim, never regenerated and
     * never re-run through AI (§28-29 of the import brief: there is none
     * to call).
     *
     * @param  array<int, array<string, mixed>>  $reportsIn
     * @param  Collection<string, array<string, mixed>>  $classesByUlid
     * @param  Collection<string, array<string, mixed>>  $enrollmentsByUlid
     * @param  Collection<string, array<string, mixed>>  $academicYearsByLabel
     * @param  Collection<string, array<string, mixed>>  $periodsByUlid
     * @param  Collection<string, array<string, mixed>>  $interimAssessmentsByUlid
     * @param  list<string>  $momentUlidsInFile
     * @param  array<string, string>  $momentClassUlidsInFile
     * @return array<int, array<string, mixed>>
     */
    private function classifyReports(array $reportsIn, Organization $destination, Collection $classesByUlid, Collection $enrollmentsByUlid, Collection $academicYearsByLabel, Collection $periodsByUlid, Collection $interimAssessmentsByUlid, User $actor, array $momentUlidsInFile = [], array $momentClassUlidsInFile = []): array
    {
        $ulids = collect($reportsIn)->pluck('ulid');
        // M5: os momentos de que um relatório histórico depende — os que vêm no ficheiro e os que a conta já tem.
        $momentUlidsWanted = collect($reportsIn)->pluck('assessment_moment_ulid')->filter()->unique()->values();
        $momentUlidsKnown = $momentUlidsWanted->isEmpty() ? collect() : AssessmentMoment::query()
            ->where('organization_id', $destination->getKey())->whereIn('ulid', $momentUlidsWanted)->pluck('ulid');
        // A turma (id) dos momentos que a conta já tem, para saber se um relatório se pode ligar a eles.
        $momentClassIdsKnown = $momentUlidsWanted->isEmpty() ? collect() : AssessmentMoment::query()
            ->where('organization_id', $destination->getKey())->whereIn('ulid', $momentUlidsWanted)->pluck('class_id', 'ulid');
        $lookups = $this->ulidLookups(Report::class, $ulids, $destination);
        $byUlidForSelfRef = collect($reportsIn)->keyBy('ulid');
        $byBusinessKey = Report::query()->where('organization_id', $destination->getKey())->whereIn('document_hash', collect($reportsIn)->pluck('document_hash'))->get()
            ->keyBy(fn (Report $report): string => ($report->class_id ?? 'null').":{$report->document_hash}");

        return collect($reportsIn)->map(function (array $row) use ($classesByUlid, $enrollmentsByUlid, $academicYearsByLabel, $periodsByUlid, $interimAssessmentsByUlid, $actor, $lookups, $byUlidForSelfRef, $byBusinessKey, $momentUlidsInFile, $momentUlidsKnown, $momentClassUlidsInFile, $momentClassIdsKnown): array {
            $existing = $lookups['existing']->get($row['ulid']);

            if ($existing !== null) {
                return ['ulid' => $row['ulid'], 'classification' => $existing->document_hash === $row['document_hash'] ? 'existing' : 'conflict', 'reason' => $existing->document_hash === $row['document_hash'] ? null : $this->conflictReason(), 'existing_id' => $existing->getKey()];
            }

            $class = $row['class_ulid'] !== null ? $classesByUlid->get($row['class_ulid']) : null;
            $classResolvable = $row['class_ulid'] === null || ($class !== null && in_array($class['classification'], ['new', 'existing'], true));
            $enrollment = $row['enrollment_ulid'] !== null ? $enrollmentsByUlid->get($row['enrollment_ulid']) : null;
            $enrollmentResolvable = $row['enrollment_ulid'] === null || ($enrollment !== null && in_array($enrollment['classification'], ['new', 'existing'], true));
            $academicYear = $row['academic_year'] !== null ? YearReference::find($academicYearsByLabel, $row) : null;
            $academicYearResolvable = $row['academic_year'] === null || ($academicYear !== null && in_array($academicYear['classification'], ['new', 'existing'], true));
            $period = $row['academic_period_ulid'] !== null ? $periodsByUlid->get($row['academic_period_ulid']) : null;
            $periodResolvable = $row['academic_period_ulid'] === null || ($period !== null && in_array($period['classification'], ['new', 'existing'], true));
            $interim = $row['interim_assessment_ulid'] !== null ? $interimAssessmentsByUlid->get($row['interim_assessment_ulid']) : null;
            $interimResolvable = $row['interim_assessment_ulid'] === null || ($interim !== null && in_array($interim['classification'], ['new', 'existing'], true));
            $authorId = $this->resolveAuthor($row['created_by_email'], $actor);

            if (! $classResolvable || ! $enrollmentResolvable || ! $academicYearResolvable || ! $periodResolvable || ! $interimResolvable) {
                return ['ulid' => $row['ulid'], 'classification' => 'invalid', 'reason' => $this->t('A turma, a inscrição, o ano letivo, o período ou a avaliação intercalar deste relatório não podem ser restaurados.')];
            }

            if ($lookups['elsewhere']->has($row['ulid']) && ($class === null || $class['classification'] === 'existing')) {
                $match = $byBusinessKey->get(($class['existing_id'] ?? 'null').":{$row['document_hash']}");

                if ($match !== null) {
                    return ['ulid' => $row['ulid'], 'classification' => $match->document_hash === $row['document_hash'] ? 'existing' : 'conflict', 'reason' => $match->document_hash === $row['document_hash'] ? null : $this->conflictReason(), 'existing_id' => $match->getKey()];
                }
            }

            // Sem o momento (nem no ficheiro nem na conta), o relatório finalizado restaura-se na mesma,
            // com o seu documento, mas sem base: a pré-visualização di-lo (M5).
            $momentUlid = $row['assessment_moment_ulid'] ?? null;
            $momentMissing = $momentUlid !== null && ! in_array($momentUlid, $momentUlidsInFile, true) && ! $momentUlidsKnown->contains($momentUlid);

            // O momento existe, mas é de outra turma: o restauro nunca liga por cima de turmas (M5).
            $momentOtherClass = false;

            if ($momentUlid !== null && ! $momentMissing) {
                $momentOtherClass = in_array($momentUlid, $momentUlidsInFile, true)
                    ? ($momentClassUlidsInFile[$momentUlid] ?? null) !== $row['class_ulid']
                    : (int) $momentClassIdsKnown->get($momentUlid) !== (int) ($class['existing_id'] ?? 0);
            }

            $basedOnUlid = $row['based_on_report_ulid'];
            $basedOn = $basedOnUlid !== null ? $byUlidForSelfRef->get($basedOnUlid) : null;

            return [
                'ulid' => $row['ulid'], 'classification' => 'new', 'reason' => null, 'preserve_ulid' => ! $lookups['elsewhere']->has($row['ulid']), 'type' => $row['type'], 'title' => $row['title'],
                'tone' => $row['tone'], 'scope_kind' => $row['scope_kind'], 'scope_label' => $row['scope_label'],
                'starts_on' => $row['starts_on'], 'ends_on' => $row['ends_on'], 'class_ulid' => $row['class_ulid'],
                'enrollment_ulid' => $row['enrollment_ulid'], 'academic_year_ulid' => $academicYear['ulid'] ?? null,
                'academic_year_id' => $academicYear['existing_id'] ?? null,
                'academic_period_ulid' => $row['academic_period_ulid'], 'interim_assessment_ulid' => $row['interim_assessment_ulid'],
                'assessment_moment_ulid' => $momentUlid,
                'warning' => $momentMissing ? $this->t('O momento consolidado em que este relatório se apoiava não vem no ficheiro nem existe nesta conta: o relatório fica sem base. O documento finalizado não é afetado.')
                    : ($momentOtherClass ? $this->t('O momento consolidado em que este relatório se apoiava é de outra turma: o relatório fica sem base. O documento finalizado não é afetado.') : null),
                'document' => $row['document'], 'document_version' => $row['document_version'], 'document_hash' => $row['document_hash'],
                'finalized_at' => $row['finalized_at'], 'finalized_by' => $this->resolveAuthor($row['finalized_by_email'], $actor),
                'created_by' => $authorId, 'based_on_report_ulid' => $basedOn !== null ? $basedOnUlid : null,
                'author_unresolved' => $authorId === null,
                'notice' => $authorId === null ? $this->unresolvedAuthorNotice('deste relatório') : null,
                'template_key' => $row['template_key'], 'template_snapshot' => $row['template_snapshot'],
            ];
        })->values()->all();
    }
}
