<?php

namespace App\Actions\DataImports;

use App\Actions\DataImports\Concerns\ResolvesWrittenReferences;
use App\Actions\Evidence\LinkWarningToFacts;
use App\Models\EvidenceRecord;
use App\Models\EvidenceRecordConsequence;
use App\Models\EvidenceRecordMaterial;
use App\Models\InterimAssessment;
use App\Models\Intervention;
use App\Models\InterventionReview;
use App\Models\Lesson;
use App\Models\Organization;
use App\Models\Report;
use App\Models\User;

/**
 * Writes the pedagogical-follow-up tier a validated backup's plan already
 * classified: interim assessments ("avaliações intercalares"), pedagogical
 * records ("Registos"), interventions ("Estratégias e Medidas") and their
 * reviews, finalized reports. Split out of `ExecuteDataImport` purely to
 * keep each file small enough for PHPStan to analyse.
 *
 * Only rows classified `new` by the plan are ever written (§12 of the
 * import brief). `document`/`document_hash` on a report and `snapshot`/
 * `snapshot_hash` on an interim assessment are copied verbatim — frozen
 * artifacts of record, never regenerated and never re-run through AI
 * (§28-29: there is none to call).
 */
class WritePedagogicalRecords
{
    use ResolvesWrittenReferences;

    /**
     * Source ulid → destination ulid of every logbook record the last
     * `write()` created (they differ only for a clone, when the source ulid
     * belongs to another organization). The follow-up tier (schema v15) reads
     * it to point a restored «Registado no Inovar» declaration at the records
     * it covered.
     *
     * @var array<string, string>
     */
    public array $evidenceRecordUlids = [];

    /**
     * Schema v57 — the records this restore wrote that were written from a lesson: record id →
     * [class id, the FILE's lesson ulid]. The lessons are written after the records, so the link
     * is made by `anchorLessons()` once they exist.
     *
     * @var array<int, array{class_id: int, lesson_ulid: string}>
     */
    public array $pendingLessonLinks = [];

    /**
     * Source ulid → id of every interim assessment the destination has after the last
     * `write()` (`new` ∪ `existing` ∪ `conflict`, as `writeInterimAssessments()` maps them).
     * The saved Pautas and the consolidation moments (schema v25) point at them.
     *
     * @var array<string, int>
     */
    public array $interimIds = [];

    /**
     * Source ulid → id of every report this restore wrote (M5: the moment they rest on is anchored after the moments are written).
     *
     * @var array<string, int>
     */
    public array $reportIds = [];

    /**
     * v50 (EE06) — the measures this restore wrote or found, by the FILE's ulid: the goals that
     * name them are written later (WriteStudentGoals).
     *
     * @var array<string, int>
     */
    public array $interventionIds = [];

    /**
     * @param  array<int, array<string, mixed>>  $interimRows
     * @param  array<int, array<string, mixed>>  $evidenceRows
     * @param  array<int, array<string, mixed>>  $interventionRows
     * @param  array<int, array<string, mixed>>  $interventionReviewRows
     * @param  array<int, array<string, mixed>>  $reportRows
     * @param  array<string, int>  $classesByUlid
     * @param  array<string, int>  $enrollmentsByUlid
     * @param  array<string, int>  $periodsByUlid
     * @param  array<string, int>  $domainsByUlid
     * @param  array<string, int>  $scalesByRef
     * @param  array<string, int>  $scaleLevelsByRef
     * @param  array<string, int>  $academicYearsByUlid
     * @return array<string, int>
     */
    public function write(
        array $interimRows,
        array $evidenceRows,
        array $interventionRows,
        array $interventionReviewRows,
        array $reportRows,
        Organization $organization,
        array $classesByUlid,
        array $enrollmentsByUlid,
        array $periodsByUlid,
        array $domainsByUlid,
        array $scalesByRef,
        array $scaleLevelsByRef,
        array $academicYearsByUlid,
    ): array {
        ['byUlid' => $interimByUlid, 'created' => $interimCreated] = $this->writeInterimAssessments($interimRows, $classesByUlid, $periodsByUlid);
        $this->interimIds = $interimByUlid;
        $this->reportIds = [];
        // The enrollment map is new ∪ existing: whatever is restored into a
        // class that already exists keeps its student. An enrollment the plan
        // vouched for that does not resolve aborts the restore
        // (resolveRequiredId) instead of leaving a record without its student.
        $evidenceCreated = $this->writeEvidenceRecords($evidenceRows, $classesByUlid, $enrollmentsByUlid, $periodsByUlid, $domainsByUlid, $scalesByRef, $scaleLevelsByRef);
        ['byUlid' => $interventionsByUlid, 'created' => $interventionsCreated] = $this->writeInterventions($interventionRows, $classesByUlid, $enrollmentsByUlid, $periodsByUlid, $domainsByUlid);
        $this->interventionIds = $interventionsByUlid;
        $reviewsCreated = $this->writeInterventionReviews($interventionReviewRows, $interventionsByUlid);
        $reportsCreated = $this->writeReports($reportRows, $classesByUlid, $enrollmentsByUlid, $periodsByUlid, $interimByUlid, $academicYearsByUlid);

        return [
            'interim_assessments' => $interimCreated,
            'evidence_records' => $evidenceCreated,
            'interventions' => $interventionsCreated,
            'intervention_reviews' => $reviewsCreated,
            'reports' => $reportsCreated,
        ];
    }

