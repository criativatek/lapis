<?php

namespace App\Actions\DataImports;

use App\Actions\DataImports\Concerns\ResolvesWrittenReferences;
use App\Models\DataImport;
use App\Models\DataImportStatus;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Import\Backup\BuildImportPlan;
use App\Support\Assessment\SelfAssessmentReadOnlyException;
use App\Support\Assessment\SelfAssessmentWrites;
use App\Support\Import\Backup\RestoreBlockedException;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Writes a validated backup into the destination organization — the one
 * place in this fatia that performs an insert (§6, §19). Runs the whole
 * write inside DB::transaction(): a failure partway through rolls back
 * everything from this run, never a half-restored class (§19, §64).
 *
 * The plan is rebuilt here, inside the transaction, against the row-locked
 * DataImport and a row-locked Organization — never trusted from an earlier
 * preview render. That is what makes running the same backup twice safe:
 * the second run classifies everything the first run created as `existing`
 * and writes nothing (§11, §44), and it is what closes the race of two
 * confirms of the same import arriving together (§53) — the second one
 * finds `canBeConfirmed() === false` under the same row lock and refuses.
 *
 * Only rows classified `new` by the plan are ever written. `existing`,
 * `conflict`, `invalid` and `unsupported` are all skipped — never merged,
 * never overwritten (§12).
 *
 * Fatia 6.1+ (schema_version 5, docs/backup-schema.md) delegates the
 * pedagogical tiers to three collaborators, run in the same dependency
 * order the plan itself resolves in — structure, then classes/students/
 * enrollments (unchanged from Fatia 6), then assessment data, then
 * pedagogical records. Split for the same reason `BuildImportPlan` is
 * split: one file this size made PHPStan's own memory footprint too large
 * to check reliably.
 */
class ExecuteDataImport
{
    use ResolvesWrittenReferences;

    public function __construct(
        private readonly BuildImportPlan $planner,
        private readonly WriteAssessmentStructure $structureWriter,
        private readonly WriteAssessmentData $dataWriter,
        private readonly WritePedagogicalRecords $recordsWriter,
        private readonly WriteLessons $lessonsWriter,
        private readonly WriteLessonOutcomeRectifications $lessonOutcomeRectificationsWriter,
        private readonly WriteResultsAnalysisNotes $resultsAnalysisNotesWriter,
        private readonly WriteInstrumentStudentComments $instrumentStudentCommentsWriter,
        private readonly WriteLessonReminders $lessonRemindersWriter,
        private readonly WriteClassNotebookEntries $classNotebookEntriesWriter,
        private readonly WriteTimetableActivities $timetableActivitiesWriter,
        private readonly WriteTimetableActivitySessions $timetableActivitySessionsWriter,
        private readonly WriteRecordFollowups $recordFollowupsWriter,
        private readonly AuditLog $audit,
        private readonly CurrentOrganization $currentOrganization,
    ) {}

