<?php

namespace App\Services\Import\Backup;

use App\Models\AcademicYear;
use App\Models\EducationLevel;
use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentNotebookContext;
use App\Models\Subject;
use App\Models\User;
use App\Services\Import\Backup\Concerns\ResolvesBackupReferences;
use App\Support\HigherEducation\InstitutionKey;
use App\Support\Retention\AcademicYearRetentionClassifier;
use App\Support\Retention\RetentionByRegime;
use App\Support\Students\AbsorbedStudents;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The import plan (§14 of the import brief): classifies every row a backup
 * would touch — new / existing / conflict / invalid / unsupported — without
 * writing anything. `ExecuteDataImport` consumes exactly this same plan and
 * only ever acts on rows classified `new`, so preview and execution can
 * never disagree about what would happen.
 *
 * Academic years and subjects are first-class restorable rows since schema
 * version 5. Their label/name strings remain the join keys used by older
 * domain rows, while their ULIDs are carried forward for deferred writes.
 *
 * Fatia 6.1 (schema_version 4, docs/backup-schema.md) completes the
 * pedagogical restore that used to stop at classes/students/enrollments,
 * with instruments and classifications always `unsupported`. They are not
 * anymore. The classification logic for the new domains lives in three
 * collaborators, each covering one tier and run in dependency order —
 * split into separate classes purely because a single file this size made
 * PHPStan's own memory footprint too large to check reliably, not for any
 * architectural reason:
 *
 *   - `BuildAssessmentStructurePlan` — academic periods, scales, instrument
 *     types, domains, assessment profiles/versions and their weights. Runs
 *     BEFORE classes, since a class can reference a profile version.
 *   - `BuildAssessmentDataPlan` — elements/items/scores, the full
 *     classification record, self-assessments. Runs after classes/
 *     students/enrollments, which it references.
 *   - `BuildPedagogicalRecordsPlan` — interim assessments, pedagogical
 *     records (Registos), interventions (Estratégias e Medidas) and their
 *     reviews, finalized reports. Independent of the calculation engine;
 *     runs last.
 *
 * Three shapes of "restorable" recur throughout all three collaborators:
 *   - ulid-identified rows (a class, a scale, an instrument, a report, …):
 *     match by ulid in the destination, else check it belongs to another
 *     organization first (global ulid uniqueness, §10 of the Fatia 6.1
 *     brief — never a raw SQL error), else classify new/conflict by a
 *     business key.
 *   - flat child rows with no ulid of their own (profile_version_domains,
 *     item_domain_allocations, self_assessment_questions, …): always
 *     `new` once their parent(s) resolve, matched for idempotency by
 *     whatever natural key the database itself enforces.
 *   - system/reference rows (a system scale, a system instrument type):
 *     match-only by name/code, NEVER created — every database seeds its
 *     own copy of these with its own ulid, so ulid matching would never
 *     work across databases even for the exact same conceptual row (§12).
 *
 * Authorship (§30-31, `ResolvesBackupReferences::resolveAuthor()`): every
 * author-shaped field the backup carries is an email. The only safe,
 * non-inventive resolution is "this row's author is literally the person
 * confirming THIS import" — their own email, compared case-insensitively.
 *
 * AUTHORSHIP IS METADATA, NOT A PRECONDITION (0.101.4). An email that
 * resolves to nobody leaves the author field empty and the row is
 * imported anyway, carrying a `notice` the preview shows as information
 * rather than as a block. It used to make the row `invalid`, which meant
 * a teacher who changed email, a class that changed teacher, a school
 * transferring responsibility and a restore into a second authorised
 * account all lost their pedagogical records at the door. Nothing is
 * attributed to the importer that they did not write, no account is
 * invented or created, and no email is matched against anyone else's
 * account.
 *
 * A row therefore carries two independent signals: `reason` (why this
 * row will NOT be written) and `notice` (what will be written, with
 * something the teacher should know). Only `reason` ever accompanies a
 * non-`new` classification.
 */
class BuildImportPlan
{
    use ResolvesBackupReferences;

    public function __construct(
        private readonly AcademicYearRetentionClassifier $retentionClassifier,
        private readonly BuildAssessmentStructurePlan $structurePlan,
        private readonly BuildAssessmentDataPlan $dataPlan,
        private readonly BuildPedagogicalRecordsPlan $recordsPlan,
        private readonly BuildAssessmentMomentsPlan $assessmentMomentsPlan,
        private readonly BuildLessonsPlan $lessonsPlan,
        private readonly BuildLessonOutcomeRectificationsPlan $lessonOutcomeRectificationsPlan,
        private readonly BuildLessonRemindersPlan $lessonRemindersPlan,
        private readonly BuildResultsAnalysisNotesPlan $resultsAnalysisNotesPlan,
        private readonly BuildInstrumentStudentCommentsPlan $instrumentStudentCommentsPlan,
        private readonly BuildAdaptationExceptionsPlan $adaptationExceptionsPlan,
        private readonly BuildReadingAnchorsPlan $readingAnchorsPlan,
        private readonly BuildClassNotebookEntriesPlan $classNotebookEntriesPlan,
        private readonly BuildTimetableActivitiesPlan $timetableActivitiesPlan,
        private readonly BuildTimetableActivitySessionsPlan $timetableActivitySessionsPlan,
        private readonly BuildRecordFollowupPlan $recordFollowupPlan,
        private readonly BuildAccompanimentsPlan $accompanimentsPlan,
        private readonly BuildStudentGoalsPlan $studentGoalsPlan,
        private readonly BuildDiaryTagsPlan $diaryTagsPlan,
        private readonly BuildAccompanimentSynthesesPlan $synthesesPlan,
        private readonly BuildPedagogicalProfilesPlan $pedagogicalProfilesPlan,
        private readonly BuildStudentNotebookEntriesPlan $studentNotebookPlan,
        private readonly BuildCollaborationRequestsPlan $collaborationRequestsPlan,
        private readonly BuildPedagogicalResourcesPlan $resourcesPlan,
        private readonly BuildDescriptorsPlan $descriptorsPlan,
        private readonly BuildLearningsPlan $learningsPlan,
        private readonly BuildStudentContextPlan $studentContextPlan,
        private readonly BuildPersonalPlanningPlan $personalPlanningPlan,
        private readonly BuildHigherEducationPlan $higherEducationPlan,
        private readonly RestoreLimits $restoreLimits,
    ) {}

