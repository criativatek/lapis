<?php

namespace App\Actions\DataImports;

use App\Actions\DataImports\Concerns\ResolvesWrittenReferences;
use App\Http\Controllers\DataImportController;
use App\Models\AssessmentProfile;
use App\Models\ClassTeachingStartReason;
use App\Models\DataImport;
use App\Models\DataImportStatus;
use App\Models\Enrollment;
use App\Models\EvidenceRecord;
use App\Models\Instrument;
use App\Models\Intervention;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\Assessment\Moments\ConvertLegacyAssessmentRecords;
use App\Services\Audit\AuditLog;
use App\Services\Classes\ClassTeachingHistory;
use App\Services\Import\Backup\BuildImportPlan;
use App\Services\Import\Backup\BuildReplacementPlan;
use App\Services\Import\Backup\RestoreLimits;
use App\Support\Assessment\SelfAssessmentReadOnlyException;
use App\Support\Assessment\SelfAssessmentWrites;
use App\Support\Import\Backup\ImportNoLongerConfirmableException;
use App\Support\Import\Backup\RestoreBlockedException;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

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
 * never overwritten (§12). The ONE exception is the restore with replacement,
 * an express choice confirmed against its own preview: then, and only for the
 * `conflict` rows `BuildReplacementPlan` names (scores, comments on a student,
 * the text of a record), the backup's values are written over the current ones
 * by `ApplyReplacements`, inside this same transaction.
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
        private readonly WriteEvaluationSheetExports $evaluationSheetExportsWriter,
        private readonly WriteAssessmentMoments $assessmentMomentsWriter,
        private readonly WriteLessons $lessonsWriter,
        private readonly WriteLessonOutcomeRectifications $lessonOutcomeRectificationsWriter,
        private readonly WriteResultsAnalysisNotes $resultsAnalysisNotesWriter,
        private readonly WriteInstrumentStudentComments $instrumentStudentCommentsWriter,
        private readonly WriteAdaptationExceptions $adaptationExceptionsWriter,
        private readonly WriteReadingAnchors $readingAnchorsWriter,
        private readonly WriteLessonReminders $lessonRemindersWriter,
        private readonly WriteClassNotebookEntries $classNotebookEntriesWriter,
        private readonly WriteTimetableActivities $timetableActivitiesWriter,
        private readonly WriteTimetableActivitySessions $timetableActivitySessionsWriter,
        private readonly WriteRecordFollowups $recordFollowupsWriter,
        private readonly WriteAccompaniments $accompanimentsWriter,
        private readonly WriteStudentGoals $studentGoalsWriter,
        private readonly WriteDiaryTags $diaryTagsWriter,
        private readonly WriteAccompanimentSyntheses $synthesesWriter,
        private readonly WritePedagogicalProfiles $pedagogicalProfilesWriter,
        private readonly WriteStudentNotebookEntries $studentNotebookWriter,
        private readonly WriteCollaborationRequests $collaborationRequestsWriter,
        private readonly WritePedagogicalResources $resourcesWriter,
        private readonly WriteDescriptors $descriptorsWriter,
        private readonly WriteLearnings $learningsWriter,
        private readonly WriteStudentContext $studentContextWriter,
        private readonly WritePersonalPlanning $personalPlanningWriter,
        private readonly WriteHigherEducation $higherEducationWriter,
        private readonly AssertNoSchoolDataInHigherEducation $schoolDataGuard,
        private readonly AuditLog $audit,
        private readonly CurrentOrganization $currentOrganization,
        private readonly ConvertLegacyAssessmentRecords $legacyConversion,
        private readonly RestoreLimits $restoreLimits,
        private readonly BuildReplacementPlan $replacementPlanner,
        private readonly ApplyReplacements $replacements,
        private readonly WriteBackupImages $imagesWriter,
    ) {}

    /**
     * The domains whose deleted records can be recovered by express choice, and
     * the model each one restores.
     *
     * @var array<string, class-string<Model>>
     */
    private const array RECOVERABLE = [
        'evidence_records' => EvidenceRecord::class,
        'interventions' => Intervention::class,
        'instruments' => Instrument::class,
        'assessment_profiles' => AssessmentProfile::class,
    ];

    /**
     * @param  array<string, list<string>>  $recover  the deleted records to bring back, by domain
     * @param  string|null  $expectedFingerprint  the fingerprint of the preview the teacher confirmed (`BuildImportPlan`); mandatory when $recover is not empty
     * @param  array<string, string>  $replace  the restore WITH REPLACEMENT the teacher chose and confirmed: domain => the fingerprint of that domain in the replacement preview (`BuildReplacementPlan`); empty = insert only, the default
     */
    public function execute(DataImport $import, User $actor, array $recover = [], ?string $expectedFingerprint = null, array $replace = []): DataImport
    {
        // A backup restored during a recovery would write self-assessments,
        // templates and answers while the self-assessment is read-only. Refused
        // before anything is read or locked, so nothing about the import —
        // its state, its upload — changes (SelfAssessmentWrites).
        if (SelfAssessmentWrites::readOnly()) {
            throw SelfAssessmentReadOnlyException::restore();
        }

        $recover = array_filter(array_map(fn (array $ulids): array => array_values(array_unique($ulids)), $recover), fn (array $ulids): bool => $ulids !== []);

        try {
            $finished = $this->transaction($import, $actor, $recover, $expectedFingerprint, $replace);
        } catch (Throwable $exception) {
            // The images are files, outside the transaction that was just rolled back.
            $this->imagesWriter->discardWritten();

            throw $exception;
        }

        $this->integrateLegacyAssessmentRecords($finished);

        return $finished;
    }

    /**
     * @param  array<string, list<string>>  $recover
     * @param  array<string, string>  $replace
     */
    private function transaction(DataImport $import, User $actor, array $recover, ?string $expectedFingerprint, array $replace): DataImport
    {
        return DB::transaction(function () use ($import, $actor, $recover, $expectedFingerprint, $replace): DataImport {
            $lockedImport = DataImport::query()->whereKey($import->getKey())->lockForUpdate()->firstOrFail();

            if (! $lockedImport->status->canBeConfirmed()) {
                throw ImportNoLongerConfirmableException::make();
            }

            $organization = Organization::query()->whereKey($lockedImport->organization_id)->lockForUpdate()->firstOrFail();
            // A validated session always has its snapshot. One that is missing (erased,
            // or unreadable with this installation's key) is refused, never restored as
            // "nothing to write" and recorded as done.
            $canonical = $lockedImport->canonical_snapshot
                ?? throw new RuntimeException('Esta importação já não tem a análise do ficheiro; carregue-o de novo.');
            // The BASE plan (no selection) is what the teacher's preview showed: if the
            // destination changed since — something deleted or edited — the choice they
            // confirmed no longer describes it, and nothing is written.
            $plan = $this->planner->build($canonical, $organization, $actor, []);
            $basePlanRows = $plan['rows'];

            if ($expectedFingerprint !== null && ! hash_equals($plan['fingerprint'], $expectedFingerprint)) {
                throw RestoreBlockedException::staleAnalysis();
            }

            // Com disciplinas homónimas, a correspondência só vale contra a pré-visualização em que foi vista.
            if ($plan['subject_ambiguities'] !== [] && $expectedFingerprint === null) {
                throw RestoreBlockedException::staleAnalysis();
            }

            if ($recover !== []) {
                // A selection only means something against the preview it was made on.
                if ($expectedFingerprint === null) {
                    throw RestoreBlockedException::staleAnalysis();
                }

                $plan = $this->planner->build($canonical, $organization, $actor, [], $recover);
                $this->assertSelectionHonoured($plan['rows'], $recover);
            }

            // The replacement is computed against the plan WITHOUT a recovery selection — the
            // one the replacement preview was computed on — and only for the domains the teacher
            // chose, each against its own fingerprint. The fingerprint carries what each row
            // holds now, so a row edited, deleted or moved since the preview changes it and
            // nothing is written; `ApplyReplacements` re-reads every row under a lock as well.
            $replacementChanges = [];

            if ($replace !== []) {
                $replacement = $this->replacementPlanner->build($canonical, $basePlanRows, $organization, $actor);
                $byDomain = collect($replacement['domains'])->keyBy('domain');

                foreach ($replace as $domain => $fingerprint) {
                    $current = $byDomain->get($domain);

                    if ($current === null || $current['count'] === 0 || ! hash_equals($current['fingerprint'], $fingerprint)) {
                        throw RestoreBlockedException::staleAnalysis();
                    }
                }

                $replacementChanges = array_values(array_filter($replacement['changes'], fn (array $change): bool => array_key_exists($change['domain'], $replace)));
            }

            $rows = $plan['rows'];

            // O PLANO TRAZ MOTIVOS BLOQUEANTES (números de lição que colidem com
            // aulas do destino): recusa-se ANTES de escrever. Tratar a colisão
            // como `conflict` deixaria a aula (e o sumário, o plano e as faltas)
            // de fora — um restauro parcial. A importação não é marcada como
            // falhada: continua confirmável quando o professor resolver.
            if ($plan['blocking'] !== []) {
                throw new RestoreBlockedException($plan['blocking']);
            }

            // Disciplinas homónimas por decidir: nunca se restaura «ao acaso», e nada é gravado.
            if ($plan['subject_pending'] > 0) {
                throw new RestoreBlockedException([(string) __('Há disciplinas com o mesmo nome nesta cópia e não é possível saber, com segurança, a qual pertencem algumas turmas, perfis ou domínios. Indique a correspondência em «Disciplinas com o mesmo nome».')]);
            }

            // The plan's limits, measured for real: the usage before any writer, compared
            // with the usage after the last one (`RestoreLimits`).
            $usageBefore = $this->restoreLimits->usage($organization);

            // After the blocking check, before any writer: the recovered records are back
            // by the time their dependents are written, and every writer sees them as
            // `existing`.
            $recoveredCounts = $this->restoreRecovered($rows, $organization);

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

            // The optional images (photos and logo), read and checked at upload: insert-only, by
            // the rules of the uploads — after the enrolments, whose classes say who may put a
            // student's photo. Their files are discarded if this transaction fails.
            $imageCounts = $this->imagesWriter->write(
                (array) ($canonical[DataImportController::IMAGES_KEY] ?? []), $studentModels['byUlid'], $organization, $actor,
            );

            // O1, à escrita: nenhum dado de modelo escolar cai num ano ou numa unidade do Ensino Superior, lido o
            // nível real do destino — mesmo que um plano o deixasse passar. Antes de qualquer escritor escolar.
            $this->schoolDataGuard->assert($rows, $classModels['byUlid'], $enrollmentSummary['byUlid'], $structure['academicYearsByUlid']);
            $schoolClassesByUlid = $this->schoolDataGuard->schoolClasses($classModels['byUlid']);

            // Schema v33 (E13) — the actor's own accompaniments, after the students
            // they point at (new ∪ existing). A student with no class is created here.
            $accompanimentsCreated = $this->accompanimentsWriter->write(
                $rows['accompaniments'] ?? [], $canonical['accompaniments'] ?? [], $studentModels['byUlid'], $organization, $actor,
            );
            // Schema v35 (E13, incremento F) — the measures anchored on the student, with
            // (and only with) their accompaniments.
            $accompanimentMeasuresCreated = $this->accompanimentsWriter->writeMeasures(
                $rows['accompaniment_measures'] ?? [], $canonical['accompaniments'] ?? [], $structure['subjectsByUlid'], $actor,
            );

            $dataResult = $this->dataWriter->write(
                $rows['instruments'], $rows['instrument_groups'], $rows['instrument_items'], $rows['item_domain_allocations'],
                $rows['student_item_scores'], $rows['classifications'], $rows['self_assessment_templates'],
                $rows['self_assessment_questions'], $rows['self_assessments'], $rows['self_assessment_responses'],
                $organization, $classModels['byUlid'], $enrollmentSummary['byUlid'], $structure['periodsByUlid'],
                $structure['domainsByUlid'], $structure['profileVersionsByUlid'], $structure['scalesByRef'],
                $structure['scaleLevelsByRef'], $structure['instrumentTypesByRef'],
            );
            $dataCounts = $dataResult['counts'];

            // Todos os escritores recebem o MESMO mapa de inscrições
            // (new ∪ existing, ver writeEnrollments()): um restauro para uma
            // turma que já existe não perde o aluno de nada.
            $recordCounts = $this->recordsWriter->write(
                $rows['interim_assessments'], $rows['evidence_records'], $rows['interventions'],
                $rows['intervention_reviews'], $rows['reports'], $organization, $classModels['byUlid'],
                $enrollmentSummary['byUlid'], $structure['periodsByUlid'], $structure['domainsByUlid'],
                $structure['scalesByRef'], $structure['scaleLevelsByRef'], $structure['academicYearsByUlid'],
            );

            // Schema v57 — «Advertência (G2) associada aos factos»: only between two records this
            // restore just wrote as new and valid; any other link is dropped and counted.
            $consequenceCounts = $this->recordsWriter->writeConsequences($canonical['evidence_record_consequences'] ?? [], $actor);

            // Schema v25 (E08) — the saved Pautas, then the moments that group them: AFTER the
            // interim assessments they may point at, root first within each chain. Insert-only: a
            // restore never consolidates, rectifies or recalculates, and writes no event per moment.
            $evaluationSheetExportsCreated = $this->evaluationSheetExportsWriter->write(
                $rows['evaluation_sheet_exports'] ?? [], $classModels['byUlid'], $structure['periodsByUlid'],
                $this->recordsWriter->interimIds, (int) $organization->getKey(),
            );
            $assessmentMomentsCreated = $this->assessmentMomentsWriter->write(
                $rows['assessment_moments'] ?? [], $classModels['byUlid'], $structure['periodsByUlid'],
                $this->evaluationSheetExportsWriter->idsByUlid, $this->recordsWriter->interimIds,
                $structure['profileVersionsByUlid'], (int) $organization->getKey(),
            );
            // Schema v52 (M5): os relatórios históricos voltam ligados ao mesmo momento.
            $this->assessmentMomentsWriter->anchorReports(
                $rows['reports'] ?? [], $this->recordsWriter->reportIds, (int) $organization->getKey(),
            );

            $lessonCounts = $this->lessonsWriter->write(
                $rows['class_groups'], $rows['class_group_memberships'], $rows['recurring_lesson_slots'],
                $rows['cancelled_lesson_occurrences'], $rows['lessons'], $rows['lesson_summaries'],
                $rows['lesson_plans'], $rows['lesson_attendances'], $organization, $classModels['byUlid'],
                $enrollmentSummary['byUlid'],
            );

            // Schema v57 — the restored records written from a lesson point at it again, now that
            // the lessons exist. A lesson that did not travel leaves the record without one.
            $this->recordsWriter->anchorLessons($this->lessonsWriter->lessonIdsByUlid);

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
                $rows['instrument_student_comments'] ?? [], $dataResult['instrumentsByUlid'], $enrollmentSummary['byUlid'],
            );

            // Schema v14 — only needs the classes map (new ∪ existing), already
            // complete after writeClasses(). Authorship was proved in the plan,
            // so the count is not part of `records_without_original_author`.
            $classNotebookEntriesCreated = $this->classNotebookEntriesWriter->write(
                $rows['class_notebook_entries'], $classModels['byUlid'],
            );

            // Schema v17 — the exporter's own non-teaching activities. Only
            // needs the classes map; authorship was proved in the plan.
            // Schema v34 — the SAME resolver for activities and sessions: a student that
            // several supports share is created once, with no class.
            $supportStudents = app(SupportStudentResolver::class);
            $timetableActivitiesCreated = $this->timetableActivitiesWriter->write(
                $rows['timetable_activities'] ?? [], $schoolClassesByUlid,
                $canonical['timetable_activities'] ?? [], $studentModels['byUlid'], $organization, $supportStudents,
            );

            // Schema v37 (E13, contributo 1, decisão 4) — the actor's own diary tags, BEFORE the
            // sessions that use them (personal organization only; the plan proved it).
            $diaryTagsCreated = $this->diaryTagsWriter->write(
                $rows['diary_tags'] ?? [], $canonical['diary_tags'] ?? [], $canonical['diary_tag_preferences'] ?? [], $organization, $actor,
            );
            $this->timetableActivitySessionsWriter->diaryTagsByUlid = $this->diaryTagsWriter->idsByUlid;

            // Schema v57 (Fase 1 dos registos) — the materials catalogue as the exporter arranged
            // it, for the account that confirms. Only adds: a choice already made here stays.
            app(WriteRecordMaterialPreferences::class)->write(
                $canonical['record_material_preferences'] ?? [], $organization, $actor,
            );

            // Schema v19 — the per-session records, AFTER the activities: each
            // points at its activity through the map that writer just built.
            $timetableActivitySessionsCreated = $this->timetableActivitySessionsWriter->write(
                $rows['timetable_activity_occurrences'] ?? [], $schoolClassesByUlid,
                $this->timetableActivitiesWriter->idsByUlid,
                $canonical['timetable_activity_occurrences'] ?? [], $studentModels['byUlid'], $organization, $supportStudents,
            );

            // Schema v36 (E13, EE10) — the actor's own individual goals, AFTER the
            // accompaniments they anchor on and the sessions their observations may point at.
            $studentGoalsCreated = $this->studentGoalsWriter->write(
                $rows['student_goals'] ?? [], $canonical['student_goals'] ?? [], $this->accompanimentsWriter->idsByUlid,
                $this->timetableActivitySessionsWriter->writtenByUlid, $organization, $actor,
                // Schema v50 (EE06) — the measures that serve a goal, of the class and of the accompaniment.
                [...$this->recordsWriter->interventionIds, ...$this->accompanimentsWriter->measureIdsByUlid],
            );

            // Schema v51 (EE06) — the exceptions to an adaptation: after both kinds of measure.
            $adaptationExceptionsCreated = $this->adaptationExceptionsWriter->write(
                $rows['assessment_adaptation_exceptions'] ?? [], $dataResult['instrumentsByUlid'], $enrollmentSummary['byUlid'],
                [...$this->recordsWriter->interventionIds, ...$this->accompanimentsWriter->measureIdsByUlid],
            );

            // Schema v55 (ensino superior, experimental) — regimes, components, scores, improvements and
            // exam attempts, AFTER the classes and the enrolments they point at. Insert-only; the
            // capability is never asked for (it closes the area, not the data).
            $higherEducationCounts = $this->higherEducationWriter->write(
                $rows, $canonical, $classModels['byUlid'], $enrollmentSummary['byUlid'], $organization, $actor,
            );

            // Schema v53 (E17, P2) — the reading anchors of the class measures, AFTER the measures and
            // the moments they point at. Insert-only: an anchor never changes once it exists.
            $readingAnchorsCreated = $this->readingAnchorsWriter->write(
                $rows['intervention_reading_anchors'] ?? [], (int) $organization->getKey(), $this->recordsWriter->interventionIds,
                $this->assessmentMomentsWriter->idsByUlid, $structure['domainsByUlid'], $enrollmentSummary['byUlid'],
            );

            // Schema v38 (E13, contributo 1, decisão 1) — the actor's own finalized evaluation
            // syntheses, AFTER the accompaniments they anchor on. Copied as frozen, never recomposed.
            $synthesesCreated = $this->synthesesWriter->write(
                $rows['accompaniment_syntheses'] ?? [], $canonical['accompaniment_syntheses'] ?? [], $this->accompanimentsWriter->idsByUlid, $actor,
            );

            // Schema v39 (E13, contributo 1, decisão 5) — the students' pedagogical profiles,
            // AFTER the students and the accompaniments that bring them. Never over an existing one.
            $pedagogicalProfilesCreated = $this->pedagogicalProfilesWriter->write(
                $rows['student_pedagogical_profiles'] ?? [], $canonical['student_pedagogical_profiles'] ?? [],
                $studentModels['byUlid'], $this->accompanimentsWriter->idsByUlid, $actor,
            );

            // Schema v41 (§10.22) — the actor's own pedagogical notebook entries, AFTER the
            // students, the classes and the accompaniments their student and context point at.
            $studentNotebookEntriesCreated = $this->studentNotebookWriter->write(
                $rows['student_notebook_entries'] ?? [], $canonical['student_notebook_entries'] ?? [],
                $studentModels['byUlid'], $schoolClassesByUlid, $this->accompanimentsWriter->idsByUlid, $actor,
            );

            // Schema v42 (E14) — the actor's own external collaboration requests, AFTER the
            // accompaniments, classes and students their context points at.
            $collaborationRequestsCreated = $this->collaborationRequestsWriter->write(
                $rows['collaboration_requests'] ?? [], $canonical['collaboration_requests'] ?? [], $this->accompanimentsWriter->idsByUlid,
                $classModels['byUlid'], $studentModels['byUlid'], $organization, $actor,
            );

            // Schema v43 (E13, EE17) — the actor's own resources and strategies, then their references
            // in the goals and sessions written or found above (only where both ends exist here).
            $resourcesCreated = $this->resourcesWriter->write(
                $rows['pedagogical_resources'] ?? [], $canonical['pedagogical_resources'] ?? [], $organization, $actor,
            );
            $resourceLinksCreated = $this->resourcesWriter->writeLinks(
                $canonical['pedagogical_resource_links'] ?? [], $this->studentGoalsWriter->writtenByUlid,
                $this->timetableActivitySessionsWriter->writtenByUlid, $actor,
            );

            // Schema v61 (P8.2) — the actor's own descriptors, private; nothing depends on them.
            $descriptorsCreated = $this->descriptorsWriter->write(
                $rows['descriptors'] ?? [], $canonical['descriptors'] ?? [], $organization, $actor,
            );

            // Schema v63 — the actor's own learnings (private) and the associations of the questions, after
            // the elements, groups and questions they point at (new ∪ existing).
            $learningsCreated = $this->learningsWriter->write(
                $rows, $canonical, $organization, $actor,
                $dataResult['instrumentsByUlid'], $dataResult['groupsByUlid'], $dataResult['itemsByUlid'],
                $structure['subjectsByUlid'], $structure['domainsByUlid'],
            );

            // Schema v62 — characterisations, decisions per domain, windows of non-attendance, external results
            // and «different students» marks (after the enrolments, the structure and the scales); then the
            // actor's calendar events and lesson sequences and the exceptions to the school calendar.
            $studentContextCreated = $this->studentContextWriter->write(
                $rows, $canonical, $organization, $classModels['byUlid'], $enrollmentSummary['byUlid'], $studentModels['byUlid'],
                $structure['periodsByUlid'], $structure['domainsByUlid'], $structure['profileVersionsByUlid'],
                $structure['scalesByRef'], $structure['scaleLevelsByRef'],
            );
            $personalPlanningCreated = $this->personalPlanningWriter->write(
                $rows, $canonical, $organization, $actor, $classModels['byUlid'], $structure['academicYearsByUlid'], $structure['subjectsByUlid'],
            );

            // Schema v15 — after the logbook records, whose new ulids the
            // declarations point at. Never runs the alert threshold.
            $followupCounts = $this->recordFollowupsWriter->write(
                $rows['record_followup_cases'] ?? [], $rows['record_followup_confirmations'] ?? [],
                $classModels['byUlid'], $enrollmentSummary['byUlid'], $structure['periodsByUlid'],
                $this->recordsWriter->evidenceRecordUlids,
            );

            // After the last writer, inside the transaction: if this restore made the active
            // classes or students grow past the plan's limit, nothing of it stays. Like the
            // lesson numbers, a refusal and not a failure — the import stays confirmable.
            // The replacement, last and in the same transaction: a failure in it — or anywhere
            // before — rolls back everything this confirmation wrote, inserts included.
            $replacedCounts = $replacementChanges === [] ? [] : $this->replacements->apply($replacementChanges, $lockedImport, $actor);

            $overLimit = $this->restoreLimits->exceededAfter($organization, $usageBefore);

            if ($overLimit !== []) {
                throw new RestoreBlockedException($overLimit);
            }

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
                // «Sem bónus atribuído» incoerente com a célula: restaurada sem a marca (conclusão assistida).
                'bonus_markers_not_restored' => collect($rows['student_item_scores'])
                    ->filter(fn (array $row): bool => $row['classification'] === 'new' && ($row['bonus_marker_dropped'] ?? false) === true)
                    ->count(),
                'classifications_created' => $dataCounts['classifications'],
                'self_assessments_created' => $dataCounts['self_assessments'],
                'interim_assessments_created' => $recordCounts['interim_assessments'],
                'evaluation_sheet_exports_created' => $evaluationSheetExportsCreated,
                'assessment_moments_created' => $assessmentMomentsCreated,
                'evidence_records_created' => $recordCounts['evidence_records'],
                'evidence_records_recovered' => $recoveredCounts['evidence_records'],
                'evidence_record_consequences_created' => $consequenceCounts['created'],
                'evidence_record_consequences_dropped' => $consequenceCounts['dropped'],
                'interventions_recovered' => $recoveredCounts['interventions'],
                'instruments_recovered' => $recoveredCounts['instruments'],
                'assessment_profiles_recovered' => $recoveredCounts['assessment_profiles'],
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
                'assessment_adaptation_exceptions_created' => $adaptationExceptionsCreated,
                'higher_education_regimes_created' => $higherEducationCounts['higher_education_regimes_created'],
                'higher_education_components_created' => $higherEducationCounts['higher_education_components_created'],
                'higher_education_component_scores_created' => $higherEducationCounts['higher_education_component_scores_created'],
                'higher_education_improvements_created' => $higherEducationCounts['higher_education_improvements_created'],
                'higher_education_exam_attempts_created' => $higherEducationCounts['higher_education_exam_attempts_created'],
                'higher_education_score_events_created' => $higherEducationCounts['higher_education_score_events_created'],
                'higher_education_corrections_created' => $higherEducationCounts['higher_education_corrections_created'],
                'higher_education_grids_created' => $higherEducationCounts['higher_education_grids_created'],
                'intervention_reading_anchors_created' => $readingAnchorsCreated,
                'class_notebook_entries_created' => $classNotebookEntriesCreated,
                'accompaniments_created' => $accompanimentsCreated,
                'accompaniment_measures_created' => $accompanimentMeasuresCreated,
                'student_goals_created' => $studentGoalsCreated,
                'diary_tags_created' => $diaryTagsCreated,
                'accompaniment_syntheses_created' => $synthesesCreated,
                'student_pedagogical_profiles_created' => $pedagogicalProfilesCreated,
                'student_notebook_entries_created' => $studentNotebookEntriesCreated,
                'collaboration_requests_created' => $collaborationRequestsCreated,
                'pedagogical_resources_created' => $resourcesCreated,
                'pedagogical_resource_links_created' => $resourceLinksCreated,
                'descriptors_created' => $descriptorsCreated,
                'descriptors_not_restored' => count($this->descriptorsWriter->skipped),
                'learning_entries_created' => $learningsCreated['entries'],
                'learning_links_created' => $learningsCreated['links'],
                'learnings_not_restored' => count($this->learningsWriter->skipped),
                'enrollment_characterisations_created' => $studentContextCreated['enrollment_characterisations'],
                'class_characterisations_created' => $studentContextCreated['class_characterisations'],
                'domain_appreciation_decisions_created' => $studentContextCreated['domain_appreciation_decisions'],
                'subject_participations_created' => $studentContextCreated['subject_participations'],
                'external_subject_results_created' => $studentContextCreated['external_subject_results'],
                'student_distinctions_created' => $studentContextCreated['student_distinctions'],
                'student_context_not_restored' => array_sum($this->studentContextWriter->skipped),
                'calendar_events_created' => $personalPlanningCreated['calendar_events'],
                'academic_calendar_exceptions_created' => $personalPlanningCreated['academic_calendar_exceptions'],
                'lesson_sequences_created' => $personalPlanningCreated['lesson_sequences'],
                'personal_planning_not_restored' => $this->personalPlanningWriter->skipped,
                'timetable_activities_created' => $timetableActivitiesCreated,
                'timetable_activity_occurrences_created' => $timetableActivitySessionsCreated,
                'record_followup_cases_created' => $followupCounts['cases'],
                'record_followup_confirmations_created' => $followupCounts['confirmations'],
                'record_followup_confirmations_incomplete' => $followupCounts['incomplete'],
                'records_without_original_author' => $this->countUnresolvedAuthors($rows, [
                    'interim_assessments', 'evidence_records', 'interventions', 'intervention_reviews', 'reports',
                    'lessons', 'lesson_plans', 'cancelled_lesson_occurrences', 'results_analysis_notes', 'instrument_student_comments', 'assessment_adaptation_exceptions', 'intervention_reading_anchors',
                    'record_followup_confirmations', 'evaluation_sheet_exports', 'assessment_moments',
                    'enrollment_characterisations', 'class_characterisations',
                ]),
                'classifications_left_unconfirmed' => $this->countUnresolvedAuthors($rows, ['classifications']),
                'quick_ratings_not_restored' => collect($rows['evidence_records'])
                    ->filter(fn (array $row): bool => $row['classification'] === 'new' && ($row['quick_rating_dropped'] ?? false) === true)->count(),
                // Issue #189: what came back through an enrolment whose state changed since
                // the export, and how many such enrolments there were. Their state is untouched.
                'history_reference_enrollments' => collect($rows['enrollments'])
                    ->filter(fn (array $row): bool => ($row['history_anchor'] ?? false) === true)->count(),
                // Issue #214: classes and students whose data changed since the export. Their
                // current data is untouched; they served as the reference for what was missing.
                'history_reference_classes' => collect($rows['classes'])
                    ->filter(fn (array $row): bool => ($row['history_anchor'] ?? false) === true)->count(),
                'history_reference_students' => collect($rows['students'])
                    ->filter(fn (array $row): bool => ($row['history_anchor'] ?? false) === true)->count(),
                'history_records_recovered' => collect($rows)->flatten(1)
                    ->filter(fn (mixed $row): bool => is_array($row) && ($row['classification'] ?? null) === 'new' && ($row['history_recovery'] ?? false) === true)
                    ->count(),
                // Rectifications whose author could not be mapped: restored with
                // an empty author, never in the name of the account that imports.
                'rectifications_without_original_author' => collect($rows['classifications'])
                    ->filter(fn (array $row): bool => $row['classification'] === 'new' && ($row['rectifier_unidentified'] ?? false) === true)
                    ->count(),
                // The restore with replacement: how many rows took the backup's values, by domain.
                'replaced' => $replacedCounts,
                'student_photos_restored' => $imageCounts['photos_restored'],
                'student_photos_kept' => $imageCounts['photos_kept'],
                'school_logo_restored' => $imageCounts['logo_restored'] ? 1 : 0,
            ];

            // The snapshot goes in the same write that makes the session final: once
            // the records live where they belong, a second copy of the backup — names,
            // numbers, observations — has no reason to stay (ProtectedImportSnapshot).
            // The one thing the done page still reads from it is kept in the summary.
            $lockedImport->forceFill([
                'status' => DataImportStatus::Imported,
                'confirmed_by' => $actor->getKey(),
                'confirmed_at' => now(),
                'summary' => $summary + ['evaluation_sheets_omitted' => ($canonical['evaluation_sheets_omitted'] ?? false) === true],
                'canonical_snapshot' => null,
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
                    'recovered_count' => array_sum($recoveredCounts),
                    // E08: quantos momentos o restauro criou — só a contagem, nunca um evento por
                    // momento, nem títulos nem motivos.
                    'assessment_moments_created' => $summary['assessment_moments_created'],
                    // E06: a recuperação seletiva num só evento agregado — quantos
                    // por domínio, nunca quais nem o seu conteúdo.
                    'recovered_by_domain' => array_filter($recoveredCounts),
                    // Restauro com substituição: só as contagens por domínio.
                    'replaced_by_domain' => array_filter($replacedCounts),
                    'skipped_count' => $summary['classes']['skipped'] + $summary['students']['skipped'] + $summary['enrollments']['skipped'],
                    'conflict_count' => ($plan['counts']['classes']['conflict'] ?? 0) + ($plan['counts']['students']['conflict'] ?? 0) + ($plan['counts']['enrollments']['conflict'] ?? 0),
                    'rectifications_without_original_author' => $summary['rectifications_without_original_author'],
                    // E09: só contagens — nunca que alunos nem que registos.
                    'history_reference_enrollments' => $summary['history_reference_enrollments'],
                    'history_reference_classes' => $summary['history_reference_classes'],
                    'history_reference_students' => $summary['history_reference_students'],
                    'history_records_recovered' => $summary['history_records_recovered'],
                    'unresolved_author_count' => $summary['records_without_original_author'] + $summary['classifications_left_unconfirmed'] + $summary['rectifications_without_original_author'],
                ],
            ));

            return $lockedImport;
        });
    }

    /**
     * Um backup antigo (≤ v28) traz Pautas e avaliações intercalares sem momento: depois de um
     * restauro bem-sucedido ficam integradas no histórico como as da própria instalação
     * (ConvertLegacyAssessmentRecords), sem atribuir autoria a quem importa — cada cabeçalho
     * leva a autoria e o instante originais do registo, ou nenhuma.
     *
     * NUNCA FALHA O RESTAURO: já está confirmado e escrito; a conversão é idempotente e pode
     * correr-se depois com o comando próprio. Uma falha fica só no registo técnico.
     */
    private function integrateLegacyAssessmentRecords(DataImport $import): void
    {
        try {
            $organization = Organization::query()->find($import->organization_id);

            if ($organization !== null) {
                $this->legacyConversion->convertOrganization($organization);
            }
        } catch (Throwable $exception) {
            Log::warning('Os registos anteriores à consolidação não foram integrados após o restauro.', [
                'organization_id' => (int) $import->organization_id,
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Every ulid the teacher selected has to come out of the plan as `recover`: a
     * selection that is no longer valid (the record came back, was blocked, or
     * never was one of the deleted) is refused, never silently dropped.
     *
     * @param  array<string, array<int, array<string, mixed>>>  $rows
     * @param  array<string, list<string>>  $recover
     */
    private function assertSelectionHonoured(array $rows, array $recover): void
    {
        foreach ($recover as $domain => $ulids) {
            $recovering = collect($rows[$domain] ?? [])->where('classification', 'recover')->pluck('ulid')->all();

            if (! array_key_exists($domain, self::RECOVERABLE) || array_diff($ulids, $recovering) !== []) {
                throw RestoreBlockedException::staleAnalysis();
            }
        }
    }

    /**
     * Puts each `recover` row's record back AS IT WAS when it was deleted (a plain
     * `restore()`, nothing from the file overwrites it, the ulid and the author are
     * kept) and turns the row into `existing`, so every writer treats it like a
     * record that was always there. Reads the record inside the destination
     * organization only.
     *
     * @param  array<string, array<int, array<string, mixed>>>  $rows
     * @return array<string, int>
     */
    private function restoreRecovered(array &$rows, Organization $organization): array
    {
        $counts = array_map(fn (string $modelClass): int => 0, self::RECOVERABLE);

        foreach (self::RECOVERABLE as $domain => $modelClass) {
            foreach ($rows[$domain] ?? [] as $index => $row) {
                if (($row['classification'] ?? null) !== 'recover') {
                    continue;
                }

                $record = $modelClass::withTrashed()
                    ->where('organization_id', $organization->getKey())
                    ->whereKey($row['existing_id'])
                    ->first();

                if ($record === null || ! $record->trashed()) {
                    throw RestoreBlockedException::staleAnalysis();
                }

                $record->restore();
                $rows[$domain][$index]['classification'] = 'existing';
                $counts[$domain]++;
            }
        }

        return $counts;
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
                    // Schema v62 — ausente num ficheiro anterior ⇒ sem ano de escolaridade, como antes.
                    'grade_level' => $row['grade_level'] ?? null,
                    'status' => $row['status'],
                    'archived_at' => isset($row['archived_at']) ? Carbon::parse((string) $row['archived_at'])->setTimezone((string) config('app.timezone')) : null,
                    'assessment_profile_version_id' => $profileVersionId,
                ]);
                $class->save();

                if ($organization->isPersonal()) {
                    // O histórico da responsabilidade não viaja na cópia: o restauro abre um
                    // período novo, a contar de agora, com a razão «restaurada».
                    app(ClassTeachingHistory::class)->starting(
                        ClassTeachingStartReason::Restored,
                        $actor,
                        // A cor que a professora lhe tinha dado (v62); sem ela, escolhe-se uma, como antes.
                        fn () => $class->teachers()->attach($actor, ['role' => 'owner'] + (isset($row['identity_tone']) ? ['identity_tone' => $row['identity_tone']] : [])),
                    );
                } else {
                    $needingReassignment++;
                }

                $byUlid[$row['ulid']] = $class->getKey();
                $created++;
            } elseif (($row['classification'] === 'existing' || ($row['history_anchor'] ?? false) === true) && isset($row['existing_id'])) {
                // `history_anchor` (issue #214): the same class or student, changed since the
                // export. In the map so what is missing can come back; never written.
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
                        // Schema v56: só os estudantes do superior trazem o número de processo.
                        'school_number' => $row['school_number'] ?? null,
                        // Schema v62: a data de nascimento (ausente num ficheiro ≤61).
                        'birth_date' => $row['birth_date'] ?? null,
                    ]);
                }

                $byUlid[$row['ulid']] = $student->getKey();
                $created++;
            } elseif (($row['classification'] === 'existing' || ($row['history_anchor'] ?? false) === true) && isset($row['existing_id'])) {
                // `history_anchor` (issue #214): the same class or student, changed since the
                // export. In the map so what is missing can come back; never written.
                $byUlid[$row['ulid']] = (int) $row['existing_id'];
            }
        }

        return ['byUlid' => $byUlid, 'createdCount' => $created];
    }

    /**
     * The map of enrollments every writer resolves against: `new` ∪ `existing`
     * (the same shape as `writeClasses()`/`writeStudents()`). A restore into a
     * class that already exists must find the existing enrollments too, or
     * whatever hangs from them (strategies, reports, scores, classifications,
     * self-assessments, lessons) would lose its student. `createdCount` counts
     * only the ones this run created.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array{byUlid: array<string, int>, createdCount: int, needingReassignment: int}  $classModels
     * @param  array{byUlid: array<string, int>, createdCount: int}  $studentModels
     * @return array{byUlid: array<string, int>, createdCount: int}
     */
    private function writeEnrollments(array $rows, array $classModels, array $studentModels): array
    {
        $byUlid = [];
        $created = 0;
        /** @var array<int, CarbonInterface|null> $yearStarts */
        $yearStarts = [];

        foreach ($rows as $row) {
            // `history_anchor` (issue #189): an enrolment whose state changed since the
            // export. It is in the map so its history can come back; it is never written.
            if (($row['classification'] === 'existing' || ($row['history_anchor'] ?? false) === true) && isset($row['existing_id'])) {
                $byUlid[$row['ulid']] = (int) $row['existing_id'];

                continue;
            }

            if ($row['classification'] !== 'new') {
                continue;
            }

            $classId = $classModels['byUlid'][$row['class_ulid']] ?? null;
            $studentId = $studentModels['byUlid'][$row['student_ulid']] ?? null;

            if ($classId === null || $studentId === null) {
                continue;
            }

            // A marca de entrada tardia não viaja: deriva-se da data, pela regra da aplicação
            // (`StudentEnrollmentService`: inscrição posterior ao início do ano da turma).
            $yearStarts[$classId] ??= SchoolClass::query()->with('academicYear')->find($classId)?->academicYear?->starts_on;

            $enrollment = new Enrollment;
            $enrollment->forceFill([
                'ulid' => $this->writableUlid($row),
                'class_id' => $classId,
                'student_id' => $studentId,
                'status' => $row['status'],
                'status_reason' => $row['status_reason'] ?? null,
                'enrolled_on' => $row['enrolled_on'],
                'left_on' => $row['left_on'],
                'class_number' => $row['class_number'],
                'is_late_entry' => $yearStarts[$classId] !== null && Carbon::parse((string) $row['enrolled_on'])->greaterThan($yearStarts[$classId]),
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