    public function execute(DataImport $import, User $actor): DataImport
    {
        // A backup restored during a recovery would write self-assessments,
        // templates and answers while the self-assessment is read-only. Refused
        // before anything is read or locked, so nothing about the import —
        // its state, its upload — changes (SelfAssessmentWrites).
        if (SelfAssessmentWrites::readOnly()) {
            throw SelfAssessmentReadOnlyException::restore();
        }

        return DB::transaction(function () use ($import, $actor): DataImport {
            $lockedImport = DataImport::query()->whereKey($import->getKey())->lockForUpdate()->firstOrFail();

            if (! $lockedImport->status->canBeConfirmed()) {
                throw new RuntimeException('Esta importação já não pode ser confirmada.');
            }

            $organization = Organization::query()->whereKey($lockedImport->organization_id)->lockForUpdate()->firstOrFail();
            $canonical = $lockedImport->canonical_snapshot ?? [];
            $plan = $this->planner->build($canonical, $organization, $actor, []);
            $rows = $plan['rows'];

            // O PLANO TRAZ MOTIVOS BLOQUEANTES (números de lição que colidem com
            // aulas do destino): recusa-se ANTES de escrever. Tratar a colisão
            // como `conflict` deixaria a aula (e o sumário, o plano e as faltas)
            // de fora — um restauro parcial. A importação não é marcada como
            // falhada: continua confirmável quando o professor resolver.
            if ($plan['blocking'] !== []) {
                throw new RestoreBlockedException($plan['blocking']);
            }

            $structure = $this->structureWriter->write(
                $rows['academic_years'], $rows['subjects'],
                $rows['academic_periods'], $rows['scales'], $rows['instrument_types'], $rows['domains'],
                $rows['assessment_profiles'], $rows['assessment_profile_versions'],
                $rows['profile_version_domains'], $rows['profile_version_periods'],
                $organization,
            );

            $classModels = $this->writeClasses($rows['classes'], $organization, $actor, $structure['academicYearsByUlid'], $structure['subjectsByUlid'], $structure['profileVersionsByUlid']);
            $studentModels = $this->writeStudents($rows['students'], $organization);
            $enrollmentSummary = $this->writeEnrollments($rows['enrollments'], $classModels, $studentModels);

            $dataResult = $this->dataWriter->write(
                $rows['instruments'], $rows['instrument_groups'], $rows['instrument_items'], $rows['item_domain_allocations'],
                $rows['student_item_scores'], $rows['classifications'], $rows['self_assessment_templates'],
                $rows['self_assessment_questions'], $rows['self_assessments'], $rows['self_assessment_responses'],
                $organization, $classModels['byUlid'], $enrollmentSummary['byUlid'], $structure['periodsByUlid'],
                $structure['domainsByUlid'], $structure['profileVersionsByUlid'], $structure['scalesByRef'],
                $structure['scaleLevelsByRef'], $structure['instrumentTypesByRef'],
            );
            $dataCounts = $dataResult['counts'];

            // Aulas/assiduidade usam o MESMO mapa de inscrições que as
            // pertenças de grupo e a assiduidade precisam de resolver
            // (new ∪ existing) — nunca o `$enrollmentSummary['byUlid']` do
            // writeEnrollments() acima, que só contém as `new` (dívida
            // pré-existente, deliberadamente não alterada para pontuações,
            // intercalares e estratégias). Ver BuildLessonsPlan. Desde a
            // 0.164.0 os registos pedagógicos e o acompanhamento usam-no
            // também: um registo restaurado numa turma que já existe não
            // perde o aluno.
            $enrollmentsForLessons = $enrollmentSummary['byUlid'];

            foreach ($rows['enrollments'] as $enrollmentRow) {
                if ($enrollmentRow['classification'] === 'existing' && isset($enrollmentRow['existing_id'])) {
                    $enrollmentsForLessons[$enrollmentRow['ulid']] = (int) $enrollmentRow['existing_id'];
                }
            }

            $recordCounts = $this->recordsWriter->write(
                $rows['interim_assessments'], $rows['evidence_records'], $rows['interventions'],
                $rows['intervention_reviews'], $rows['reports'], $organization, $classModels['byUlid'],
                $enrollmentSummary['byUlid'], $structure['periodsByUlid'], $structure['domainsByUlid'],
                $structure['scalesByRef'], $structure['scaleLevelsByRef'], $structure['academicYearsByUlid'],
                evidenceEnrollmentsByUlid: $enrollmentsForLessons,
            );

            $lessonCounts = $this->lessonsWriter->write(
                $rows['class_groups'], $rows['class_group_memberships'], $rows['recurring_lesson_slots'],
                $rows['cancelled_lesson_occurrences'], $rows['lessons'], $rows['lesson_summaries'],
                $rows['lesson_plans'], $rows['lesson_attendances'], $organization, $classModels['byUlid'],
                $enrollmentsForLessons,
            );

            // Schema v21 — the history of the corrections of lesson outcomes: only adds
            // history, after the lessons it points at; never touches the lesson.
            $lessonOutcomeRectificationsCreated = $this->lessonOutcomeRectificationsWriter->write(
                $rows['lesson_outcome_rectifications'] ?? [], $this->lessonsWriter->lessonIdsByUlid,
            );

            // Schema v24 — the actor's personal lesson reminders, after the lessons
            // they point at (new ∪ existing). Their owner was fixed in the plan.
            $lessonRemindersCreated = $this->lessonRemindersWriter->write(
                $rows['lesson_reminders'] ?? [], $this->lessonsWriter->lessonIdsByUlid, (int) $organization->getKey(),
            );

            // Schema v13 — depends on the instrument map `writeInstruments()`
            // has just built (new ∪ existing ∪ conflict). A `conflict`
            // instrument is in that map for its other children, but the plan
            // never classifies a note against one as `new` — see
            // BuildResultsAnalysisNotesPlan. Runs after the data writer for
            // exactly that reason.
            $resultsAnalysisNotesCreated = $this->resultsAnalysisNotesWriter->write(
                $rows['results_analysis_notes'], $dataResult['instrumentsByUlid'],
            );

            // Schema v23 — the private comments on a student: AFTER the
            // instruments and the enrolments they point at (new ∪ existing).
            $instrumentStudentCommentsCreated = $this->instrumentStudentCommentsWriter->write(
                $rows['instrument_student_comments'] ?? [], $dataResult['instrumentsByUlid'], $enrollmentsForLessons,
            );

            // Schema v14 — only needs the classes map (new ∪ existing), already
            // complete after writeClasses(). Authorship was proved in the plan,
            // so the count is not part of `records_without_original_author`.
            $classNotebookEntriesCreated = $this->classNotebookEntriesWriter->write(
                $rows['class_notebook_entries'], $classModels['byUlid'],
            );

            // Schema v17 — the exporter's own non-teaching activities. Only
            // needs the classes map; authorship was proved in the plan.
            $timetableActivitiesCreated = $this->timetableActivitiesWriter->write(
                $rows['timetable_activities'] ?? [], $classModels['byUlid'],
            );

            // Schema v19 — the per-session records, AFTER the activities: each
            // points at its activity through the map that writer just built.
            $timetableActivitySessionsCreated = $this->timetableActivitySessionsWriter->write(
                $rows['timetable_activity_occurrences'] ?? [], $classModels['byUlid'],
                $this->timetableActivitiesWriter->idsByUlid,
            );

            // Schema v15 — after the logbook records, whose new ulids the
            // declarations point at. Never runs the alert threshold.
            $followupCounts = $this->recordFollowupsWriter->write(
                $rows['record_followup_cases'] ?? [], $rows['record_followup_confirmations'] ?? [],
                $classModels['byUlid'], $enrollmentsForLessons, $structure['periodsByUlid'],
                $this->recordsWriter->evidenceRecordUlids,
            );

            $summary = [
                'classes' => $this->tally($rows['classes'], $classModels['createdCount']),
                'students' => $this->tally($rows['students'], $studentModels['createdCount']),
                'enrollments' => $this->tally($rows['enrollments'], $enrollmentSummary['createdCount']),
                'classes_needing_reassignment' => $classModels['needingReassignment'],
                'academic_years_created' => $structure['createdCounts']['academic_years'],
                'subjects_created' => $structure['createdCounts']['subjects'],
                'academic_periods_created' => $structure['createdCounts']['academic_periods'],
                'scales_created' => $structure['createdCounts']['scales'],
                'instrument_types_created' => $structure['createdCounts']['instrument_types'],
                'domains_created' => $structure['createdCounts']['domains'],
                'assessment_profiles_created' => $structure['createdCounts']['assessment_profiles'],
                'assessment_profile_versions_created' => $structure['createdCounts']['assessment_profile_versions'],
                'instruments_created' => $dataCounts['instruments'],
                'instrument_items_created' => $dataCounts['instrument_items'],
                'student_item_scores_created' => $dataCounts['student_item_scores'],
                'classifications_created' => $dataCounts['classifications'],
                'self_assessments_created' => $dataCounts['self_assessments'],
                'interim_assessments_created' => $recordCounts['interim_assessments'],
                'evidence_records_created' => $recordCounts['evidence_records'],
                'interventions_created' => $recordCounts['interventions'],
                'reports_created' => $recordCounts['reports'],
                'class_groups_created' => $lessonCounts['class_groups'],
                'class_group_memberships_created' => $lessonCounts['class_group_memberships'],
                'recurring_lesson_slots_created' => $lessonCounts['recurring_lesson_slots'],
                'cancelled_lesson_occurrences_created' => $lessonCounts['cancelled_lesson_occurrences'],
                'lessons_created' => $lessonCounts['lessons'],
                'lesson_summaries_created' => $lessonCounts['lesson_summaries'],
                'lesson_plans_created' => $lessonCounts['lesson_plans'],
                'lesson_attendances_created' => $lessonCounts['lesson_attendances'],
                'lesson_outcome_rectifications_created' => $lessonOutcomeRectificationsCreated,
                'lesson_reminders_created' => $lessonRemindersCreated,
                'results_analysis_notes_created' => $resultsAnalysisNotesCreated,
                'instrument_student_comments_created' => $instrumentStudentCommentsCreated,
                'class_notebook_entries_created' => $classNotebookEntriesCreated,
                'timetable_activities_created' => $timetableActivitiesCreated,
                'timetable_activity_occurrences_created' => $timetableActivitySessionsCreated,
                'record_followup_cases_created' => $followupCounts['cases'],
                'record_followup_confirmations_created' => $followupCounts['confirmations'],
                'record_followup_confirmations_incomplete' => $followupCounts['incomplete'],
                'records_without_original_author' => $this->countUnresolvedAuthors($rows, [
                    'interim_assessments', 'evidence_records', 'interventions', 'intervention_reviews', 'reports',
                    'lessons', 'lesson_plans', 'cancelled_lesson_occurrences', 'results_analysis_notes', 'instrument_student_comments',
                    'record_followup_confirmations',
                ]),
                'classifications_left_unconfirmed' => $this->countUnresolvedAuthors($rows, ['classifications']),
                // Rectifications whose author could not be mapped: restored with
                // an empty author, never in the name of the account that imports.
                'rectifications_without_original_author' => collect($rows['classifications'])
                    ->filter(fn (array $row): bool => $row['classification'] === 'new' && ($row['rectifier_unidentified'] ?? false) === true)
                    ->count(),
            ];

            $lockedImport->forceFill([
                'status' => DataImportStatus::Imported,
                'confirmed_by' => $actor->getKey(),
                'confirmed_at' => now(),
                'summary' => $summary,
            ])->save();

            $this->currentOrganization->runFor($organization, fn () => $this->audit->record(
                'data_import.completed',
                $lockedImport,
                causer: $actor,
                summary: __('Foi importado um backup de dados.'),
                properties: [
                    'fingerprint' => $lockedImport->file_sha256 !== null ? substr($lockedImport->file_sha256, 0, 12) : null,
                    'source_schema_version' => $lockedImport->source_schema_version,
                    'created_count' => $summary['classes']['created'] + $summary['students']['created'] + $summary['enrollments']['created'],
                    'skipped_count' => $summary['classes']['skipped'] + $summary['students']['skipped'] + $summary['enrollments']['skipped'],
                    'conflict_count' => ($plan['counts']['classes']['conflict'] ?? 0) + ($plan['counts']['students']['conflict'] ?? 0) + ($plan['counts']['enrollments']['conflict'] ?? 0),
                    'rectifications_without_original_author' => $summary['rectifications_without_original_author'],
                    'unresolved_author_count' => $summary['records_without_original_author'] + $summary['classifications_left_unconfirmed'] + $summary['rectifications_without_original_author'],
                ],
            ));

            return $lockedImport;
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, int>  $academicYearsByUlid
     * @param  array<string, int>  $subjectsByUlid
     * @param  array<string, int>  $profileVersionsByUlid
     * @return array{byUlid: array<string, int>, createdCount: int, needingReassignment: int}
     */
    private function writeClasses(array $rows, Organization $organization, User $actor, array $academicYearsByUlid, array $subjectsByUlid, array $profileVersionsByUlid): array
    {
        $byUlid = [];
        $created = 0;
        $needingReassignment = 0;

        foreach ($rows as $row) {
            if ($row['classification'] === 'new') {
                $profileVersionId = $row['assessment_profile_version_id'] ?? $this->resolveId($row['assessment_profile_version_ulid'] ?? null, $profileVersionsByUlid);

                $class = new SchoolClass;
                $class->forceFill([
                    'ulid' => $this->writableUlid($row),
                    'academic_year_id' => $row['academic_year_id'] ?? $this->resolveId($row['academic_year_ulid'] ?? null, $academicYearsByUlid),
                    'subject_id' => $row['subject_id'] ?? $this->resolveId($row['subject_ulid'] ?? null, $subjectsByUlid),
                    'label' => $row['label'],
                    'is_support_class' => ($row['is_support_class'] ?? false) === true,
                    'status' => $row['status'],
                    'assessment_profile_version_id' => $profileVersionId,
                ]);
                $class->save();

                if ($organization->isPersonal()) {
                    $class->teachers()->attach($actor, ['role' => 'owner']);
                } else {
                    $needingReassignment++;
                }

                $byUlid[$row['ulid']] = $class->getKey();
                $created++;
            } elseif ($row['classification'] === 'existing' && isset($row['existing_id'])) {
                $byUlid[$row['ulid']] = (int) $row['existing_id'];
            }
        }

        return ['byUlid' => $byUlid, 'createdCount' => $created, 'needingReassignment' => $needingReassignment];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{byUlid: array<string, int>, createdCount: int}
     */
    private function writeStudents(array $rows, Organization $organization): array
    {
        $byUlid = [];
        $created = 0;

        foreach ($rows as $row) {
            if ($row['classification'] === 'new') {
                $student = new Student;
                $student->forceFill(['ulid' => $this->writableUlid($row), 'pseudonym_code' => $row['pseudonym_code']]);
                $student->save();

                if ($row['display_name'] !== null) {
                    $student->identity()->create([
                        'organization_id' => $organization->getKey(),
                        'display_name' => $row['display_name'],
                    ]);
                }

                $byUlid[$row['ulid']] = $student->getKey();
                $created++;
            } elseif ($row['classification'] === 'existing' && isset($row['existing_id'])) {
                $byUlid[$row['ulid']] = (int) $row['existing_id'];
            }
        }

        return ['byUlid' => $byUlid, 'createdCount' => $created];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array{byUlid: array<string, int>, createdCount: int, needingReassignment: int}  $classModels
     * @param  array{byUlid: array<string, int>, createdCount: int}  $studentModels
     * @return array{byUlid: array<string, int>, createdCount: int}
     */
    private function writeEnrollments(array $rows, array $classModels, array $studentModels): array
    {
        $byUlid = [];
        $created = 0;

        foreach ($rows as $row) {
            if ($row['classification'] !== 'new') {
                continue;
            }

            $classId = $classModels['byUlid'][$row['class_ulid']] ?? null;
            $studentId = $studentModels['byUlid'][$row['student_ulid']] ?? null;

            if ($classId === null || $studentId === null) {
                continue;
            }

            $enrollment = new Enrollment;
            $enrollment->forceFill([
                'ulid' => $this->writableUlid($row),
                'class_id' => $classId,
                'student_id' => $studentId,
                'status' => $row['status'],
                'enrolled_on' => $row['enrolled_on'],
                'left_on' => $row['left_on'],
                'class_number' => $row['class_number'],
            ]);
            $enrollment->save();
            $byUlid[$row['ulid']] = $enrollment->getKey();
            $created++;
        }

        return ['byUlid' => $byUlid, 'createdCount' => $created];
    }

    /**
     * How many rows this run wrote WITHOUT attributing authorship to anyone.
     *
     * Reported so the teacher sees it after the fact, not only in the
     * preview they already dismissed: a restore into a new account is
     * exactly the case where several records legitimately arrive with no
     * author, and silence would read as "nothing happened" (§54).
     *
     * @param  array<string, array<int, array<string, mixed>>>  $rows
     * @param  list<string>  $domains
     */
    private function countUnresolvedAuthors(array $rows, array $domains): int
    {
        $count = 0;

        foreach ($domains as $domain) {
            foreach ($rows[$domain] ?? [] as $row) {
                if (($row['classification'] ?? null) === 'new' && ($row['author_unresolved'] ?? false) === true) {
                    $count++;
                }
            }
        }

        return $count;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{created: int, skipped: int}
     */
    private function tally(array $rows, int $created): array
    {
        return ['created' => $created, 'skipped' => count($rows) - $created];
    }
}