    /**
     * @param  array<string, mixed>  $canonical
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @param  array<string, list<string>>  $recover  the deleted records the teacher chose to bring back, by domain (`evidence_records`, `interventions`, `instruments`, `assessment_profiles`); nothing is recovered by omission
     * @return array{rows: array<string, array<int, array<string, mixed>>>, counts: array<string, array<string, int>>, can_confirm: bool, blocking: list<string>, fingerprint: string, subject_ambiguities: list<array<string, mixed>>, subject_pending: int}
     */
    public function build(array $canonical, Organization $destination, User $actor, array $rowIssues, array $recover = []): array
    {
        $classesIn = $canonical['classes'] ?? [];
        $studentsIn = $canonical['students'] ?? [];
        $enrollmentsIn = $canonical['enrollments'] ?? [];

        // Só as linhas SEM referência estável procuram o ano pela designação (um ficheiro ≤55). Uma linha que traz
        // `academic_year_ulid` só resolve por ela: a designação nunca a leva para outro ano (A1).
        $withoutStableReference = fn (mixed $rows): array => array_values(array_filter(is_array($rows) ? $rows : [], fn (mixed $row): bool => is_array($row) && ($row['academic_year_ulid'] ?? null) === null));
        $academicYearLabels = $this->pluckReferenced($withoutStableReference($classesIn), 'academic_year')
            ->merge($this->pluckReferenced($withoutStableReference($canonical['academic_periods'] ?? []), 'academic_year'))
            ->merge($this->pluckReferenced($withoutStableReference($canonical['assessment_profiles'] ?? []), 'academic_year'))
            ->merge($this->pluckReferenced($withoutStableReference($canonical['reports'] ?? []), 'academic_year'))->filter()->unique()->values();
        $subjectNames = $this->pluckReferenced($classesIn, 'subject')
            ->merge($this->pluckReferenced($canonical['assessment_profiles'] ?? [], 'subject'))
            ->merge($this->pluckReferenced($canonical['domains'] ?? [], 'subject'))->filter()->unique()->values();
        $academicYears = $this->classifyAcademicYears($canonical['academic_years'] ?? [], $academicYearLabels, $destination, (int) ($canonical['schema_version'] ?? 0));
        // Numa instituição, quem não é o responsável não cria estrutura pelo restauro (StructureAuthority).
        $mayCreateStructure = StructureAuthority::mayCreate($destination, $actor);
        $authorise = fn (string $kind): Closure =>
            /**
             * @param  array<string, mixed>  $row
             * @return array<string, mixed>
             */
            fn (array $row): array => StructureAuthority::refuseNew($row, $mayCreateStructure, $kind);
        $academicYears = ['rows' => array_map($authorise('academic_years'), $academicYears['rows']), 'byLabel' => $academicYears['byLabel']->map($authorise('academic_years'))];
        // O que o ficheiro usa, para saber que disciplinas leva sem uso: pela referência estável onde a linha a tem
        // (v62: turmas, perfis, domínios e sequências) e pelo nome nas linhas que não a têm (ficheiros anteriores, e
        // as turmas, perfis e domínios das cópias v62 escritas antes desta correção) — o mesmo padrão dos anos.
        $withoutSubjectReference = fn (mixed $rows): array => array_values(array_filter(is_array($rows) ? $rows : [], fn (mixed $row): bool => is_array($row) && ($row['subject_ulid'] ?? null) === null));
        $subjectUlids = $this->pluckReferenced($classesIn, 'subject_ulid')
            ->merge($this->pluckReferenced($canonical['assessment_profiles'] ?? [], 'subject_ulid'))
            ->merge($this->pluckReferenced($canonical['domains'] ?? [], 'subject_ulid'))
            ->merge($this->pluckReferenced($canonical['lesson_sequences'] ?? [], 'subject_ulid'))->filter()->unique()->values();
        $subjectNamesWithoutReference = $this->pluckReferenced($withoutSubjectReference($classesIn), 'subject')
            ->merge($this->pluckReferenced($withoutSubjectReference($canonical['assessment_profiles'] ?? []), 'subject'))
            ->merge($this->pluckReferenced($withoutSubjectReference($canonical['domains'] ?? []), 'subject'))->filter()->unique()->values();
        $subjects = $this->classifySubjects($canonical['subjects'] ?? [], $subjectNames, $destination, $subjectUlids, $subjectNamesWithoutReference);
        $subjects = ['rows' => array_map($authorise('subjects'), $subjects['rows']), 'byName' => $subjects['byName']->map($authorise('subjects'))];

        // Disciplinas homónimas numa cópia sem referência estável nas linhas: nunca «a primeira» nem «a última».
        // As linhas de um nome ambíguo ficam com a disciplina que é certa (ou que o professor escolheu) ou não
        // entram, e o restauro fica bloqueado até decidir (ver SubjectAmbiguity).
        // As linhas recusadas na validação ficam no instantâneo (`validation_issues`): lê-se daí, para a
        // pré-visualização e a confirmação decidirem o mesmo, seja quem for que constrói o plano.
        $storedIssues = is_array($canonical['validation_issues'] ?? null) ? $canonical['validation_issues'] : [];
        $fileComplete = collect([...$storedIssues, ...$rowIssues])->filter(fn (mixed $issue): bool => is_array($issue))
            ->whereIn('domain', SubjectAmbiguity::COMPLETENESS_DOMAINS)->isEmpty();
        $ambiguity = app(SubjectAmbiguity::class)->analyse($canonical, $destination, $actor, $subjects['rows'], $fileComplete);
        $canonical = $ambiguity['canonical'];
        $classesIn = $canonical['classes'] ?? [];

        foreach ($ambiguity['synthetic'] as $key => $row) {
            $subjects['byName'][$key] = $row;
        }

        // Uma disciplina homónima do ficheiro que, depois das escolhas, nenhuma linha usa não é criada.
        $unusedSubjects = array_flip($ambiguity['unused_subject_ulids']);

        foreach ($subjects['rows'] as $index => $row) {
            if (isset($unusedSubjects[(string) ($row['ulid'] ?? '')]) && $row['classification'] === 'new') {
                $subjects['rows'][$index] = ['ulid' => $row['ulid'], 'name' => $row['name'], 'classification' => 'unsupported',
                    'reason' => $this->t('Não é criada: nenhuma turma, perfil ou domínio desta cópia ficou associado a esta disciplina.')];
            }
        }

        // O1 — o sentido inverso da separação entre regimes: os dados de modelo ESCOLAR nunca entram num ano
        // nem numa unidade curricular do Ensino Superior. Decide-se pelo NÍVEL do ano de destino (o que já existe
        // na conta manda; um ano novo, o do ficheiro), nunca pelo regime da turma: uma turma sem regime levada
        // para um ano do superior por um `academic_year_ulid` adulterado também é uma unidade do superior.
        // Os planos escolares veem esses anos, turmas e inscrições como recusados; o do superior vê-os tal como são.
        $higherYearIds = array_flip(AcademicYear::query()->where('organization_id', $destination->getKey())->forHigherEducation()->pluck('id')->all());
        $isHigherYear = fn (?array $year): bool => $year !== null && (($year['existing_id'] ?? null) !== null
            ? isset($higherYearIds[(int) $year['existing_id']])
            : ($year['level'] ?? 'school') === 'higher');
        $schoolYearsByLabel = $academicYears['byLabel']->map(fn (array $year): array => $isHigherYear($year)
            ? ['ulid' => $year['ulid'] ?? null, 'label' => $year['label'], 'classification' => 'invalid', 'level' => 'higher', 'reason' => $this->higherEducationYearReason()]
            : $year);

        $structure = $this->structurePlan->build(
            $canonical['academic_periods'] ?? [],
            $canonical['scales'] ?? [],
            $canonical['instrument_types'] ?? [],
            $canonical['domains'] ?? [],
            $canonical['assessment_profiles'] ?? [],
            $canonical['assessment_profile_versions'] ?? [],
            $canonical['profile_version_domains'] ?? [],
            $canonical['profile_version_periods'] ?? [],
            $destination,
            $schoolYearsByLabel,
            $subjects['byName'],
            $actor,
            $recover['assessment_profiles'] ?? [],
        );

        // Uma turma com regime de avaliação do superior só pode resolver para um ano do superior (defesa em profundidade).
        $higherClassUlids = [];

        foreach ($canonical['higher_education_regimes'] ?? [] as $regime) {
            $higherClassUlids[(string) $regime['class_ulid']] = true;
        }

        $classRows = $this->classifyClasses($classesIn, $destination, $actor, $academicYears['byLabel'], $subjects['byName'], $structure['profileVersionsByUlid'], $higherClassUlids);
        $studentRows = $this->classifyStudents($studentsIn, $destination);

        // Issue #214 (o caso análogo ao da #189). Uma turma ou um aluno com a MESMA identidade
        // técnica (o mesmo ulid nesta organização) cujos dados mudaram desde a exportação continua
        // a ser a mesma turma ou o mesmo aluno. A linha continua `conflict` (ficam os dados atuais,
        // nada é renomeado nem reativado), mas o que dela depende resolve-se contra ela como contra
        // qualquer turma ou aluno que já existe: o que falta na conta volta, sem duplicados. Uma
        // correspondência só pela chave de negócio (designação, código) é ambígua e não leva âncora.
        // Só os dependentes veem esta vista; `rows['classes']`/`rows['students']` guardam a real.
        $classesByUlid = collect($classRows)->keyBy('ulid')->map($this->asExisting(...));
        $studentsByUlid = collect($studentRows)->keyBy('ulid')->map($this->asExisting(...));

        $enrollmentRows = $this->classifyEnrollments($enrollmentsIn, $destination, $classesByUlid, $studentsByUlid, $studentsIn);

        // Schema v31 (E13) — the exporter's own accompaniments: personal destinations
        // only (an institution's assignments are never restored), the student resolved
        // WITHOUT needing an enrolment.
        $accompaniments = $this->accompanimentsPlan->build(
            $canonical['accompaniments'] ?? [],
            $destination,
            $actor,
            $studentsByUlid,
        );

        // Issue #189 (E09, product-direction §4.2.5). An enrolment whose STATE changed since
        // the export (transferred, left, concluded — or reactivated) is still the same
        // enrolment. The preview keeps saying so (`conflict`, the current state stays), but
        // everything that hangs from it resolves against it as against any enrolment that is
        // already there: the history comes back, the state does not move. Only the
        // collaborators see this view; `rows['enrollments']` keeps the real classification.
        $enrollmentsByUlid = collect($enrollmentRows)->keyBy('ulid')->map($this->asExisting(...));
        // Where each class and enrolment of the file lands in the destination, before the views below refuse some
        // to the school or higher education plans (WritableClasses reads them).
        $locatableClasses = $classesByUlid;
        $locatableEnrollments = $enrollmentsByUlid;

        // O1: as unidades do superior (e as suas inscrições), recusadas a todos os planos escolares.
        [$unitClassUlids, $unitEnrollmentUlids] = $this->higherEducationUnits($classRows, $enrollmentRows, $academicYears['byLabel'], $isHigherYear, $destination);
        // E o inverso, para o plano do superior: uma turma que fica num ano da ESCOLA (nova ou já existente) não
        // recebe regime, notas nem histórico — a escrita recusá-lo-ia (`WriteHigherEducation::assertHigherEducationClass()`)
        // e a pré-visualização tem de dizer o mesmo que a escrita faz.
        $higherEducationClassesByUlid = $classesByUlid->map(fn (array $row, int|string $ulid): array => ! isset($unitClassUlids[$ulid]) && in_array($row['classification'], ['new', 'existing'], true)
            ? $this->refusedForSchoolClass($row) : $row);
        $higherEducationEnrollmentsByUlid = $enrollmentsByUlid->map(fn (array $row, int|string $ulid): array => ! isset($unitEnrollmentUlids[$ulid]) && in_array($row['classification'], ['new', 'existing'], true)
            ? $this->refusedForSchoolClass($row) : $row);
        $classesByUlid = $classesByUlid->map(fn (array $row, int|string $ulid): array => isset($unitClassUlids[$ulid]) ? $this->refusedForUnit($row) : $row);
        $enrollmentsByUlid = $enrollmentsByUlid->map(fn (array $row, int|string $ulid): array => isset($unitEnrollmentUlids[$ulid]) ? $this->refusedForUnit($row) : $row);

        // Schema v14 — needs only the classes, and decides its own author
        // gate before looking at anything in the destination.
        $classNotebookEntries = $this->classNotebookEntriesPlan->build(
            $canonical['class_notebook_entries'] ?? [],
            $destination,
            $actor,
            $classesByUlid,
        );

        // Schema v17 — the exporter's own non-teaching activities: the same
        // author gate, and the class is only a reference.
        $timetableActivities = $this->timetableActivitiesPlan->build(
            $canonical['timetable_activities'] ?? [],
            $destination,
            $actor,
            $classesByUlid,
            $studentsByUlid,
        );

        // Schema v19 — the exporter's own per-session records of those
        // activities. Needs the activities plan: a session attaches to an
        // activity restorable in this same file, or becomes an orphan.
        $timetableActivitySessions = $this->timetableActivitySessionsPlan->build(
            $canonical['timetable_activity_occurrences'] ?? [],
            $destination,
            $actor,
            $classesByUlid,
            $timetableActivities['rows']['timetable_activities'],
            $studentsByUlid,
        );

        $data = $this->dataPlan->build(
            $canonical['instruments'] ?? [],
            $canonical['instrument_groups'] ?? [],
            $canonical['instrument_items'] ?? [],
            $canonical['item_domain_allocations'] ?? [],
            $canonical['student_item_scores'] ?? [],
            $canonical['classifications'] ?? [],
            $canonical['self_assessment_templates'] ?? [],
            $canonical['self_assessment_questions'] ?? [],
            $canonical['self_assessments'] ?? [],
            $canonical['self_assessment_responses'] ?? [],
            $destination,
            $actor,
            $classesByUlid,
            $enrollmentsByUlid,
            $structure['periodsByUlid'],
            $structure['domainsByUlid'],
            $structure['profileVersionsByUlid'],
            $structure['scaleResolution'],
            $structure['instrumentTypeResolution'],
            $recover['instruments'] ?? [],
        );

        $records = $this->recordsPlan->build(
            $canonical['interim_assessments'] ?? [],
            $canonical['evidence_records'] ?? [],
            $canonical['interventions'] ?? [],
            $canonical['intervention_reviews'] ?? [],
            $canonical['reports'] ?? [],
            $destination,
            $actor,
            $classesByUlid,
            $enrollmentsByUlid,
            $structure['periodsByUlid'],
            $structure['domainsByUlid'],
            $schoolYearsByLabel,
            $recover['evidence_records'] ?? [],
            $recover['interventions'] ?? [],
            array_values(array_filter(array_column($canonical['assessment_moments'] ?? [], 'ulid'), 'is_string')),
            $this->momentClassUlids($canonical['assessment_moments'] ?? []),
            $structure['scaleResolution'],
        );

        // Schema v25 (E08) — the saved Pautas and the consolidation moments: after the interim
        // assessments they may point at, the classes, the periods and the profile versions.
        $assessmentMoments = $this->assessmentMomentsPlan->build(
            $canonical['evaluation_sheet_exports'] ?? [],
            $canonical['assessment_moments'] ?? [],
            $destination,
            $actor,
            $classesByUlid,
            $structure['periodsByUlid'],
            $structure['profileVersionsByUlid'],
            collect($records['rows']['interim_assessments'])->keyBy('ulid'),
        );

        $instrumentsByUlid = collect($data['rows']['instruments'])->keyBy('ulid');

        $resultsAnalysisNotes = $this->resultsAnalysisNotesPlan->build(
            $canonical['results_analysis_notes'] ?? [],
            $destination,
            $actor,
            $instrumentsByUlid,
        );

        // Schema v23 — the teacher's private comments on a student in an element:
        // needs the instruments AND the enrolments classified above.
        $instrumentStudentComments = $this->instrumentStudentCommentsPlan->build(
            $canonical['instrument_student_comments'] ?? [],
            $destination,
            $actor,
            $instrumentsByUlid,
            $enrollmentsByUlid,
        );

        // Schema v51 (EE06) — the exceptions to the application of an adaptation: needs the
        // instruments, the enrolments and the measures, of the classes and of the accompaniments.
        $adaptationExceptions = $this->adaptationExceptionsPlan->build(
            $canonical['assessment_adaptation_exceptions'] ?? [],
            $destination,
            $actor,
            $instrumentsByUlid,
            $enrollmentsByUlid,
            collect([...$records['rows']['interventions'], ...$accompaniments['rows']['accompaniment_measures']])->keyBy('ulid'),
        );

        // Schema v55 (ensino superior, experimental) — the regime, components, scores, improvements
        // and exam attempts of the higher education units: needs the classes and the enrolments
        // classified above. Never asks for the capability: revoking it closes the area, not the data.
        $higherEducation = $this->higherEducationPlan->build($canonical, $destination, $actor, $higherEducationClassesByUlid, $higherEducationEnrollmentsByUlid);

        // Schema v53 (E17, P2) — the reading anchors of the measures: needs the measures, the moments
        // and the domains classified above, and the enrolments whose values it carries.
        $readingAnchors = $this->readingAnchorsPlan->build(
            $canonical['intervention_reading_anchors'] ?? [],
            $destination,
            $actor,
            collect($records['rows']['interventions'])->keyBy('ulid'),
            collect($assessmentMoments['rows']['assessment_moments'])->keyBy('ulid'),
            $structure['domainsByUlid'],
            $enrollmentsByUlid,
        );

        $lessons = $this->lessonsPlan->build(
            $canonical['class_groups'] ?? [],
            $canonical['class_group_memberships'] ?? [],
            $canonical['recurring_lesson_slots'] ?? [],
            $canonical['cancelled_lesson_occurrences'] ?? [],
            $canonical['lessons'] ?? [],
            $canonical['lesson_summaries'] ?? [],
            $canonical['lesson_plans'] ?? [],
            $canonical['lesson_attendances'] ?? [],
            $destination,
            $actor,
            $classesByUlid,
            $enrollmentsByUlid,
        );

        // Schema v24 — the exporter's personal lesson reminders (and, for a backup
        // ≤v23, the `private_notes` of the summaries restored as new): needs the
        // lessons and the summaries classified above. The owner is the actor.
        $lessonReminders = $this->lessonRemindersPlan->build(
            $canonical['lesson_reminders'] ?? [],
            $lessons['rows']['lesson_summaries'],
            $destination,
            $actor,
            collect($lessons['rows']['lessons'])->keyBy('ulid'),
            $lessons['legacy_notes'],
        );

        // Schema v36 (E13, EE10) — the exporter's own individual goals: after the
        // accompaniments they anchor on and the sessions their observations may point at.
        $studentGoals = $this->studentGoalsPlan->build(
            $canonical['student_goals'] ?? [],
            $destination,
            $actor,
            $accompaniments['rows']['accompaniments'],
            $timetableActivitySessions['rows']['timetable_activity_occurrences'],
        );

        // Schema v37 (E13, contributo 1, decisão 4) — the exporter's own diary tags: personal,
        // restored only into a PERSONAL organization, for the same account.
        $diaryTags = $this->diaryTagsPlan->build($canonical['diary_tags'] ?? [], $destination, $actor);

        // Schema v38 (E13, contributo 1, decisão 1) — the exporter's own finalized evaluation
        // syntheses, after the accompaniments they anchor on.
        $syntheses = $this->synthesesPlan->build($canonical['accompaniment_syntheses'] ?? [], $destination, $actor, $accompaniments['rows']['accompaniments']);

        // Schema v39 (E13, contributo 1, decisão 5) — the students' pedagogical profiles, after
        // the students and the accompaniments that bring them.
        $pedagogicalProfiles = $this->pedagogicalProfilesPlan->build(
            $canonical['student_pedagogical_profiles'] ?? [],
            $destination,
            $actor,
            $studentsByUlid,
            $canonical['accompaniments'] ?? [],
            $accompaniments['rows']['accompaniments'],
        );

        // Schema v41 (§10.22) — the actor's own pedagogical notebook entries, after the students
        // and the accompaniments that bring them.
        $studentNotebook = $this->studentNotebookPlan->build(
            $canonical['student_notebook_entries'] ?? [],
            $destination,
            $actor,
            $studentsByUlid,
            $canonical['accompaniments'] ?? [],
            $accompaniments['rows']['accompaniments'],
        );

        // O1 — nenhuma perda silenciosa: um registo da caderneta com contexto numa unidade do superior restaura-se,
        // mas sem a turma (a escrita retira-a, ver `AssertNoSchoolDataInHigherEducation::schoolClasses()`). Avisa-se.
        $studentNotebook['rows']['student_notebook_entries'] = $this->noticeNotebookEntriesInUnits(
            $studentNotebook['rows']['student_notebook_entries'],
            $canonical['student_notebook_entries'] ?? [],
            $unitClassUlids,
        );

        // Schema v42 (E14) — the exporter's own external collaboration requests: after the
        // accompaniments, classes and students their context points at.
        $collaborationRequests = $this->collaborationRequestsPlan->build(
            $canonical['collaboration_requests'] ?? [], $destination, $actor, $accompaniments['rows']['accompaniments'], $classesByUlid, $studentsByUlid,
        );

        // Schema v43 (E13, EE17) — the exporter's own resources and strategies: personal, restored
        // only into a PERSONAL organization, for the same account. The references follow them.
        $resources = $this->resourcesPlan->build($canonical['pedagogical_resources'] ?? [], $destination, $actor);

        // Schema v61 (P8.2) — the exporter's own descriptors: for the same account, private, in any destination.
        $descriptors = $this->descriptorsPlan->build($canonical['descriptors'] ?? [], $destination, $actor);

        // Schema v63 — the exporter's own learnings (same account, private, by ulid) and the associations of
        // the questions, after the elements, groups and questions they point at.
        $learnings = $this->learningsPlan->build(
            $canonical['learning_entries'] ?? [],
            $canonical['learning_links'] ?? [],
            $destination,
            $actor,
            $instrumentsByUlid,
            collect($data['rows']['instrument_groups'])->keyBy('ulid'),
            collect($data['rows']['instrument_items'])->keyBy('ulid'),
            collect([...($canonical['instrument_items'] ?? []), ...($canonical['instrument_groups'] ?? [])])
                ->filter(fn (mixed $row): bool => is_array($row) && is_string($row['ulid'] ?? null) && is_string($row['instrument_ulid'] ?? null))
                ->mapWithKeys(fn (array $row): array => [(string) $row['ulid'] => (string) $row['instrument_ulid']])
                ->all(),
        );

        // Schema v62 — what hangs from a student, an enrolment or a class (characterisations, decisions per
        // domain, windows of non-attendance, external results, «different students» marks), after the
        // enrolments and the structure; and the calendar and the lesson sequences, after the years and subjects.
        $studentContext = $this->studentContextPlan->build(
            $canonical, $destination, $actor, $classesByUlid, $enrollmentsByUlid, $studentsByUlid,
            $structure['periodsByUlid'], $structure['domainsByUlid'], $structure['profileVersionsByUlid'], $structure['scaleResolution'],
        );
        $personalPlanning = $this->personalPlanningPlan->build($canonical, $destination, $actor, $classesByUlid, $academicYears['rows'], $subjects['rows']);

        // Schema v21 — the history of the corrections of the exporter's own lesson outcomes:
        // needs the lessons plan, because a correction is only restored with its lesson.
        $lessonOutcomeRectifications = $this->lessonOutcomeRectificationsPlan->build(
            $canonical['lesson_outcome_rectifications'] ?? [],
            $destination,
            $actor,
            $lessons['rows']['lessons'],
        );

        // Schema v15 — after the logbook records: a declaration covers records,
        // and each covered occurrence is mapped to what this restore will
        // leave in the destination.
        $recordFollowups = $this->recordFollowupPlan->build(
            $canonical['record_followup_cases'] ?? [],
            $canonical['record_followup_confirmations'] ?? [],
            $destination,
            $actor,
            $classesByUlid,
            $enrollmentsByUlid,
            $structure['periodsByUlid'],
            $canonical,
            $records['rows']['evidence_records'] ?? [],
        );

        $rows = array_merge(
            [
                'academic_years' => $academicYears['rows'],
                'subjects' => $subjects['rows'],
                'classes' => $classRows,
                'students' => $studentRows,
                'enrollments' => $enrollmentRows,
            ],
            $structure['rows'],
            $data['rows'],
            $records['rows'],
            $assessmentMoments['rows'],
            $lessons['rows'],
            $lessonOutcomeRectifications['rows'],
            $lessonReminders['rows'],
            $resultsAnalysisNotes['rows'],
            $instrumentStudentComments['rows'],
            $adaptationExceptions['rows'],
            $higherEducation['rows'],
            $readingAnchors['rows'],
            $classNotebookEntries['rows'],
            $accompaniments['rows'],
            $timetableActivities['rows'],
            $timetableActivitySessions['rows'],
            $studentGoals['rows'],
            $diaryTags['rows'],
            $syntheses['rows'],
            $pedagogicalProfiles['rows'],
            $studentNotebook['rows'],
            $collaborationRequests['rows'],
            $resources['rows'],
            $descriptors['rows'],
            $learnings['rows'],
            $studentContext['rows'],
            $personalPlanning['rows'],
            $recordFollowups['rows'],
        );

        // O restauro respeita as turmas que quem restaura pode escrever, também no que nelas se escreve por
        // outras vias (uma inscrição, um elemento, um item ou uma aula que já existem): uma linha que cairia numa
        // turma arquivada, só observada ou — numa instituição, responsável incluído — não lecionada não se
        // escreve, com o motivo da turma (WritableClasses). O que já existe continua `existing`.
        $rows = (new WritableClasses($destination, $actor))->enforce($rows, $canonical, $locatableClasses, $locatableEnrollments);
        $rows = $this->refuseStudentsWithoutEnrolment($rows, $destination);

        $rows = $this->noticeLegacyYearReferences($rows, $canonical, $academicYears['byLabel']);
        $rows = $this->explainHigherEducationRefusals($rows, $canonical, $unitClassUlids, $unitEnrollmentUlids, $academicYears['byLabel'], $isHigherYear, $higherEducationClassesByUlid, $higherEducationEnrollmentsByUlid);
        $rows = $this->markHistoryRecovered($this->markRecoveredAndChanged($rows), $enrollmentsIn);

        // Computed BEFORE the validation issues join the rows: the executor never
        // gets them, and the two plans must hash the same thing.
        $fingerprint = $this->fingerprint($rows, $ambiguity['signature']);
        $issuesByDomain = collect($rowIssues)->groupBy('domain');

        // Every domain, child rows included: a refused row of a flat child
        // domain (score, allocation, weight, response, cancelled occurrence)
        // is a descriptor like any other and must reach "Pontos a rever".
        // Safe because the appended row is `invalid` and every writer only
        // acts on `new` rows (or `existing`/`conflict` rows carrying an id).
        foreach ($rows as $domain => $domainRows) {
            $rows[$domain] = $this->appendRowIssues($domainRows, $issuesByDomain->get($domain, collect()));
        }

        $counts = [];
        $hasNew = false;
        $hasRecover = false;

        foreach ($rows as $domain => $domainRows) {
            // `changed` is a SUBSET of `conflict` (an existing record whose data differs
            // from the file); `recover` is never counted as `new`.
            $tally = ['new' => 0, 'existing' => 0, 'conflict' => 0, 'invalid' => 0, 'unsupported' => 0, 'deleted' => 0, 'recover' => 0, 'changed' => 0];

            foreach ($domainRows as $row) {
                $classification = (string) $row['classification'];
                $tally[$classification] = ($tally[$classification] ?? 0) + 1;

                if ($classification === 'conflict' && ($row['changed'] ?? false) === true) {
                    $tally['changed']++;
                }

                if ($classification === 'new') {
                    $hasNew = true;
                }

                if ($classification === 'recover') {
                    $hasRecover = true;
                }
            }

            $counts[$domain] = $tally;
        }

        // Os números de lição que colidem e, desde que o restauro existe no Base, os limites do
        // plano (turmas e alunos ativos): o que já se sabe que os ultrapassa não se confirma.
        $blocking = [...$lessons['blocking'], ...$this->restoreLimits->blocking($canonical, $rows, $destination)];

        return [
            'rows' => $rows,
            'counts' => $counts,
            // `blocking`: motivos que impedem o restauro INTEIRO (nada é gravado a
            // meio). Hoje, números de lição que colidem com aulas do destino.
            'blocking' => $blocking,
            // Também impede o restauro inteiro: conjuntos de disciplinas homónimas por decidir.
            'can_confirm' => ($hasNew || $hasRecover) && $blocking === [] && $ambiguity['pending'] === 0,
            'fingerprint' => $fingerprint,
            // Os grupos de disciplinas homónimas (só os de uma cópia sem referência estável nas linhas) e
            // quantos conjuntos falta decidir.
            'subject_ambiguities' => $ambiguity['groups'],
            'subject_pending' => $ambiguity['pending'],
        ];
    }