    /**
     * Schema v57 — «Advertência (G2) associada aos factos». A link is written ONLY between two
     * records THIS restore wrote as new, and only if it passes the same rules as a link made on
     * screen (LinkWarningToFacts): a live incident G2 and a live eligible fact (never the unavailable
     * equipment), the same student (not null), class and organization, the fact without another
     * warning. Anything else is DROPPED — silently, never an error and never a partial link — and
     * counted, so the summary can say how many did not come back. An existing record never gets a
     * link from the file.
     *
     * The author is the person restoring when the file says it was them; otherwise the warning's own
     * author, or the person restoring when that is unknown too (the column is required).
     *
     * @param  array<int, array{consequence_ulid: string, fact_ulid: string, created_by_email: string|null}>  $rows
     * @return array{created: int, dropped: int}
     */
    public function writeConsequences(array $rows, User $actor): array
    {
        $created = 0;
        $dropped = 0;
        $seenFacts = [];

        foreach ($rows as $row) {
            $warningUlid = $this->evidenceRecordUlids[$row['consequence_ulid']] ?? null;
            $factUlid = $this->evidenceRecordUlids[$row['fact_ulid']] ?? null;
            $warning = $warningUlid === null ? null : EvidenceRecord::query()->where('ulid', $warningUlid)->first();
            $fact = $factUlid === null ? null : EvidenceRecord::query()->where('ulid', $factUlid)->first();

            if ($warning === null || $fact === null || isset($seenFacts[$fact->getKey()]) || ! $this->linkable($warning, $fact)) {
                $dropped++;

                continue;
            }

            $seenFacts[$fact->getKey()] = true;
            $author = $row['created_by_email'] !== null && strcasecmp($row['created_by_email'], (string) $actor->email) === 0
                ? $actor->getKey()
                : ($warning->created_by ?? $actor->getKey());

            $link = new EvidenceRecordConsequence;
            $link->forceFill([
                'organization_id' => $warning->organization_id,
                'consequence_record_id' => $warning->getKey(),
                'fact_record_id' => $fact->getKey(),
                'created_by' => $author,
            ])->save();
            $created++;
        }

        return ['created' => $created, 'dropped' => $dropped];
    }

    private function linkable(EvidenceRecord $warning, EvidenceRecord $fact): bool
    {
        return $warning->isLinkableWarning()
            && $fact->isWarningEligibleFact()
            // Como ao associar: nunca um facto de um dia posterior ao da advertência.
            && $fact->occurred_at->toDateString() <= $warning->occurred_at->toDateString()
            && $warning->enrollment_id !== null
            && (int) $warning->enrollment_id === (int) $fact->enrollment_id
            && (int) $warning->class_id === (int) $fact->class_id
            && (int) $warning->organization_id === (int) $fact->organization_id
            && LinkWarningToFacts::schoolClasses()->whereKey($warning->class_id)->exists()
            && ! EvidenceRecordConsequence::query()->where('fact_record_id', $fact->getKey())->exists();
    }