    /**
     * Numa instituição um aluno só se cria inscrevendo-o numa turma onde se escreve — ninguém, o responsável
     * incluído, o cria solto (num acompanhamento só se criam alunos numa conta pessoal). Um aluno novo cuja
     * inscrição não vai entrar fica de fora, com o motivo. Numa conta pessoal há alunos sem turma
     * (acompanhamentos e apoios) e nada muda.
     *
     * @param  array<string, array<int, array<string, mixed>>>  $rows
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function refuseStudentsWithoutEnrolment(array $rows, Organization $destination): array
    {
        if ($destination->isPersonal()) {
            return $rows;
        }

        $enrolled = collect($rows['enrollments'])->where('classification', 'new')->pluck('student_ulid')->flip();

        $refused = [];

        $rows['students'] = array_map(function (array $row) use ($enrolled, &$refused): array {
            if (($row['classification'] ?? null) !== 'new' || $enrolled->has($row['ulid'])) {
                return $row;
            }

            $refused[(string) $row['ulid']] = true;

            return [...$row, 'classification' => 'invalid', 'reason' => $this->t('A inscrição deste aluno não é restaurada, e numa instituição um aluno não se cria sem turma.')];
        }, $rows['students']);

        // O que estava preso a um aluno recusado (por exemplo, «são alunos diferentes») deixa de aparecer como
        // novo: a pré-visualização mostra o que se vai aplicar.
        foreach ($rows as $domain => $domainRows) {
            if ($domain === 'students' || $domain === 'enrollments') {
                continue;
            }

            $rows[$domain] = array_map(function (array $row) use ($refused): array {
                $students = [$row['student_ulid'] ?? null, ...($row['student_ulids'] ?? [])];

                return ($row['classification'] ?? null) === 'new' && array_filter($students, fn (mixed $ulid): bool => is_string($ulid) && isset($refused[$ulid])) !== []
                    ? [...$row, 'classification' => 'invalid', 'reason' => $this->t('O aluno a que isto diz respeito não é restaurado.')]
                    : $row;
            }, $domainRows);
        }

        return $rows;
    }

    /**
     * O1 — as turmas que, no destino, são unidades curriculares do Ensino Superior, e as inscrições nelas.
     *
     * Pelo nível do ano: uma turma que já existe na conta (pelo ulid ou pela chave de negócio) é o que lá está;
     * uma turma nova é o ano do ficheiro para onde vai. Uma inscrição que já existe é a da turma onde está.
     *
     * @param  array<int, array<string, mixed>>  $classRows
     * @param  array<int, array<string, mixed>>  $enrollmentRows
     * @param  Collection<string, array<string, mixed>>  $academicYearsByLabel
     * @param  callable(array<string, mixed>|null): bool  $isHigherYear
     * @return array{array<string, true>, array<string, true>}
     */
    private function higherEducationUnits(array $classRows, array $enrollmentRows, Collection $academicYearsByLabel, callable $isHigherYear, Organization $destination): array
    {
        $existingClassIds = collect($classRows)->pluck('existing_id')->filter()->all();
        $higherClassIds = $existingClassIds === [] ? [] : array_flip(SchoolClass::query()->where('organization_id', $destination->getKey())
            ->whereIn('id', $existingClassIds)
            ->whereIn('academic_year_id', AcademicYear::query()->forHigherEducation()->select('academic_years.id'))
            ->pluck('id')->all());
        $units = [];

        foreach ($classRows as $row) {
            $existingId = $row['existing_id'] ?? null;
            $isUnit = $existingId !== null
                ? isset($higherClassIds[(int) $existingId])
                : $row['classification'] === 'new' && $isHigherYear(is_string($row['academic_year_ulid'] ?? null) ? $academicYearsByLabel->get('ulid:'.$row['academic_year_ulid']) : null);

            if ($isUnit) {
                $units[(string) $row['ulid']] = true;
            }
        }

        $existingEnrollmentIds = collect($enrollmentRows)->pluck('existing_id')->filter()->all();
        $unitEnrollmentIds = $existingEnrollmentIds === [] ? [] : array_flip(Enrollment::query()->where('organization_id', $destination->getKey())
            ->whereIn('id', $existingEnrollmentIds)
            ->whereIn('class_id', SchoolClass::query()->whereIn('academic_year_id', AcademicYear::query()->forHigherEducation()->select('academic_years.id'))->select('classes.id'))
            ->pluck('id')->all());
        $unitEnrollments = [];

        foreach ($enrollmentRows as $row) {
            $existingId = $row['existing_id'] ?? null;
            $isUnit = $existingId !== null
                ? isset($unitEnrollmentIds[(int) $existingId])
                : isset($units[(string) ($row['class_ulid'] ?? '')]);

            if ($isUnit) {
                $unitEnrollments[(string) $row['ulid']] = true;
            }
        }

        return [$units, $unitEnrollments];
    }

    /**
     * How a school plan sees a unit (or an enrolment in one): refused, with the reason, so every row that
     * hangs from it is refused too and nothing is written.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function refusedForUnit(array $row): array
    {
        return ['ulid' => $row['ulid'] ?? null, 'label' => $row['label'] ?? null, 'classification' => 'invalid', 'higher_education_unit' => true, 'reason' => $this->higherEducationUnitReason()];
    }

    /**
     * Num ficheiro ≤55 a designação identificava o ano, mas uma linha que traga `academic_year_ulid` resolve por
     * ele (`YearReference`). Quando esse ano tem OUTRA designação, a linha restaura-se na mesma — é um aviso, não
     * uma recusa — e a pré-visualização diz que a referência se sobrepôs à designação.
     *
     * @param  array<string, array<int, array<string, mixed>>>  $rows
     * @param  array<string, mixed>  $canonical
     * @param  Collection<string, array<string, mixed>>  $academicYearsByLabel
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function noticeLegacyYearReferences(array $rows, array $canonical, Collection $academicYearsByLabel): array
    {
        if ((int) ($canonical['schema_version'] ?? 0) >= 56) {
            return $rows;
        }

        foreach (['classes', 'academic_periods', 'assessment_profiles', 'reports'] as $domain) {
            $overridden = [];

            foreach (is_array($canonical[$domain] ?? null) ? $canonical[$domain] : [] as $source) {
                $reference = is_array($source) ? ($source['academic_year_ulid'] ?? null) : null;
                $year = is_string($reference) ? $academicYearsByLabel->get('ulid:'.$reference) : null;

                if ($year !== null && is_string($source['ulid'] ?? null) && is_string($source['academic_year'] ?? null) && $year['label'] !== $source['academic_year']) {
                    $overridden[$source['ulid']] = $this->t(
                        'Ficheiro de uma versão anterior: a referência do ano letivo aponta para «:resolved», e não para «:label» como diz a designação. Foi usada a referência.',
                        ['resolved' => (string) $year['label'], 'label' => $source['academic_year']],
                    );
                }
            }

            foreach ($rows[$domain] ?? [] as $index => $row) {
                $notice = is_string($row['ulid'] ?? null) ? ($overridden[$row['ulid']] ?? null) : null;

                if ($notice !== null && $row['classification'] !== 'invalid') {
                    $rows[$domain][$index]['notice'] = is_string($row['notice'] ?? null) && $row['notice'] !== '' ? $row['notice'].' '.$notice : $notice;
                }
            }
        }

        return $rows;
    }

    /**
     * How the higher education plan sees a class that stays in a SCHOOL year (or an enrolment in one).
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function refusedForSchoolClass(array $row): array
    {
        return ['ulid' => $row['ulid'] ?? null, 'label' => $row['label'] ?? null, 'classification' => 'invalid', 'school_class' => true, 'reason' => $this->schoolClassReason()];
    }

    private function schoolClassReason(): string
    {
        return $this->t('Esta turma é de um ano letivo da escola: o regime, as notas e o histórico do Ensino Superior não são restaurados nela.');
    }

    /**
     * Each school row refused because it points straight at a unit (by its class or its enrolment) or at a
     * higher education year says so — one reason, in one place, instead of each plan's generic «a turma não
     * pode ser restaurada». The rows that only hang from such a row keep their own reason, which names it.
     *
     * @param  array<string, array<int, array<string, mixed>>>  $rows
     * @param  array<string, mixed>  $canonical
     * @param  array<string, true>  $unitClassUlids
     * @param  array<string, true>  $unitEnrollmentUlids
     * @param  Collection<string, array<string, mixed>>  $academicYearsByLabel
     * @param  callable(array<string, mixed>|null): bool  $isHigherYear
     * @param  Collection<int|string, array<string, mixed>>  $higherEducationClassesByUlid
     * @param  Collection<int|string, array<string, mixed>>  $higherEducationEnrollmentsByUlid
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function explainHigherEducationRefusals(array $rows, array $canonical, array $unitClassUlids, array $unitEnrollmentUlids, Collection $academicYearsByLabel, callable $isHigherYear, Collection $higherEducationClassesByUlid, Collection $higherEducationEnrollmentsByUlid): array
    {
        $schoolClassUlids = $higherEducationClassesByUlid->filter(fn (array $row): bool => ($row['school_class'] ?? false) === true)->all();
        $schoolEnrollmentUlids = $higherEducationEnrollmentsByUlid->filter(fn (array $row): bool => ($row['school_class'] ?? false) === true)->all();
        $notSchool = ['academic_years', 'subjects', 'classes', 'students', 'enrollments'];
        $yearDomains = ['academic_periods', 'assessment_profiles', 'reports'];

        foreach ($rows as $domain => $domainRows) {
            if (in_array($domain, $notSchool, true) || ! is_array($canonical[$domain] ?? null)) {
                continue;
            }

            $higherEducation = str_starts_with($domain, 'higher_education_');
            $sourceByUlid = collect($canonical[$domain])->filter(fn (mixed $row): bool => is_array($row) && is_string($row['ulid'] ?? null))->keyBy('ulid');

            foreach ($domainRows as $index => $row) {
                $source = is_string($row['ulid'] ?? null) && $row['classification'] === 'invalid' ? $sourceByUlid->get($row['ulid']) : null;

                if ($source === null) {
                    continue;
                }

                if ($higherEducation) {
                    // O inverso: uma linha do superior cuja turma (ou inscrição) fica numa turma da escola resolúvel.
                    $classUlid = (string) ($source['class_ulid'] ?? '');
                    $enrollmentUlid = (string) ($source['enrollment_ulid'] ?? '');

                    if (($classUlid !== '' && isset($schoolClassUlids[$classUlid])) || ($enrollmentUlid !== '' && isset($schoolEnrollmentUlids[$enrollmentUlid]))) {
                        $rows[$domain][$index]['reason'] = $this->schoolClassReason();
                    }

                    continue;
                }

                if (isset($unitClassUlids[(string) ($source['class_ulid'] ?? '')]) || isset($unitEnrollmentUlids[(string) ($source['enrollment_ulid'] ?? '')])) {
                    $rows[$domain][$index]['reason'] = $this->higherEducationUnitReason();
                } elseif (in_array($domain, $yearDomains, true) && YearReference::key($source) !== null && $isHigherYear(YearReference::find($academicYearsByLabel, $source))) {
                    $rows[$domain][$index]['reason'] = $this->higherEducationYearReason();
                }
            }
        }

        return $rows;
    }

    /**
     * The rows the child classifiers saw as `existing` + `recover` (a deleted
     * record the teacher chose to bring back) become `recover` rows only now,
     * after every dependent has treated them like a parent that is already there.
     * A `conflict` row that differs from the file because the destination's own
     * data differs gets `changed`, set in ONE place: every such row carries the
     * same reason.
     *
     * @param  array<string, array<int, array<string, mixed>>>  $rows
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function markRecoveredAndChanged(array $rows): array
    {
        // Every «same identity, different data» reason — records, classes, students
        // and enrolments alike — ends the same way.
        $differsSuffix = $this->t('mas os dados diferem.');

        foreach ($rows as $domain => $domainRows) {
            foreach ($domainRows as $index => $row) {
                if (($row['recover'] ?? false) === true) {
                    $rows[$domain][$index] = array_filter([
                        'ulid' => $row['ulid'], 'classification' => 'recover', 'existing_id' => $row['existing_id'],
                        'recovery_label' => $row['recovery_label'] ?? null, 'reason' => null,
                        'title' => $row['title'] ?? null, 'name' => $row['name'] ?? null,
                    ], fn (mixed $value, string $key): bool => $value !== null || $key === 'reason' || $key === 'recovery_label', ARRAY_FILTER_USE_BOTH);
                } elseif (($row['classification'] ?? null) === 'conflict' && isset($row['existing_id'])
                    && (($row['history_anchor'] ?? false) === true || str_ends_with((string) ($row['reason'] ?? ''), $differsSuffix))) {
                    $rows[$domain][$index]['changed'] = true;
                }
            }
        }

        return $rows;
    }

    /**
     * Issues #189 and #214. The rows that will be written ONLY because an enrolment whose
     * state changed, or a class or a student whose data changed, served as their reference
     * are marked, so the preview can say «histórico recuperado» apart from «dados atuais» —
     * two different things (product-direction §4.2.4). A mark, never a classification: the
     * row is `new` like any other, and the fingerprint does not read it.
     *
     * The references spread down the graph: an enrolment of an anchored class or student is
     * a reference too (even one that already exists), and a `new` row that hangs from a
     * marked row is marked as well — it is `new` only because its parent is, so the count
     * would otherwise stop at the parents and understate what came back. A row points at its
     * parents by the `*_ulid` / `*_ulids` fields it carries.
     *
     * @param  array<string, array<int, array<string, mixed>>>  $rows
     * @param  array<int, array<string, mixed>>  $enrollmentsIn  the file's enrolments: an existing one carries no class or student of its own in the plan
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function markHistoryRecovered(array $rows, array $enrollmentsIn = []): array
    {
        $references = [];

        foreach (['classes', 'students', 'enrollments'] as $domain) {
            foreach ($rows[$domain] ?? [] as $row) {
                if (($row['history_anchor'] ?? false) === true && is_string($row['ulid'] ?? null)) {
                    $references[$row['ulid']] = true;
                }
            }
        }

        if ($references === []) {
            return $rows;
        }

        foreach ($enrollmentsIn as $enrollment) {
            if (is_string($enrollment['ulid'] ?? null)
                && (isset($references[(string) ($enrollment['class_ulid'] ?? '')]) || isset($references[(string) ($enrollment['student_ulid'] ?? '')]))) {
                $references[$enrollment['ulid']] = true;
            }
        }

        do {
            $grew = false;

            foreach ($rows as $domain => $domainRows) {
                foreach ($domainRows as $index => $row) {
                    if (($row['classification'] ?? null) !== 'new' || ($row['history_recovery'] ?? false) === true) {
                        continue;
                    }

                    if ($this->pointsAtAny($row, $references)) {
                        $rows[$domain][$index]['history_recovery'] = true;
                        $grew = true;

                        if (is_string($row['ulid'] ?? null)) {
                            $references[$row['ulid']] = true;
                        }
                    }
                }
            }
        } while ($grew);

        return $rows;
    }

    /**
     * The view the dependents see of a row that carries `history_anchor` (issues #189 and
     * #214): the same entity, so `existing`. The plan's own rows keep the real classification.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function asExisting(array $row): array
    {
        return ($row['history_anchor'] ?? false) === true ? ['classification' => 'existing'] + $row : $row;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, true>  $references
     */
    private function pointsAtAny(array $row, array $references): bool
    {
        foreach ($row as $key => $value) {
            if ($key === 'ulid') {
                continue;
            }

            if (str_ends_with($key, '_ulid') && is_string($value) && isset($references[$value])) {
                return true;
            }

            if (str_ends_with($key, '_ulids') && is_array($value)) {
                foreach ($value as $item) {
                    if (is_string($item) && isset($references[$item])) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * What the teacher sees, and nothing else: per domain and row, the identity
     * (the ulid, or the position for the rows that have none), the
     * classification and whether it can be recovered. Free text never enters.
     *
     * @param  array<string, array<int, array<string, mixed>>>  $rows
     * @param  array<string, array<string, string>>  $subjectChoices
     */
    private function fingerprint(array $rows, array $subjectChoices = []): string
    {
        ksort($rows);
        $shape = [];

        foreach ($rows as $domain => $domainRows) {
            foreach (array_values($domainRows) as $index => $row) {
                $shape[$domain][] = [$row['ulid'] ?? $index, $row['classification'], $row['recoverable'] ?? null];
            }
        }

        // A correspondência das disciplinas homónimas (a automática e a do professor): duas escolhas diferentes
        // podem dar as mesmas classificações, e a confirmação tem de ser a da pré-visualização.
        if ($subjectChoices !== []) {
            $shape['@subject_choices'] = $subjectChoices;
        }

        return hash('sha256', (string) json_encode($shape));
    }

    /**
     * `$canonical[...]` is `mixed` at the type level (the whole payload's
     * shape is only ever a loose `array<string, mixed>` — every collection
     * inside it comes from a different, independently validated domain),
     * so this narrows before ever calling `collect()->pluck()` on it,
     * rather than asking PHPStan to resolve a template type against
     * `mixed`.
     *
     * @return Collection<int, string>
     */
    private function pluckReferenced(mixed $rows, string $field): Collection
    {
        if (! is_array($rows)) {
            return collect();
        }

        /** @var list<string> $values */
        $values = [];

        foreach ($rows as $row) {
            $value = is_array($row) ? ($row[$field] ?? null) : null;

            if (is_string($value)) {
                $values[] = $value;
            }
        }

        return collect($values);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rowsIn
     * @param  Collection<int, non-falsy-string>  $referencedLabels
     * @return array{rows: array<int, array<string, mixed>>, byLabel: Collection<string, array<string, mixed>>}
     */
    private function classifyAcademicYears(array $rowsIn, Collection $referencedLabels, Organization $destination, int $schemaVersion = 0): array
    {
        // Num ficheiro ≤55 a designação identifica o ano: repetida, é ambígua e nenhuma das linhas a usa (M2).
        $ambiguousLabels = $schemaVersion < 56
            ? collect($rowsIn)->countBy('label')->filter(fn (int $count): bool => $count > 1)->keys()->all()
            : [];
        $lookups = $this->ulidLookups(AcademicYear::class, collect($rowsIn)->pluck('ulid'), $destination);
        $currentYears = AcademicYear::query()->where('organization_id', $destination->getKey())->get();
        // A identidade de um ano é (nível, instituição, designação), nunca só a designação: a escola e o
        // superior, ou duas instituições, podem ter o mesmo «2026/2027». Um ficheiro ≤55 diz o nível
        // (≥55) ou é escolar (≤54), e resolve-se pela designação DENTRO desse nível.
        $byIdentity = $currentYears->keyBy(fn (AcademicYear $year): string => $this->yearIdentity($year->education_level->value, $year->institution_key, $year->label));
        // A janela conta-se dentro de cada regime (escola e superior à parte).
        $withinRetention = RetentionByRegime::classify($this->retentionClassifier, $currentYears)->keyBy(fn (array $c): int => $c['year']->id);

        $rows = collect($rowsIn)->map(function (array $row) use ($lookups, $byIdentity, $withinRetention, $ambiguousLabels): array {
            if (in_array($row['label'], $ambiguousLabels, true)) {
                return ['ulid' => $row['ulid'], 'label' => $row['label'], 'classification' => 'invalid', 'level' => $row['education_level'] ?? 'school',
                    'reason' => $this->t('A designação «:label» repete-se neste ficheiro e não identifica um só ano letivo.', ['label' => $row['label']])];
            }

            $existing = $lookups['existing']->get($row['ulid']);
            $level = $row['education_level'] ?? 'school';
            $match = $existing ?? $byIdentity->get($this->yearIdentity($level, InstitutionKey::forYear(EducationLevel::from($level), $row['institution_name'] ?? null), $row['label']));
            $diverges = $match !== null && ($match->label !== $row['label'] || $match->starts_on->toDateString() !== $row['starts_on']
                || $match->ends_on->toDateString() !== $row['ends_on'] || $match->status->value !== $row['status']
                // O nível nunca diverge em silêncio (um ficheiro ≤54 é escolar); a instituição compara-se pela chave (B1).
                || $match->education_level->value !== $level
                || ((($row['education_level'] ?? null) !== null)
                    && $match->institution_key !== InstitutionKey::forYear(EducationLevel::from($level), $row['institution_name'] ?? null)));

            if ($existing !== null || ($lookups['elsewhere']->has($row['ulid']) && $match !== null)) {
                return ['ulid' => $row['ulid'], 'label' => $row['label'], 'classification' => $diverges ? 'conflict' : 'existing', 'level' => $level,
                    'reason' => $diverges ? $this->conflictReason() : null, 'existing_id' => $match->getKey(),
                    'within_retention' => $withinRetention->get($match->getKey())['within_retention'] ?? null];
            }

            if (! $lookups['elsewhere']->has($row['ulid']) && $match !== null) {
                return ['ulid' => $row['ulid'], 'label' => $row['label'], 'classification' => 'conflict', 'reason' => $this->conflictReason()];
            }

            $new = [
                'ulid' => $row['ulid'], 'label' => $row['label'], 'classification' => 'new', 'reason' => null, 'level' => $level,
                'starts_on' => $row['starts_on'], 'ends_on' => $row['ends_on'], 'status' => $row['status'],
                'country_code' => $row['country_code'], 'region_code' => $row['region_code'],
                'education_level' => $row['education_level'] ?? null, 'institution_name' => $row['institution_name'] ?? null,
            ];

            if ($lookups['elsewhere']->has($row['ulid'])) {
                $new['preserve_ulid'] = false;
            }

            return $new;
        });

        // Designações referidas e que o ficheiro não traz como ano: só podem ser anos da escola (um
        // ficheiro ≤54 não tinha outros) — resolvem-se dentro do nível escolar.
        foreach ($referencedLabels->diff($rows->pluck('label')) as $label) {
            $match = $byIdentity->get($this->yearIdentity('school', '', $label));
            $rows->push(['ulid' => $match?->ulid, 'label' => $label, 'classification' => $match !== null ? 'existing' : 'invalid',
                'reason' => $match === null ? $this->t('O ano letivo «:label» ainda não existe nesta organização.', ['label' => $label]) : null,
                'level' => 'school', 'existing_id' => $match?->getKey(), 'within_retention' => $match !== null ? ($withinRetention->get($match->getKey())['within_retention'] ?? null) : null]);
        }

        $all = $rows->values()->all();

        /** @var Collection<string, array<string, mixed>> $byLabel */
        $byLabel = collect();

        foreach ($all as $row) {
            // Por designação (ficheiros ≤55, onde é única) e pela referência estável (≥56).
            $byLabel[$row['label']] = $row;

            if (is_string($row['ulid'] ?? null)) {
                $byLabel['ulid:'.$row['ulid']] = $row;
            }
        }

        return ['rows' => $all, 'byLabel' => $byLabel];
    }

    private function yearIdentity(string $level, string $institutionKey, string $label): string
    {
        return $level."\0".$institutionKey."\0".$label;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rowsIn
     * @param  Collection<int, non-falsy-string>  $referencedNames
     * @param  Collection<int, non-falsy-string>|null  $referencedUlids  the subjects some row of the file uses by `subject_ulid`
     * @param  Collection<int, non-falsy-string>|null  $namesWithoutReference  the subject names of the rows that carry no `subject_ulid`
     * @return array{rows: array<int, array<string, mixed>>, byName: Collection<string, array<string, mixed>>}
     */
    private function classifySubjects(array $rowsIn, Collection $referencedNames, Organization $destination, ?Collection $referencedUlids = null, ?Collection $namesWithoutReference = null): array
    {
        $lookups = $this->ulidLookups(Subject::class, collect($rowsIn)->pluck('ulid'), $destination);
        $existingByCode = Subject::query()->where('organization_id', $destination->getKey())
            ->whereIn('code', collect($rowsIn)->pluck('code'))->get()->keyBy('code');
        $existingByName = Subject::query()->where('organization_id', $destination->getKey())
            ->whereIn('name', $referencedNames)->get()->groupBy('name');

        $usedUlids = array_flip(($referencedUlids ?? collect())->all());
        $usedNames = array_flip(($namesWithoutReference ?? $referencedNames)->all());
        $institutional = ! $destination->isPersonal();
        // Usada é a que alguma linha aponta pela referência estável, ou cujo nome uma linha sem referência traz.
        $isUnused = fn (array $row): bool => is_string($row['ulid'] ?? null) && ! isset($usedUlids[$row['ulid']]) && ! isset($usedNames[$row['name']]);

        $rows = collect($rowsIn)->map(function (array $row) use ($lookups, $existingByCode, $isUnused, $institutional): array {
            $existing = $lookups['existing']->get($row['ulid']);
            $match = $existing ?? $existingByCode->get($row['code']);
            $diverges = $match !== null && ($match->name !== $row['name'] || $match->code !== $row['code']);

            if ($existing !== null || ($lookups['elsewhere']->has($row['ulid']) && $match !== null)) {
                return ['ulid' => $row['ulid'], 'name' => $row['name'], 'classification' => $diverges ? 'conflict' : 'existing',
                    'reason' => $diverges ? $this->conflictReason() : null, 'existing_id' => $match->getKey()];
            }
            if (! $lookups['elsewhere']->has($row['ulid']) && $match !== null) {
                return ['ulid' => $row['ulid'], 'name' => $row['name'], 'classification' => 'conflict', 'reason' => $this->conflictReason()];
            }

            // Uma disciplina que nenhuma linha do ficheiro usa (uma conta pessoal leva-as todas, v62) não entra no
            // catálogo de uma instituição: as disciplinas da escola são da escola.
            if ($institutional && $isUnused($row)) {
                return ['ulid' => $row['ulid'], 'name' => $row['name'], 'classification' => 'unsupported',
                    'reason' => $this->t('Disciplina sem turma, perfil nem sequência neste ficheiro: não é criada no catálogo da instituição.')];
            }

            $new = ['ulid' => $row['ulid'], 'name' => $row['name'], 'classification' => 'new', 'reason' => null, 'code' => $row['code']];

            if ($lookups['elsewhere']->has($row['ulid'])) {
                $new['preserve_ulid'] = false;
            }

            return $new;
        });

        foreach ($referencedNames->diff($rows->pluck('name')) as $name) {
            $matches = $existingByName->get($name, collect());
            $match = $matches->count() === 1 ? $matches->first() : null;
            $rows->push(['ulid' => $match?->ulid, 'name' => $name, 'classification' => $match !== null ? 'existing' : 'invalid',
                'reason' => $match === null ? $this->t('A disciplina «:name» ainda não existe nesta organização.', ['name' => $name]) : null,
                'existing_id' => $match?->getKey()]);
        }

        $all = $rows->values()->all();

        /** @var Collection<string, array<string, mixed>> $byName */
        $byName = collect();

        foreach ($all as $row) {
            // Pelo nome, como sempre (a última): só o consulta uma linha sem referência estável.
            $byName[$row['name']] = $row;

            // Pela referência estável (v62), que nunca é ambígua.
            if (is_string($row['ulid'] ?? null)) {
                $byName['ulid:'.$row['ulid']] = $row;
            }
        }

        return ['rows' => $all, 'byName' => $byName];
    }

    /**
     * @param  array<int, array<string, mixed>>  $classesIn
     * @param  Collection<string, array<string, mixed>>  $academicYearsByLabel
     * @param  Collection<string, array<string, mixed>>  $subjectsByName
     * @param  Collection<string, array<string, mixed>>  $profileVersionsByUlid
     * @param  array<string, true>  $higherClassUlids  the file classes that carry a higher education regime
     * @return array<int, array<string, mixed>>
     */
    private function classifyClasses(array $classesIn, Organization $destination, User $actor, Collection $academicYearsByLabel, Collection $subjectsByName, Collection $profileVersionsByUlid, array $higherClassUlids = []): array
    {
        $ulids = collect($classesIn)->pluck('ulid');
        $existingByUlid = SchoolClass::query()->where('organization_id', $destination->getKey())->whereIn('ulid', $ulids)->get()->keyBy('ulid');
        $elsewhere = $this->ulidOrganizationsElsewhere(SchoolClass::class, $ulids, $destination->getKey());
        // O restauro respeita o papel na turma: quem lá está só a observar, quem a não leciona
        // (numa instituição, responsável incluído) e uma turma arquivada não recebem dados.
        $rolesByClass = DB::table('class_teachers')->where('user_id', $actor->getKey())->pluck('role', 'class_id')->all();
        $restrictToTeachers = WritableClasses::restrictsToTeachers($destination);
        $byBusinessKey = SchoolClass::query()->where('organization_id', $destination->getKey())->get()
            ->keyBy(fn (SchoolClass $class): string => "{$class->academic_year_id}:".($class->subject_id ?? 'null').":{$class->label}");

        return collect($classesIn)->map(function (array $row) use ($rolesByClass, $restrictToTeachers, $academicYearsByLabel, $higherClassUlids, $subjectsByName, $profileVersionsByUlid, $existingByUlid, $elsewhere, $byBusinessKey): array {
            $existing = $existingByUlid->get($row['ulid']);

            // O restauro respeita o papel na turma (product-direction §9.1 e §9.2).
            $refusal = function (?SchoolClass $class) use ($row, $rolesByClass, $restrictToTeachers): ?array {
                if ($class === null) {
                    return null;
                }

                $reason = WritableClasses::refusal($class, $rolesByClass[$class->getKey()] ?? null, $restrictToTeachers);

                return $reason === null ? null : [
                    'ulid' => $row['ulid'],
                    'label' => $row['label'],
                    'classification' => 'invalid',
                    'reason' => $reason,
                    // Where the class is here, so what would land in it through another way is refused too (WritableClasses).
                    'refused_class_id' => $class->getKey(),
                ];
            };

            if (($refused = $refusal($existing)) !== null) {
                return $refused;
            }

            $profileVersionUlid = $row['assessment_profile_version_ulid'] ?? null;
            $profileVersion = $profileVersionUlid !== null ? $profileVersionsByUlid->get($profileVersionUlid) : null;

            if ($existing !== null) {
                $changed = array_keys(array_filter([
                    $this->t('a designação') => $existing->label !== $row['label'],
                    $this->t('o estado') => $existing->status->value !== $row['status'],
                    $this->t('a indicação de turma de apoio') => $existing->is_support_class !== ($row['is_support_class'] ?? false),
                ]));

                if ($changed === []) {
                    return ['ulid' => $row['ulid'], 'label' => $row['label'], 'classification' => 'existing', 'reason' => null, 'existing_id' => $existing->getKey()];
                }

                // Issue #214: a mesma turma (o mesmo ulid nesta organização), alterada depois da
                // exportação. Ficam os dados atuais; serve de referência para o que faltar.
                return [
                    'ulid' => $row['ulid'],
                    'label' => $row['label'],
                    'classification' => 'conflict',
                    'history_anchor' => true,
                    'reason' => $this->t('Esta turma mudou desde a exportação (:fields). Mantêm-se os dados atuais da turma. Só é recuperada a informação que faltar na conta.', [
                        'fields' => implode(', ', $changed),
                    ]),
                    'existing_id' => $existing->getKey(),
                ];
            }

            $academicYear = YearReference::find($academicYearsByLabel, $row);
            $subject = SubjectReference::find($subjectsByName, $row);
            $academicYearResolvable = $academicYear !== null && in_array($academicYear['classification'], ['new', 'existing'], true);
            $subjectResolvable = ! SubjectReference::names($row) || ($subject !== null && in_array($subject['classification'], ['new', 'existing'], true));

            if (! $academicYearResolvable || ! $subjectResolvable) {
                return [
                    'ulid' => $row['ulid'],
                    'label' => $row['label'],
                    'classification' => 'invalid',
                    'reason' => ! $academicYearResolvable
                        ? $this->t('O ano letivo «:label» ainda não existe nesta organização.', ['label' => $row['academic_year']])
                        : (SubjectReference::refusal($row) ?? $this->t('A disciplina «:name» ainda não existe nesta organização.', ['name' => $row['subject']])),
                ];
            }

            // Uma turma com regime do superior nunca entra num ano da escola, nem o inverso fica por verificar à escrita.
            if (isset($higherClassUlids[$row['ulid']]) && ($academicYear['level'] ?? 'school') !== 'higher') {
                return ['ulid' => $row['ulid'], 'label' => $row['label'], 'classification' => 'invalid',
                    'reason' => $this->t('Esta unidade do Ensino Superior não pode ser restaurada num ano letivo da escola.')];
            }

            $academicYearId = $academicYear['existing_id'] ?? null;
            $subjectId = $subject['existing_id'] ?? null;
            $businessKeyConflict = $academicYearId !== null && (! SubjectReference::names($row) || $subjectId !== null)
                ? $byBusinessKey->get("{$academicYearId}:".($subjectId ?? 'null').":{$row['label']}")
                : null;

            if (($refused = $refusal($businessKeyConflict)) !== null) {
                return $refused;
            }

            if ($businessKeyConflict !== null) {
                if ($elsewhere->has($row['ulid'])) {
                    $diverges = $businessKeyConflict->label !== $row['label'] || $businessKeyConflict->status->value !== $row['status']
                        || $businessKeyConflict->is_support_class !== ($row['is_support_class'] ?? false);

                    return [
                        'ulid' => $row['ulid'], 'label' => $row['label'],
                        'classification' => $diverges ? 'conflict' : 'existing',
                        'reason' => $diverges ? $this->conflictReason() : null,
                        'existing_id' => $businessKeyConflict->getKey(),
                    ];
                }

                // Só a chave de negócio coincide: pode ser outra turma. Ambíguo — não se associa.
                return [
                    'ulid' => $row['ulid'],
                    'label' => $row['label'],
                    'classification' => 'conflict',
                    'reason' => $this->t('Já existe nesta conta outra turma com o mesmo ano letivo, disciplina e designação. Não é associada automaticamente: o que dela depende neste backup não é restaurado.'),
                ];
            }

            // A profile version that itself cannot be restored (invalid) is
            // not fatal to the class — a class without an assessment
            // profile is still a legitimate, common state in this app; the
            // teacher assigns one afterwards. Never inherited from a
            // profile version otherwise resolvable this same run.
            $profileVersionId = ($profileVersionUlid !== null && $profileVersion !== null && in_array($profileVersion['classification'], ['new', 'existing'], true))
                ? ($profileVersion['existing_id'] ?? null)
                : null;

            return [
                'ulid' => $row['ulid'],
                'label' => $row['label'],
                'classification' => 'new',
                'reason' => null,
                'preserve_ulid' => ! $elsewhere->has($row['ulid']),
                'academic_year_ulid' => $academicYear['ulid'],
                'academic_year_id' => $academicYearId,
                'subject_ulid' => $subject['ulid'] ?? null,
                'subject_id' => $subjectId,
                'is_support_class' => $row['is_support_class'] ?? false,
                'grade_level' => $row['grade_level'] ?? null,
                'archived_at' => $row['archived_at'] ?? null,
                'identity_tone' => $row['identity_tone'] ?? null,
                'status' => $row['status'],
                'assessment_profile_version_ulid' => $profileVersionId === null ? $profileVersionUlid : null,
                'assessment_profile_version_id' => $profileVersionId,
            ];
        })->values()->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $studentsIn
     * @return array<int, array<string, mixed>>
     */
    private function classifyStudents(array $studentsIn, Organization $destination): array
    {
        $ulids = collect($studentsIn)->pluck('ulid');
        $existingByUlid = Student::query()->where('organization_id', $destination->getKey())->whereIn('ulid', $ulids)->with('identity')->get()->keyBy('ulid');
        $elsewhere = $this->ulidOrganizationsElsewhere(Student::class, $ulids, $destination->getKey());
        // Um registo que entretanto foi unido a outro (MergeStudents): o ulid absorvido encontra o aluno
        // que ficou, e não se recria. Os dados do ficheiro podem diferir (outro nome): não é um conflito.
        $absorbedInto = AbsorbedStudents::idsByUlid((int) $destination->getKey(), $ulids)->reject(fn (int $id, string $ulid): bool => $existingByUlid->has($ulid));

        $codes = collect($studentsIn)->pluck('pseudonym_code');
        $existingByCode = Student::query()->where('organization_id', $destination->getKey())->whereIn('pseudonym_code', $codes)->with('identity')->get()->keyBy('pseudonym_code');

        return collect($studentsIn)->map(function (array $row) use ($existingByUlid, $existingByCode, $elsewhere, $absorbedInto): array {
            $existing = $existingByUlid->get($row['ulid']);

            if ($existing === null && $absorbedInto->has($row['ulid'])) {
                return [
                    'ulid' => $row['ulid'],
                    'pseudonym_code' => $row['pseudonym_code'],
                    'classification' => 'existing',
                    'reason' => null,
                    'existing_id' => $absorbedInto->get($row['ulid']),
                    'absorbed' => true,
                ];
            }

            if ($existing !== null) {
                $changed = array_keys(array_filter([
                    $this->t('o código') => $existing->pseudonym_code !== $row['pseudonym_code'],
                    $this->t('o nome') => $existing->identity?->display_name !== $row['display_name'],
                ]));

                if ($changed === []) {
                    return ['ulid' => $row['ulid'], 'pseudonym_code' => $row['pseudonym_code'], 'classification' => 'existing', 'reason' => null, 'existing_id' => $existing->getKey()];
                }

                // Issue #214: o mesmo aluno (o mesmo ulid nesta organização), alterado depois da
                // exportação. Ficam os dados atuais. A linha identifica-se só pelo código: nem o
                // nome atual nem o do ficheiro — uma identidade apagada na conta não reaparece na
                // pré-visualização por via do backup.
                return [
                    'ulid' => $row['ulid'],
                    'pseudonym_code' => $row['pseudonym_code'],
                    'classification' => 'conflict',
                    'history_anchor' => true,
                    'reason' => $this->t('Os dados deste aluno mudaram desde a exportação (:fields). Mantêm-se os dados atuais do aluno. Só é recuperada a informação que faltar na conta.', [
                        'fields' => implode(', ', $changed),
                    ]),
                    'existing_id' => $existing->getKey(),
                ];
            }

            $codeConflict = $existingByCode->get($row['pseudonym_code']);

            if ($codeConflict !== null) {
                if ($elsewhere->has($row['ulid'])) {
                    $diverges = $codeConflict->pseudonym_code !== $row['pseudonym_code']
                        || $codeConflict->identity?->display_name !== $row['display_name'];

                    return [
                        'ulid' => $row['ulid'], 'pseudonym_code' => $row['pseudonym_code'],
                        'classification' => $diverges ? 'conflict' : 'existing',
                        'reason' => $diverges ? $this->conflictReason() : null,
                        'existing_id' => $codeConflict->getKey(),
                    ];
                }

                // Só o código coincide: pode ser outro aluno. Ambíguo — não se associa.
                return [
                    'ulid' => $row['ulid'],
                    'pseudonym_code' => $row['pseudonym_code'],
                    'classification' => 'conflict',
                    'reason' => $this->t('Já existe nesta conta outro aluno com o mesmo código. Não é associado automaticamente: o que dele depende neste backup não é restaurado.'),
                ];
            }

            return [
                'ulid' => $row['ulid'],
                'pseudonym_code' => $row['pseudonym_code'],
                'classification' => 'new',
                'reason' => null,
                'preserve_ulid' => ! $elsewhere->has($row['ulid']),
                'display_name' => $row['display_name'],
                'school_number' => $row['school_number'] ?? null,
            ]
                // Schema v62 — only when the file says it: a file ≤61 plans exactly as before.
                + (array_key_exists('birth_date', $row) ? ['birth_date' => $row['birth_date']] : []);
        })->values()->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $enrollmentsIn
     * @param  Collection<string, array<string, mixed>>  $classesByUlid
     * @param  Collection<string, array<string, mixed>>  $studentsByUlid
     * @param  array<int, array<string, mixed>>  $studentsIn  the file's own students: the name an anchor row is shown by comes from the backup, never from the destination
     * @return array<int, array<string, mixed>>
     */
    private function classifyEnrollments(array $enrollmentsIn, Organization $destination, Collection $classesByUlid, Collection $studentsByUlid, array $studentsIn = []): array
    {
        $studentNames = collect($studentsIn)->pluck('display_name', 'ulid');

        // Same identity, another STATE (issue #189): the current state stays — nobody is
        // re-enrolled or reactivated by a restore — and the enrolment serves as the reference
        // for the history the account is missing. Every state, in either direction: what makes
        // it the same enrolment is its identity, and what a restore may never do is move it.
        $stateChanged = function (array $row, Enrollment $current) use ($classesByUlid, $studentNames): array {
            $fromBackup = EnrollmentStatus::tryFrom((string) $row['status']);
            // The file's name, and only while the account still holds an identity for that
            // student: an identity erased in the account never reappears through the backup.
            $name = $current->student()->whereHas('identity')->exists() ? $studentNames->get($row['student_ulid'] ?? '') : null;
            $label = collect([$name, $classesByUlid->get($row['class_ulid'] ?? '')['label'] ?? null])
                ->filter(fn (mixed $part): bool => is_string($part) && $part !== '')->implode(' — ');

            return array_filter([
                'ulid' => $row['ulid'],
                'label' => $label !== '' ? $label : null,
                'classification' => 'conflict',
                'history_anchor' => true,
                'backup_status' => $row['status'],
                'current_status' => $current->status->value,
                'reason' => $this->t('O estado desta inscrição mudou desde a exportação (no backup: «:backup»; na conta: «:current»). Mantém-se o estado atual: o aluno não é reinscrito nem reativado. Só é recuperada a informação histórica que faltar na conta.', [
                    'backup' => $fromBackup?->label() ?? (string) $row['status'],
                    'current' => $current->status->label(),
                ]),
                'existing_id' => $current->getKey(),
            ], fn (mixed $value): bool => $value !== null);
        };

        $ulids = collect($enrollmentsIn)->pluck('ulid');
        $existingByUlid = Enrollment::query()->where('organization_id', $destination->getKey())->whereIn('ulid', $ulids)->get()->keyBy('ulid');
        $elsewhere = $this->ulidOrganizationsElsewhere(Enrollment::class, $ulids, $destination->getKey());
        $classIds = $classesByUlid->pluck('existing_id')->filter();
        $byBusinessKey = $classIds->isEmpty() ? collect() : Enrollment::query()->where('organization_id', $destination->getKey())->whereIn('class_id', $classIds)->get()
            ->keyBy(fn (Enrollment $enrollment): string => "{$enrollment->class_id}:{$enrollment->student_id}:".$enrollment->enrolled_on->toDateString());

        return collect($enrollmentsIn)->map(function (array $row) use ($existingByUlid, $classesByUlid, $studentsByUlid, $elsewhere, $byBusinessKey, $stateChanged): array {
            $existing = $existingByUlid->get($row['ulid']);

            if ($existing !== null) {
                if ($existing->status->value !== $row['status']) {
                    return $stateChanged($row, $existing);
                }

                return ['ulid' => $row['ulid'], 'classification' => 'existing', 'reason' => null, 'existing_id' => $existing->getKey()];
            }

            $class = $classesByUlid->get($row['class_ulid']);
            $student = $studentsByUlid->get($row['student_ulid']);
            $classResolvable = $class !== null && in_array($class['classification'], ['new', 'existing'], true);
            $studentResolvable = $student !== null && in_array($student['classification'], ['new', 'existing'], true);

            if (! $classResolvable || ! $studentResolvable) {
                return [
                    'ulid' => $row['ulid'],
                    'classification' => 'invalid',
                    'reason' => $this->t('A turma ou o aluno desta inscrição não podem ser restaurados.'),
                ];
            }

            if ($row['enrolled_on'] === null) {
                return [
                    'ulid' => $row['ulid'],
                    'classification' => 'unsupported',
                    'reason' => $this->t('Este backup não inclui a data de inscrição — não é possível criar esta inscrição nesta versão.'),
                ];
            }

            // UM ALUNO QUE ENTRETANTO SE UNIU A OUTRO (MergeStudents) e cuja inscrição nesta turma saiu
            // por estar vazia: a que ficou é a dele. Recriá-la deixava-o duas vezes na mesma turma.
            if (($student['absorbed'] ?? false) === true && $class['classification'] === 'existing') {
                $same = $byBusinessKey->get("{$class['existing_id']}:{$student['existing_id']}:{$row['enrolled_on']}")
                    ?? ($row['status'] === EnrollmentStatus::Active->value
                        ? $byBusinessKey->first(fn (Enrollment $enrollment): bool => (int) $enrollment->class_id === (int) $class['existing_id']
                            && (int) $enrollment->student_id === (int) $student['existing_id']
                            && $enrollment->status === EnrollmentStatus::Active)
                        : null);

                if ($same !== null) {
                    return $same->status->value !== $row['status']
                        ? $stateChanged($row, $same)
                        : ['ulid' => $row['ulid'], 'classification' => 'existing', 'reason' => null, 'existing_id' => $same->getKey()];
                }
            }

            if ($elsewhere->has($row['ulid']) && $class['classification'] === 'existing' && $student['classification'] === 'existing') {
                $businessKeyMatch = $byBusinessKey->get("{$class['existing_id']}:{$student['existing_id']}:{$row['enrolled_on']}");

                if ($businessKeyMatch !== null) {
                    if ($businessKeyMatch->status->value !== $row['status']) {
                        return $stateChanged($row, $businessKeyMatch);
                    }

                    return ['ulid' => $row['ulid'], 'classification' => 'existing', 'reason' => null, 'existing_id' => $businessKeyMatch->getKey()];
                }
            }

            return [
                'ulid' => $row['ulid'],
                'classification' => 'new',
                'reason' => null,
                'preserve_ulid' => ! $elsewhere->has($row['ulid']),
                'class_ulid' => $row['class_ulid'],
                'student_ulid' => $row['student_ulid'],
                'status' => $row['status'],
                'status_reason' => $row['status_reason'] ?? null,
                'enrolled_on' => $row['enrolled_on'],
                'left_on' => $row['left_on'],
                'class_number' => $row['class_number'],
            ];
        })->values()->all();
    }

    /**
     * The class of each consolidation moment the file carries, by moment ulid (M5):
     * a report restored onto a moment of another class is left without a base.
     *
     * @return array<string, string>
     */
    private function momentClassUlids(mixed $momentRows): array
    {
        $classUlids = [];

        foreach (is_array($momentRows) ? $momentRows : [] as $row) {
            if (is_array($row) && is_string($row['ulid'] ?? null) && is_string($row['class_ulid'] ?? null)) {
                $classUlids[$row['ulid']] = $row['class_ulid'];
            }
        }

        return $classUlids;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows  the notebook plan rows
     * @param  array<int, array<string, mixed>>  $canonical  the file's notebook entries
     * @param  array<string, true>  $unitClassUlids
     * @return array<int, array<string, mixed>>
     */
    private function noticeNotebookEntriesInUnits(array $rows, array $canonical, array $unitClassUlids): array
    {
        if ($unitClassUlids === []) {
            return $rows;
        }

        $unitContextUlids = [];
        foreach ($canonical as $entry) {
            if (($entry['context'] ?? null) === StudentNotebookContext::SchoolClass->value && isset($unitClassUlids[(string) ($entry['class_ulid'] ?? '')])) {
                $unitContextUlids[(string) ($entry['ulid'] ?? '')] = true;
            }
        }

        return array_map(fn (array $row): array => ($row['classification'] ?? null) === 'new' && isset($unitContextUlids[(string) $row['ulid']])
            ? $row + ['notice' => $this->t('Este registo da caderneta pedagógica está ligado a uma unidade curricular do Ensino Superior: é restaurado, mas sem essa ligação (fica como registo geral do aluno).')]
            : $row, $rows);
    }
}