    /**
     * Schema v57 — links the records this restore wrote to the lesson they were written from,
     * once the lessons exist (new ∪ existing, by the FILE's ulid). A lesson that did not travel,
     * or that is not of the record's class, leaves the record without a lesson — never guessed.
     *
     * @param  array<string, int>  $lessonIdsByUlid
     */
    public function anchorLessons(array $lessonIdsByUlid): int
    {
        $linked = 0;

        foreach ($this->pendingLessonLinks as $recordId => $link) {
            $lessonId = $lessonIdsByUlid[$link['lesson_ulid']] ?? null;

            if ($lessonId === null || ! Lesson::query()->whereKey($lessonId)->where('class_id', $link['class_id'])->exists()) {
                continue;
            }

            $linked += EvidenceRecord::query()->whereKey($recordId)->update(['lesson_id' => $lessonId]);
        }

        $this->pendingLessonLinks = [];

        return $linked;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, int>  $classesByUlid
     * @param  array<string, int>  $periodsByUlid
     * @return array{byUlid: array<string, int>, created: int}
     */
    private function writeInterimAssessments(array $rows, array $classesByUlid, array $periodsByUlid): array
    {
        $byUlid = [];
        $created = 0;

        foreach ($rows as $row) {
            if ($row['classification'] === 'new') {
                $classId = $this->resolveId($row['class_ulid'], $classesByUlid);
                $periodId = $this->resolveId($row['academic_period_ulid'], $periodsByUlid);

                if ($classId === null || $periodId === null) {
                    continue;
                }

                $interim = new InterimAssessment;
                $interim->forceFill([
                    'ulid' => $this->writableUlid($row), 'class_id' => $classId, 'academic_period_id' => $periodId, 'name' => $row['name'],
                    'reference_date' => $row['reference_date'], 'note' => $row['note'], 'snapshot_version' => $row['snapshot_version'],
                    'snapshot' => $row['snapshot'], 'snapshot_hash' => $row['snapshot_hash'], 'created_by' => $row['created_by'],
                    'created_at' => now(),
                ]);
                $interim->save();
                $byUlid[$row['ulid']] = $interim->getKey();
                $created++;
            } elseif (in_array($row['classification'], ['existing', 'conflict'], true) && isset($row['existing_id'])) {
                $byUlid[$row['ulid']] = (int) $row['existing_id'];
            }
        }

        return ['byUlid' => $byUlid, 'created' => $created];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, int>  $classesByUlid
     * @param  array<string, int>  $enrollmentsByUlid
     * @param  array<string, int>  $periodsByUlid
     * @param  array<string, int>  $domainsByUlid
     * @param  array<string, int>  $scalesByRef
     * @param  array<string, int>  $scaleLevelsByRef
     */
    private function writeEvidenceRecords(array $rows, array $classesByUlid, array $enrollmentsByUlid, array $periodsByUlid, array $domainsByUlid, array $scalesByRef, array $scaleLevelsByRef): int
    {
        $created = 0;
        $this->evidenceRecordUlids = [];
        $this->pendingLessonLinks = [];

        foreach ($rows as $row) {
            if ($row['classification'] !== 'new') {
                continue;
            }

            $classId = $this->resolveId($row['class_ulid'], $classesByUlid);

            if ($classId === null) {
                continue;
            }

            $record = new EvidenceRecord;
            $record->forceFill([
                'ulid' => $this->writableUlid($row), 'class_id' => $classId, 'enrollment_id' => $this->resolveRequiredId($row['enrollment_ulid'], $enrollmentsByUlid, 'enrollment'),
                'academic_period_id' => $this->resolveId($row['academic_period_ulid'], $periodsByUlid),
                'domain_id' => $this->resolveId($row['domain_ulid'], $domainsByUlid),
                'quick_rating_scale_level_id' => $this->resolveScaleLevelId($row['quick_rating_scale_level'], $scalesByRef, $scaleLevelsByRef),
                'occurred_at' => $row['occurred_at'], 'kind' => $row['kind'], 'description' => $row['description'],
                'activity_include_in_report' => $row['activity_include_in_report'], 'homework_status' => $row['homework_status'],
                'participation_level' => $row['participation_level'], 'activity_evaluation' => $row['activity_evaluation'],
                'disciplinary_severity' => $row['disciplinary_severity'], 'created_by' => $row['created_by'],
                // v57 — null in a backup ≤56.
                'unavailability_reason' => $row['unavailability_reason'] ?? null,
                'quick_phrases' => $row['quick_phrases'] ?? null,
                // v57 — null in a backup ≤56: the historical reading of G2.
                'severity_scheme' => $row['severity_scheme'] ?? null,
            ]);
            $record->save();
            $this->evidenceRecordUlids[(string) $row['ulid']] = $record->ulid;
            $created++;

            // v57 — the materials of the situation, with their record and only with it.
            foreach ($row['materials'] ?? [] as $material) {
                $line = new EvidenceRecordMaterial;
                $line->forceFill([
                    'organization_id' => $record->organization_id,
                    'evidence_record_id' => $record->getKey(),
                    'material_key' => $material['material_key'],
                    'label' => $material['label'],
                ])->save();
            }

            if (is_string($row['lesson_ulid'] ?? null)) {
                $this->pendingLessonLinks[(int) $record->getKey()] = ['class_id' => $classId, 'lesson_ulid' => $row['lesson_ulid']];
            }
        }

        return $created;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, int>  $classesByUlid
     * @param  array<string, int>  $enrollmentsByUlid
     * @param  array<string, int>  $periodsByUlid
     * @param  array<string, int>  $domainsByUlid
     * @return array{byUlid: array<string, int>, created: int}
     */
    private function writeInterventions(array $rows, array $classesByUlid, array $enrollmentsByUlid, array $periodsByUlid, array $domainsByUlid): array
    {
        $byUlid = [];
        $created = 0;

        foreach ($rows as $row) {
            if ($row['classification'] === 'new') {
                $classId = $this->resolveId($row['class_ulid'], $classesByUlid);

                if ($classId === null) {
                    continue;
                }

                $intervention = new Intervention;
                $intervention->forceFill([
                    'ulid' => $this->writableUlid($row), 'created_batch_ulid' => $row['created_batch_ulid'] ?? null, 'class_id' => $classId, 'enrollment_id' => $this->resolveRequiredId($row['enrollment_ulid'], $enrollmentsByUlid, 'enrollment'),
                    'academic_period_id' => $this->resolveId($row['academic_period_ulid'], $periodsByUlid),
                    'domain_id' => $this->resolveId($row['domain_ulid'], $domainsByUlid), 'target_type' => $row['target_type'],
                    'intervention_type' => $row['intervention_type'], 'motive_code' => $row['motive_code'], 'motive_label' => $row['motive_label'],
                    'strategy_code' => $row['strategy_code'], 'strategy_label' => $row['strategy_label'], 'objective' => $row['objective'],
                    'domain_relation' => $row['domain_relation'] ?? 'none', 'title' => $row['title'], 'description' => $row['description'],
                    'description_source' => $row['description_source'] ?? 'manual', 'status' => $row['status'],
                    'started_on' => $row['started_on'], 'expected_end_on' => $row['expected_end_on'], 'concluded_on' => $row['concluded_on'],
                    'review_on' => $row['review_on'], 'available_for_reports' => $row['available_for_reports'], 'include_in_report' => ($row['include_in_report'] ?? false) === true,
                    'intervention_type_label' => $row['intervention_type_label'] ?? null, 'purpose' => $row['purpose'] ?? null, 'frequency' => $row['frequency'] ?? null,
                    'tracking_indicator' => $row['tracking_indicator'] ?? null, 'origin' => $row['origin'] ?? null,
                    'support_measure_level' => $row['support_measure_level'], 'support_measure_code' => $row['support_measure_code'],
                    'evaluation_adaptation_code' => $row['evaluation_adaptation_code'], 'legal_mapping_source' => $row['legal_mapping_source'],
                    'legal_framework_code' => $row['legal_framework_code'] ?? null,
                    'curricular_changes' => $row['curricular_changes'] ?? null,
                    'curricular_expectations' => $row['curricular_expectations'] ?? null,
                    'curricular_assessment' => $row['curricular_assessment'] ?? null,
                    'created_by' => $row['created_by'],
                ]);
                $intervention->save();

                $participantIds = array_map(
                    fn (string $ulid): int => (int) $this->resolveRequiredId($ulid, $enrollmentsByUlid, 'participant_enrollment'),
                    $row['participant_enrollment_ulids'],
                );

                if ($participantIds !== []) {
                    $intervention->participants()->attach($participantIds);
                }

                foreach ($row['support_measures'] ?? [] as $measure) {
                    $intervention->supportMeasures()->create([
                        'support_measure_level' => $measure['level'],
                        'support_measure_code' => $measure['code'],
                        'legal_mapping_source' => $measure['legal_mapping_source'] ?? null,
                        'legal_framework_code' => $measure['legal_framework_code'] ?? null,
                    ]);
                }

                $byUlid[$row['ulid']] = $intervention->getKey();
                $created++;
            } elseif (in_array($row['classification'], ['existing', 'conflict'], true) && isset($row['existing_id'])) {
                $byUlid[$row['ulid']] = (int) $row['existing_id'];
            }
        }

        return ['byUlid' => $byUlid, 'created' => $created];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, int>  $interventionsByUlid
     */
    private function writeInterventionReviews(array $rows, array $interventionsByUlid): int
    {
        $created = 0;

        foreach ($rows as $row) {
            if ($row['classification'] !== 'new') {
                continue;
            }

            $interventionId = $this->resolveId($row['intervention_ulid'], $interventionsByUlid);

            if ($interventionId === null) {
                continue;
            }

            $review = new InterventionReview;
            $review->forceFill([
                'ulid' => $this->writableUlid($row), 'intervention_id' => $interventionId, 'reviewed_on' => $row['reviewed_on'],
                'effectiveness' => $row['effectiveness'], 'implementation' => $row['implementation'] ?? null,
                'adequacy' => $row['adequacy'] ?? null, 'decision' => $row['decision'] ?? null,
                'notes' => $row['notes'], 'reviewed_by' => $row['reviewed_by'],
            ]);
            $review->save();
            $created++;
        }

        return $created;
    }

    /**
     * Only ever a `status = finalized` row — a draft is never exported, so
     * never restored (§28 of the import brief). `based_on_report_id` wires
     * up in a second pass, the same self-reference pattern as
     * classifications' `superseded_by_id`.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, int>  $classesByUlid
     * @param  array<string, int>  $enrollmentsByUlid
     * @param  array<string, int>  $periodsByUlid
     * @param  array<string, int>  $interimByUlid
     * @param  array<string, int>  $academicYearsByUlid
     */
    private function writeReports(array $rows, array $classesByUlid, array $enrollmentsByUlid, array $periodsByUlid, array $interimByUlid, array $academicYearsByUlid): int
    {
        $created = 0;
        /** @var array<string, int> $byUlid */
        $byUlid = [];
        /** @var array<string, string> $pendingBasedOn */
        $pendingBasedOn = [];

        foreach ($rows as $row) {
            if ($row['classification'] !== 'new') {
                continue;
            }

            $report = new Report;
            $report->forceFill([
                'ulid' => $this->writableUlid($row), 'type' => $row['type'], 'status' => 'finalized', 'title' => $row['title'], 'tone' => $row['tone'],
                'class_id' => $this->resolveRequiredId($row['class_ulid'], $classesByUlid, 'class'), 'enrollment_id' => $this->resolveRequiredId($row['enrollment_ulid'], $enrollmentsByUlid, 'enrollment'),
                'academic_year_id' => $row['academic_year_id'] ?? $this->resolveId($row['academic_year_ulid'] ?? null, $academicYearsByUlid),
                'academic_period_id' => $this->resolveId($row['academic_period_ulid'], $periodsByUlid),
                'interim_assessment_id' => $this->resolveRequiredId($row['interim_assessment_ulid'], $interimByUlid, 'interim_assessment'),
                'scope_kind' => $row['scope_kind'], 'starts_on' => $row['starts_on'], 'ends_on' => $row['ends_on'],
                'scope_label' => $row['scope_label'], 'document' => $row['document'], 'document_version' => $row['document_version'],
                'document_hash' => $row['document_hash'], 'finalized_at' => $row['finalized_at'] ?? now(),
                'finalized_by' => $row['finalized_by'], 'created_by' => $row['created_by'],
                'template_key' => $row['template_key'], 'template_snapshot' => $row['template_snapshot'],
            ]);
            $report->save();
            $byUlid[$row['ulid']] = $report->getKey();
            $this->reportIds[$row['ulid']] = $report->getKey();
            $created++;

            if ($row['based_on_report_ulid'] !== null) {
                $pendingBasedOn[$row['ulid']] = $row['based_on_report_ulid'];
            }
        }

        foreach ($pendingBasedOn as $ulid => $basedOnUlid) {
            $targetId = $byUlid[$basedOnUlid] ?? null;

            if ($targetId !== null) {
                Report::query()->whereKey($byUlid[$ulid])->update(['based_on_report_id' => $targetId]);
            }
        }

        return $created;
    }
}
