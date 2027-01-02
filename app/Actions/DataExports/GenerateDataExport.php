<?php

namespace App\Actions\DataExports;

use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\Accompaniment;
use App\Models\AssessmentAdaptationException;
use App\Models\AssessmentMoment;
use App\Models\AssessmentProfile;
use App\Models\AssessmentProfileVersion;
use App\Models\AuditEvent;
use App\Models\CancelledLessonOccurrence;
use App\Models\ClassGroup;
use App\Models\ClassGroupMembership;
use App\Models\Classification;
use App\Models\ClassificationScope;
use App\Models\ClassNotebookEntry;
use App\Models\DataExport;
use App\Models\DiaryTag;
use App\Models\Domain;
use App\Models\EducationLevel;
use App\Models\Enrollment;
use App\Models\EvaluationSheetExport;
use App\Models\EvidenceRecord;
use App\Models\EvidenceRecordConsequence;
use App\Models\EvidenceRecordMaterial;
use App\Models\Instrument;
use App\Models\InstrumentGroup;
use App\Models\InstrumentItem;
use App\Models\InstrumentStudentComment;
use App\Models\InstrumentType;
use App\Models\InterimAssessment;
use App\Models\Intervention;
use App\Models\InterventionReadingAnchor;
use App\Models\InterventionReview;
use App\Models\InterventionSupportMeasure;
use App\Models\ItemDomainAllocation;
use App\Models\Lesson;
use App\Models\LessonAttendance;
use App\Models\LessonOutcomeRectification;
use App\Models\LessonPlan;
use App\Models\LessonReminder;
use App\Models\LessonSummary;
use App\Models\Organization;
use App\Models\ProfileVersionDomain;
use App\Models\ProfileVersionPeriod;
use App\Models\RecordMaterialPreference;
use App\Models\RecurringLessonSlot;
use App\Models\Report;
use App\Models\ReportStatus;
use App\Models\ResultsAnalysisNote;
use App\Models\Scale;
use App\Models\ScaleLevel;
use App\Models\SchoolClass;
use App\Models\SelfAssessment;
use App\Models\SelfAssessmentQuestion;
use App\Models\SelfAssessmentResponse;
use App\Models\SelfAssessmentTemplate;
use App\Models\Student;
use App\Models\StudentItemScore;
use App\Models\Subject;
use App\Models\TeacherAbsenceReason;
use App\Models\TeachingLevels;
use App\Models\TimetableActivity;
use App\Models\TimetableActivityParticipant;
use App\Models\TimetableActivitySession;
use App\Models\TimetableActivitySessionParticipant;
use App\Models\User;
use App\Services\Assessment\BuildResultsProgression;
use App\Services\Assessment\ScaleProposalResolver;
use App\Services\Audit\AuditLog;
use App\Services\Classes\ClassIdentityTones;
use App\Services\Evidence\Followup\RecordFollowupExport;
use App\Services\HigherEducation\Export\HigherEducationXlsxWriter;
use App\Services\HigherEducation\HigherEducationUnitView;
use App\Services\Import\Backup\ReadBackupUpload;
use App\Services\Lessons\LessonPreparationContext;
use App\Services\Reporting\Export\PdfRenderer;
use App\Services\Reporting\Export\ReportDocumentBuilder;
use App\Services\Timetable\ActivitySessionsXlsxWriter;
use App\Support\Assessment\DecisionScale;
use App\Support\Audit\PlatformAuthorship;
use App\Support\Backup\BackupImages;
use App\Support\ExperimentalAreas\ExperimentalAreaRecords;
use App\Support\Import\Backup\BackupSchemaCompatibility;
use App\Support\Lessons\LessonOutcomeDetails;
use App\Support\Retention\RetentionPolicy;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Builds a "my data" export ZIP (Fatia 4, §20-24) — synchronously, because
 * nothing in this app is queued yet and one teacher's own classes are a
 * small, bounded dataset (never "the whole organization's pedagogical data,"
 * even for the owner — see `addInstitutionalExtras()` below).
 *
 * Two files, two audiences (a manual-validation finding: the original
 * CSV-per-entity ZIP was technically correct but unreadable in Excel):
 *
 * - `Exportacao-Lapispro.xlsx` — for the teacher. Human names, not ids; the
 *   exact terminology the rest of the product already uses (Média
 *   Ponderada, Elementos de Avaliação, Estratégias e Medidas, …); one
 *   workbook, one sheet per domain, formatted to open cleanly.
 * - `backup-lapis.json` — for the platform. Stable ids and relations, built
 *   for a future import/restore, never meant to be read directly.
 *
 * Content is driven entirely by the SAME access `class_teachers` already
 * grants this user (§23, "only my classes") — an institutional owner gets
 * nothing extra pedagogically, only the governance-level rows their role
 * already lets them see (team roster, permitted audit events, identity).
 *
 * Figures that are computed rather than stored (Média Ponderada, Média
 * Ponderada Acumulada, the scale Proposta) are read from the SAME services
 * the product's own screens use — `BuildResultsProgression`,
 * `ScaleProposalResolver`, `DecisionScale` — never re-derived here. Each is
 * called ONCE PER CLASS, not per student/row, to avoid N+1.
 *
 * @phpstan-type ClassProgression array{periods: list<array<string, mixed>>, domains: list<array{id: int, name: string}>, students: list<array<string, mixed>>, context: array{class_id: int, cutoff: string|null}}
 * @phpstan-type BackupRefs array{classesById: Collection<int, SchoolClass>, academicPeriodsById: Collection<int, AcademicPeriod>, domainsById: Collection<int, Domain>, scalesById: Collection<int, Scale>, scaleLevelIndex: array<int, array{scale: Scale, level: ScaleLevel}>, profilesById: Collection<int, AssessmentProfile>, profileVersionsById: Collection<int, AssessmentProfileVersion>, instrumentTypesById: Collection<int, InstrumentType>, instrumentGroupsById: Collection<int, InstrumentGroup>, instrumentsById: Collection<int, Instrument>, selfAssessmentTemplatesById: Collection<int, SelfAssessmentTemplate>, selfAssessmentQuestionsById: Collection<int, SelfAssessmentQuestion>, selfAssessmentsById: Collection<int, SelfAssessment>, classificationsById: Collection<int, Classification>, interventionsById: Collection<int, Intervention>, reportsById: Collection<int, Report>, authorsById: Collection<int, User>, classGroupsById: Collection<int, ClassGroup>, recurringLessonSlotsById: Collection<int, RecurringLessonSlot>, lessonsById: Collection<int, Lesson>}
 */
class GenerateDataExport
{
    /**
     * Alunos (por id) cuja identificação o exportador ainda pode ler: viaja nos
     * apoios e nas sessões (schema v34). Preenchido em cada exportação.
     *
     * @var array<int, int>
     */
    protected array $readableSupportStudents = [];

    public function __construct(
        protected AuditLog $audit,
        protected RetentionPolicy $retentionPolicy,
        protected BuildResultsProgression $progression,
        protected ScaleProposalResolver $proposals,
        protected ReportDocumentBuilder $reportBuilder,
        protected PdfRenderer $pdfRenderer,
        protected RecordFollowupExport $followupExport,
    ) {}

    /**
     * @param  (callable(string): string)|null  $seal  turns the plain ZIP (relative path) into the file
     *                                                 to hand out (relative path) BEFORE the export is
     *                                                 ready — a protected copy is never downloadable in
     *                                                 the clear, not even for a moment
     */
    public function generate(Organization $organization, User $user, ?callable $seal = null, bool $includeImages = false): DataExport
    {

        $this->audit->record(
            'data_export.requested',
            $organization,
            summary: "{$user->name} pediu uma exportação dos seus dados.",
        );

        $export = DataExport::create([
            'requested_by' => $user->getKey(),
            'status' => 'failed',
        ]);

        try {
            $token = (string) Str::uuid();
            $relativePath = "data-exports/{$token}/export.zip";
            $absolutePath = Storage::disk('local')->path($relativePath);

            Storage::disk('local')->makeDirectory("data-exports/{$token}");

            [$sheetsOmitted, $images] = $this->buildZip($absolutePath, $organization, $user, $includeImages);

            if ($seal !== null) {
                $relativePath = $seal($relativePath);
                $absolutePath = Storage::disk('local')->path($relativePath);
            }

            $export->update([
                'status' => 'ready',
                'evaluation_sheets_omitted' => $sheetsOmitted,
                'encrypted' => $seal !== null,
                'disk_path' => $relativePath,
                'byte_size' => filesize($absolutePath) ?: null,
                'failed_reason' => null,
                'expires_at' => Carbon::now()->addHours($this->retentionPolicy->dataExportAvailabilityHours()),
            ]);

            $this->audit->record(
                'data_export.generated',
                $organization,
                summary: "Exportação de dados de {$user->name} gerada.",
                // Whether photos of students left in the file, and how many — never which.
                properties: $images === null ? [] : ['images' => $images],
            );
        } catch (Throwable $exception) {
            $export->update(['status' => 'failed', 'failed_reason' => substr($exception->getMessage(), 0, 255)]);

            // Nothing of a failed export stays on the disk: not the plain ZIP, not a half-sealed one.
            if (isset($token)) {
                Storage::disk('local')->deleteDirectory("data-exports/{$token}");
            }

            throw $exception;
        }

        return $export->fresh();
    }

    /**
     * @return array{0: bool, 1: array{photos: int, logo: bool, omitted: int}|null} whether the saved Pautas and the moments were left out (size), and what the file carries of the optional images
     */
    protected function buildZip(string $absolutePath, Organization $organization, User $user, bool $includeImages = false): array
    {
        $classes = SchoolClass::query()
            ->whereHas('teachers', fn ($query) => $query->whereKey($user->getKey()))
            ->with(['subject', 'academicYear', 'teachers', 'profileVersion.scale.levels'])
            ->get();
        $classIds = $classes->pluck('id');

        // NOT routed through ClassCohort::for(): this is a GDPR/data-access
        // export, and one that silently dropped a student because he does
        // not currently attend one of his subjects would be wrong — every
        // enrolment he ever had belongs in his own export, regardless of
        // frequência.
        $enrollments = Enrollment::query()->whereIn('class_id', $classIds)->with('student.identity')->get();
        $students = $enrollments->pluck('student')->filter()->unique('id')->values();

        $instruments = Instrument::query()->whereIn('class_id', $classIds)->with('type')->get();

        // Schema v13 — the teacher's own observations for an instrument's
        // Resultados tab. Scoped by the SAME instruments already loaded
        // above (§83 data minimization: same classes, `class_teachers`
        // already granted). Empty notes carry no fact worth exporting —
        // filtered in PHP too, not just by the query, in case the column
        // ever holds whitespace-only content.
        $resultsAnalysisNotes = ResultsAnalysisNote::query()
            ->where('context_kind', 'instrument')
            ->whereIn('instrument_id', $instruments->pluck('id'))
            ->whereNotNull('body')
            ->where('body', '!=', '')
            ->get()
            ->filter(fn (ResultsAnalysisNote $note): bool => trim((string) $note->body) !== '')
            ->values();

        // Schema v23 — the teacher's private comments on a student in an
        // element of assessment. Same scope as the notes above (the classes
        // already granted); an empty body is never stored, so there is nothing
        // to filter. Text about a child: it travels in the technical backup and
        // in its own readable sheet, never anywhere else.
        $instrumentStudentComments = InstrumentStudentComment::query()
            ->whereIn('instrument_id', $instruments->pluck('id'))
            ->with(['enrollment.student.identity'])
            ->orderBy('id')
            ->get();

        // Schema v51 (EE06) — what did not go as planned with an adaptation, in an element of
        // those classes; only when the measure travels in this same file: one of those classes,
        // or one of the exporter's own accompaniments. Never a deleted measure.
        $adaptationExceptions = AssessmentAdaptationException::query()
            ->whereIn('instrument_id', $instruments->pluck('id'))
            ->whereHas('intervention', fn ($measure) => $measure->where(fn ($travels) => $travels
                ->whereIn('class_id', $classes->pluck('id'))
                ->orWhereHas('accompaniment', fn ($anchor) => $anchor->where('user_id', $user->getKey()))))
            ->with(['instrument:id,ulid', 'enrollment:id,ulid', 'intervention:id,ulid'])
            ->orderBy('id')
            ->get();

        // Schema v14 — the teacher's OWN class notebook, and only theirs. The
        // notebook is private to its author (ClassNotebookEntryPolicy), so the
        // scope is `author_id = quem exporta` AND the classes this user
        // teaches: a co-teacher, the organization owner or another
        // organization never obtain someone else's notebook through an
        // export. The default SoftDeletes scope stays on — an entry the
        // teacher deleted is a decision, not a fact worth carrying away.
        $classNotebookEntries = ClassNotebookEntry::query()
            ->whereIn('class_id', $classIds)
            ->where('author_id', $user->getKey())
            ->orderBy('id')
            ->get();

        // Schema v17 — the teacher's OWN non-teaching activities (DT, apoio,
        // reuniões). Personal timetable configuration: only those of the
        // account that exports, never a colleague's, whatever the role. They
        // reference a class only as information, so they are NOT scoped by
        // `$classIds` — an activity without a class (or whose class this
        // export does not carry) is still the teacher's own timetable.
        $timetableActivities = TimetableActivity::query()
            ->where('user_id', $user->getKey())
            ->with('participants.student.identity')
            ->orderBy('id')
            ->get();

        // Schema v19 — the per-session records of THOSE activities (the
        // sumário of each apoio, reunião, clube…), again only the exporter's
        // own and never scoped by class: a session whose class this export does
        // not carry, or whose activity no longer exists, is still the
        // teacher's own text. Only sessions with records (text or a state): an
        // untouched occurrence is not a fact worth carrying away.
        $timetableActivitySessions = TimetableActivitySession::query()
            ->where('user_id', $user->getKey())
            ->withRecords()
            ->with(['schoolClass', 'activity', 'participants.student.identity', 'interventions:id,ulid', 'rescheduledFrom:id,ulid', 'tags:id,ulid,code,user_id'])
            ->orderBy('occurs_on')
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get();

        // Schema v34 (E13, incremento D) — a student of a support (or of one of its
        // sessions) travels with the identification the exporter chose ONLY while the
        // exporter may still read it: the student is in one of their classes, or they
        // accompany them today. Otherwise the pseudonym alone (D8, minimisation).
        $this->readableSupportStudents = $students->pluck('id')->flip()->all()
            + Accompaniment::query()->current()->where('user_id', $user->getKey())->pluck('student_id')->flip()->all();

        // Schema v33 (E13) — the exporter's OWN accompaniments, and only theirs: a
        // colleague's, or the ones an institution's head assigned to somebody else,
        // never travel in this file, whatever the exporter's role. The students
        // reached ONLY through them (no class of the exporter) travel inside the
        // row, with the identification as their author chose it — see
        // accompanimentRows().
        $accompanimentRows = $this->accompanimentRows(
            Accompaniment::query()->where('user_id', $user->getKey())
                // Schema v35 (E13, incremento F): the measures anchored on the student in
                // each of the exporter's accompaniments travel inside its row.
                ->with(['student.identity', 'measures' => fn ($query) => $query->orderBy('id'), 'measures.supportMeasures', 'measures.subjects:id,ulid', 'measures.reviews', 'measures.creator:id,email'])
                ->orderBy('id')->get(),
            $students,
            $user,
        );

        // Schema v36 (E13, EE10) — the exporter's own individual goals, with the
        // observations and reviews they recorded (StudentGoalBackupRows).
        $studentGoalRows = app(StudentGoalBackupRows::class)->for($user);

        // Schema v55/v56 (ensino superior) — regimes, provas, classificações, melhorias e
        // tentativas de exame das turmas do exportador. SEMPRE, haja ou não a capacidade
        // `higher_education`: revogá-la fecha a área, os dados ficam e a cópia leva-os.
        $higherEducationRows = app(HigherEducationBackupRows::class)->for($classes, $enrollments);

        // Schema v37 (E13, contributo 1, decisão 4) — the exporter's own diary tags and their
        // favourites/hidden marks on the system set (DiaryTagBackupRows).
        $diaryTagRows = app(DiaryTagBackupRows::class)->for($user);

        // Schema v38 (E13, contributo 1, decisão 1) — the exporter's own FINALIZED evaluation
        // syntheses, frozen document and hash (AccompanimentSynthesisBackupRows).
        $synthesisRows = app(AccompanimentSynthesisBackupRows::class)->for($user);

        // Schema v39 (E13, contributo 1, decisão 5) — the pedagogical profiles of the students this
        // file carries, only the parts the exporter wrote last (PedagogicalProfileBackupRows).
        $pedagogicalProfileRows = app(PedagogicalProfileBackupRows::class)->for($user, $students);

        // Schema v41 (§10.22) — the exporter's OWN live entries of the students' pedagogical
        // notebook, for the students this file carries (StudentNotebookBackupRows).
        $studentNotebookRows = app(StudentNotebookBackupRows::class)->for($user, $students, $classes);
        // Schema v42 (E14) — the exporter's own EXTERNAL collaboration requests (prepared in a
        // personal account), with their events (CollaborationRequestBackupRows).
        $collaborationRequestRows = app(CollaborationRequestBackupRows::class)->for($user);
        // Schema v47 — the direct requests between personal accounts the exporter took part in
        // (read-only record; never restored: the other party is not in the file).
        $directCollaborationRows = app(DirectCollaborationBackupRows::class)->for($user);

        // Schema v43 (E13, EE17) — the exporter's own resources and strategies, and their
        // references in the exporter's goals and sessions (PedagogicalResourceBackupRows).
        $resourceRows = app(PedagogicalResourceBackupRows::class)->for($user);

        // Schema v61 (P8.2) — the exporter's own descriptors (DescriptorBackupRows).
        $descriptorRows = app(DescriptorBackupRows::class)->for($user);

        // Schema v62 — what the file used to leave out without a written reason: the characterisations
        // (student and class), the decisions per domain, the windows of non-attendance, the external
        // results, the exporter's calendar events and lesson sequences, and the «different students» marks
        // (CompletenessBackupRows). The references they need join the collections below.
        $completeness = app(CompletenessBackupRows::class)->for($user, $classes, $enrollments, $students);

        // Schema v57 — the materials of each record travel inside its row.
        $evidenceRecords = EvidenceRecord::query()->whereIn('class_id', $classIds)->with(['enrollment.student', 'materials'])->get();

        // Schema v57 — «Advertência (G2) associada aos factos»: the links between two records that
        // both travel here and are both alive (EvidenceRecordConsequence::live). Only ids and the
        // author — the file says them by ulid.
        $recordUlids = $evidenceRecords->pluck('ulid', 'id');
        $consequenceLinks = array_values(EvidenceRecordConsequence::query()
            ->live()
            ->whereIn('consequence_record_id', EvidenceRecord::query()->whereIn('class_id', $classIds)->select('id'))
            ->whereIn('fact_record_id', EvidenceRecord::query()->whereIn('class_id', $classIds)->select('id'))
            ->orderBy('id')
            ->get()
            ->filter(fn (EvidenceRecordConsequence $link): bool => $recordUlids->has($link->consequence_record_id) && $recordUlids->has($link->fact_record_id))
            ->map(fn (EvidenceRecordConsequence $link): array => [
                'consequence_ulid' => (string) $recordUlids->get($link->consequence_record_id),
                'fact_ulid' => (string) $recordUlids->get($link->fact_record_id),
                'created_by' => (int) $link->created_by,
            ])
            ->all());

        // Schema v57 — the exporter's own customisation of the materials catalogue, in this
        // organization (the global scope): which ones they hid, their order, the ones they added.
        $materialPreferenceRows = array_values(RecordMaterialPreference::query()
            ->where('user_id', $user->getKey())
            ->orderBy('id')
            ->get()
            ->map(fn (RecordMaterialPreference $preference): array => [
                'material_key' => $preference->material_key,
                'label' => $preference->label,
                'hidden' => $preference->hidden,
                'position' => $preference->position,
            ])
            ->all());

        // Schema v15 — the follow-up cases of these same classes and every
        // «Registado no Inovar» declaration, undone ones included.
        $followupCases = $this->followupExport->cases($classIds);
        $classifications = Classification::query()
            ->whereHas('enrollment', fn ($query) => $query->whereIn('class_id', $classIds))
            ->with(['enrollment.student', 'academicPeriod', 'proposedScaleLevel', 'finalScaleLevel'])
            // In creation order, so a chain of rectifications is written oldest
            // first: the restore does not depend on it, and a file anyone reads
            // is easier to follow when it does.
            ->orderBy('id')
            ->get();
        $selfAssessments = SelfAssessment::query()
            ->whereHas('enrollment', fn ($query) => $query->whereIn('class_id', $classIds))
            ->with(['enrollment.student'])
            ->get();
        // In creation order: the restore recreates them in the order listed, and
        // the order is part of what says which round of a class came first.
        $selfAssessmentTemplates = SelfAssessmentTemplate::query()
            ->whereIn('id', $selfAssessments->pluck('self_assessment_template_id')->unique())
            ->orderBy('id')
            ->get()
            ->keyBy('id');
        $interventions = Intervention::query()->whereIn('class_id', $classIds)->with(['participants', 'supportMeasures', 'readingAnchor'])->get();
        $interventionReviews = InterventionReview::query()->whereIn('intervention_id', $interventions->pluck('id'))->get();
        // Os relatórios das turmas do exportador: os seus (rascunhos incluídos) e, de outros
        // autores, só os finalizados — o rascunho de outra pessoa é privado (ReportPolicy) e
        // não viaja nem como linha da folha «Relatórios».
        $reports = Report::query()
            ->whereIn('class_id', $classIds)
            ->where(fn ($query) => $query
                ->where('created_by', $user->getKey())
                ->orWhere('status', ReportStatus::Finalized->value))
            ->with(['enrollment.student', 'assessmentMoment:id,ulid'])
            ->get();
        $itemScores = StudentItemScore::query()
            ->whereIn('instrument_id', $instruments->pluck('id'))
            ->with(['item', 'enrollment.student'])
            ->get();

        // Fatia 6.1 — the pedagogical structure and facts a restore needs to
        // reproduce the same RESULTS via the canonical services (never a
        // second copy of the results themselves). Loaded here, once, from
        // exactly what the teacher's own classes reference — never the whole
        // organization's configuration (§83 data minimization).
        // Schema v25 (E08) — the saved Pautas and the consolidation moments of these
        // same classes: the whole history of the Pauta, not only what a moment points at
        // (a Pauta kept before the moments existed is part of it). Both are immutable
        // documents with a hash; the file travels with neither (the Excel of an export
        // is not part of the backup).
        $evaluationSheetExports = EvaluationSheetExport::query()->whereIn('class_id', $classIds)->orderBy('id')->get();
        $assessmentMoments = AssessmentMoment::query()->whereIn('class_id', $classIds)->orderBy('id')->get();

        $profileVersionIds = $classes->pluck('assessment_profile_version_id')
            ->merge($classifications->pluck('assessment_profile_version_id'))
            ->merge($selfAssessmentTemplates->pluck('assessment_profile_version_id'))
            // The version a moment was consolidated under may no longer be the class's current one.
            ->merge($assessmentMoments->pluck('assessment_profile_version_id'))
            // Schema v62 — the version of the period an external result was recorded for.
            ->merge($completeness['references']['profile_version_ids'])
            ->filter()->unique();
        // Issue #190 (E10) — the organization's responsible carries EVERY live
        // profile of the organization with all its versions, used or not, so a
        // restore into an empty account gets the profiles still never assigned.
        // Anyone else (a member of an institutional organization) keeps the
        // profiles in use by what is theirs. Deleted profiles never travel.
        $carriesAllProfiles = $user->owns($organization);
        $profileVersions = AssessmentProfileVersion::query()
            ->where(function ($query) use ($profileVersionIds, $carriesAllProfiles, $organization): void {
                $query->whereIn('id', $profileVersionIds);

                if ($carriesAllProfiles) {
                    $query->orWhereIn(
                        'assessment_profile_id',
                        AssessmentProfile::query()->where('organization_id', $organization->getKey())->select('id'),
                    );
                }
            })
            // A version of a profile deleted afterwards never travels (a draft can
            // still be assigned to a class by a crafted request): its class goes
            // out without a profile, exactly like the profile itself.
            ->whereHas('profile')
            ->with(['domains.domain', 'periods.academicPeriod'])
            ->get();
        // The periods of the classes' years, plus any a profile version weighs
        // (an unused profile may belong to a year no class of this export has).
        $academicPeriods = AcademicPeriod::query()
            ->where(fn ($query) => $query
                ->whereIn('academic_year_id', $classes->pluck('academic_year_id')->unique())
                ->orWhereIn('id', $profileVersions->flatMap(fn (AssessmentProfileVersion $version) => $version->periods->pluck('academic_period_id'))->unique()))
            ->get();
        $profiles = AssessmentProfile::query()->whereIn('id', $profileVersions->pluck('assessment_profile_id')->unique())
            ->with(['academicYear', 'subject', 'gradeLevels'])
            ->get();

        $instrumentGroups = InstrumentGroup::query()->whereIn('instrument_id', $instruments->pluck('id'))->get();
        $instrumentItems = InstrumentItem::query()->whereIn('instrument_id', $instruments->pluck('id'))->with('domainAllocations')->get();
        // Schema v63 — the exporter's own learnings and the associations of the elements carried (LearningBackupRows).
        $learningRows = app(LearningBackupRows::class)->for($user, $instruments, $instrumentGroups, $instrumentItems);
        $instrumentTypes = InstrumentType::query()->whereIn('id', $instruments->pluck('instrument_type_id')->unique())->get();

        $selfAssessmentQuestions = SelfAssessmentQuestion::query()->whereIn('self_assessment_template_id', $selfAssessmentTemplates->pluck('id'))->get();
        $selfAssessmentResponses = SelfAssessmentResponse::query()->whereIn('self_assessment_id', $selfAssessments->pluck('id'))->get();

        $domains = $this->loadReferencedDomains($profileVersions, $instrumentItems, $evidenceRecords, $interventions, $selfAssessmentQuestions);
        // Schema v62 — a decision per domain names a domain of the class's profile; normally already here.
        $missingDomainIds = collect($completeness['references']['domain_ids'])->diff($domains->pluck('id'));

        if ($missingDomainIds->isNotEmpty()) {
            $domains = $domains->merge(Domain::query()->whereIn('id', $missingDomainIds)->with('subject')->get());
        }

        $academicYears = AcademicYear::query()->whereIn('id', $classes->pluck('academic_year_id')
            ->merge($academicPeriods->pluck('academic_year_id'))->merge($profiles->pluck('academic_year_id'))
            ->merge($reports->pluck('academic_year_id'))
            // Schema v62 — the year a lesson sequence was written for.
            ->merge($completeness['references']['academic_year_ids'])->filter()->unique())->get();
        $subjects = Subject::query()->whereIn('id', $classes->pluck('subject_id')
            ->merge($profiles->pluck('subject_id'))->merge($domains->pluck('subject_id'))
            // Schema v62 — the subject of a lesson sequence.
            ->merge($completeness['references']['subject_ids'])->filter()->unique())->get();

        // Schema v62 — numa conta pessoal, todas as disciplinas são do professor: também as que ainda não têm
        // turma, perfil nem sequência. Numa instituição as disciplinas são da escola e só viajam as que a cópia usa.
        if ($organization->isPersonal()) {
            $subjects = $subjects->merge(Subject::query()->whereNotIn('id', $subjects->modelKeys())->get())->values();
        }
        // Schema v62 — the exceptions to the school calendar of the years this file carries.
        $calendarExceptionRows = app(CompletenessBackupRows::class)->calendarExceptions($academicYears);

        $scaleLevelIds = $classifications->pluck('proposed_scale_level_id')
            ->merge($classifications->pluck('final_scale_level_id'))
            ->merge($itemScores->pluck('scale_level_id'))
            ->merge($evidenceRecords->pluck('quick_rating_scale_level_id'))
            ->merge($selfAssessmentResponses->pluck('scale_level_id'))
            // Schema v62 — the level a teacher decided for a domain, and the level of an external result.
            ->merge($completeness['references']['scale_level_ids'])
            ->filter()->unique();
        $scaleLevelsForLookup = ScaleLevel::query()->whereIn('id', $scaleLevelIds)->get();

        $scaleIds = $profileVersions->pluck('scale_id')
            ->merge($instruments->pluck('scale_id'))
            ->merge($instrumentItems->pluck('scale_id'))
            ->merge($selfAssessmentQuestions->pluck('scale_id'))
            ->merge($scaleLevelsForLookup->pluck('scale_id'))
            ->filter()->unique();
        $scales = Scale::query()->whereIn('id', $scaleIds)->with('levels')->get();

        $interimAssessments = InterimAssessment::query()->whereIn('class_id', $classIds)->get();

        // Fatia "aulas e assiduidade" (schema_version 9) — factos de horário
        // e presença, scoped pelas MESMAS turmas já carregadas acima, nunca
        // toda a organização (§83 data minimization). `class_group_id`
        // NULL continua a significar «turma inteira» em cada uma destas
        // tabelas, exatamente como nos modelos.
        $classGroups = ClassGroup::query()->whereIn('class_id', $classIds)->get();
        $classGroupMemberships = ClassGroupMembership::query()->whereIn('class_group_id', $classGroups->pluck('id'))->with('enrollment')->get();
        $recurringLessonSlots = RecurringLessonSlot::query()->whereIn('class_id', $classIds)->get();
        $cancelledLessonOccurrences = CancelledLessonOccurrence::query()->whereIn('class_id', $classIds)->get();
        $lessons = Lesson::query()->whereIn('class_id', $classIds)->get();
        $lessonSummaries = LessonSummary::query()->whereIn('lesson_id', $lessons->pluck('id'))->get();
        // Um plano legado que era SÓ notas privadas fica vazio depois do corte
        // (ver `lessonPlanRow`): não se exporta.
        $lessonPlans = LessonPlan::query()->whereIn('lesson_id', $lessons->pluck('id'))->get()
            ->filter(fn (LessonPlan $plan): bool => LessonPreparationContext::publicPlan($plan->planned_summary) !== '')
            ->values();

        // Schema v24 — os lembretes pessoais do PRÓPRIO exportador (issue #76), e só
        // esses: o filtro por `user_id` é a regra, não um detalhe. Nunca os de outro
        // professor da turma, nem os legados sem titular (`user_id` NULL). Vão só no
        // backup técnico; nenhuma folha legível os mostra.
        $lessonReminders = LessonReminder::query()
            ->where('user_id', $user->getKey())
            ->whereIn('lesson_id', $lessons->pluck('id'))
            ->orderBy('id')
            ->get()
            ->filter(fn (LessonReminder $reminder): bool => trim($reminder->body) !== '')
            ->values();
        $lessonAttendances = LessonAttendance::query()->whereIn('lesson_id', $lessons->pluck('id'))->with('enrollment')->get();

        $authors = $this->loadReferencedAuthors(
            $instruments, $itemScores, $classifications, $selfAssessments, $evidenceRecords, $interventions,
            $interventionReviews, $interimAssessments, $reports, $lessons, $lessonPlans,
            $cancelledLessonOccurrences, $lessonSummaries, $lessonAttendances, $resultsAnalysisNotes, $classNotebookEntries,
            $instrumentStudentComments, $evaluationSheetExports, $assessmentMoments, $adaptationExceptions,
        );

        // Who confirmed or undid a declaration travels as an email, like every
        // other author field.
        $missingAuthorIds = collect($this->followupExport->authorIds($followupCases))->diff($authors->pluck('id'))->values();

        if ($missingAuthorIds->isNotEmpty()) {
            $authors = $authors->merge(User::query()->withoutGlobalScopes()->whereIn('id', $missingAuthorIds)->get());
        }

        $followupBackupRows = $this->followupExport->backupRows(
            $followupCases, $classes->keyBy('id'), $enrollments->keyBy('id'), $academicPeriods->keyBy('id'), $authors->keyBy('id'),
        );
        $followupSheetRows = $this->followupExport->sheetRows($classes, $followupCases, $enrollments->keyBy('id'), $authors->keyBy('id'));

        // Called ONCE per class — never inside a per-student/per-row loop —
        // and reused for both the "Média Ponderada" figures and the scale
        // Proposta, exactly like ClassificationController::alongsideResults()
        // already does for the product's own screens. This IS the canonical formula; nothing here recomputes it.
        $progressionByClass = $classes->mapWithKeys(
            fn (SchoolClass $class) => [$class->id => $this->progression->for($class)],
        )->all();

        $spreadsheet = new Spreadsheet;

        try {
            $spreadsheet->removeSheetByIndex(0);

            // The readable files show a student's classification, not the history
            // of how it got there: a rectified decision is one line, the live one.
            // The backup keeps the whole chain.
            $liveClassifications = $classifications->reject(fn (Classification $classification): bool => ! $classification->isLive())->values();

            // As unidades curriculares do Ensino Superior que o exportador leciona: a pauta de cada
            // uma vai em folha própria, a mesma do Excel da unidade (HigherEducationXlsxWriter). SEMPRE,
            // haja ou não a capacidade `higher_education` — como no backup: a área fecha, a pauta legível
            // continua a sair com os dados (§20, portabilidade).
            $higherEducationClasses = $this->higherEducationClasses($classes);

            $this->addResumoSheet($spreadsheet, $organization, $user, $classes, $students, $instruments, $liveClassifications, $evidenceRecords, $reports, $resultsAnalysisNotes, $classNotebookEntries, count($followupSheetRows), $timetableActivitySessions->count(), $higherEducationClasses->count());

            if ($classes->isNotEmpty()) {
                $this->addTurmasSheet($spreadsheet, $classes);
            }

            if ($students->isNotEmpty()) {
                $this->addAlunosSheet($spreadsheet, $enrollments, $classes);
            }

            if ($instruments->isNotEmpty()) {
                $this->addInstrumentsSheet($spreadsheet, $instruments, $classes);
            }

            if ($itemScores->isNotEmpty()) {
                $this->addAvaliacoesSheet($spreadsheet, $itemScores, $classes, $instruments);
            }

            if ($resultsAnalysisNotes->isNotEmpty()) {
                $this->addObservacoesResultadosSheet($spreadsheet, $resultsAnalysisNotes, $classes, $instruments);
            }

            if ($instrumentStudentComments->isNotEmpty()) {
                $this->addComentariosSobreAlunosSheet($spreadsheet, $instrumentStudentComments, $classes, $instruments);
            }

            if ($classNotebookEntries->isNotEmpty()) {
                $this->addCadernoDaTurmaSheet($spreadsheet, $classNotebookEntries, $classes);
            }

            if ($timetableActivitySessions->isNotEmpty()) {
                $this->addOutrasAtividadesSheet($spreadsheet, $timetableActivitySessions);
            }

            if ($liveClassifications->isNotEmpty()) {
                $this->addClassificacoesSheet($spreadsheet, $liveClassifications, $classes, $progressionByClass);
            }

            if ($higherEducationClasses->isNotEmpty()) {
                $this->addHigherEducationSheets($spreadsheet, $higherEducationClasses);
            }

            if ($selfAssessments->isNotEmpty()) {
                $this->addAutoavaliacoesSheet($spreadsheet, $selfAssessments, $classes, $selfAssessmentTemplates);
            }

            if ($interventions->isNotEmpty()) {
                $this->addEstrategiasSheet($spreadsheet, $interventions, $classes);
            }

            if ($evidenceRecords->isNotEmpty()) {
                $this->addRegistosSheet($spreadsheet, $evidenceRecords, $classes);
            }

            if ($followupSheetRows !== []) {
                $this->addAcompanhamentoSheet($spreadsheet, $followupSheetRows);
            }

            if ($reports->isNotEmpty()) {
                $this->addRelatoriosSheet($spreadsheet, $reports, $classes);
            }

            $xlsxBytes = $this->renderXlsx($spreadsheet);
        } finally {
            $spreadsheet->disconnectWorksheets();
        }

        $zip = new ZipArchive;

        if ($zip->open($absolutePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Não foi possível criar o ficheiro de exportação.');
        }

        $zip->addFromString('Exportacao-Lapispro.xlsx', $xlsxBytes);

        if ($user->owns($organization)) {
            $this->addInstitutionalExtras($zip, $organization);
        }

        $this->addReportPdfs($zip, $reports, $user);

        // Os pedidos de acesso e as aceitações das condições das áreas experimentais desta pessoa (só
        // metadados). Sem nenhum, o ficheiro não existe e a exportação fica a de antes.
        $experimentalAreaRows = app(ExperimentalAreaRecords::class)->rowsFor($organization, $user);

        if ($experimentalAreaRows !== []) {
            $zip->addFromString('configuracao/areas-experimentais.csv', $this->csv(ExperimentalAreaRecords::HEADER, $experimentalAreaRows));
        }

        // Schema v25 (E08) — the payloads of the saved Pautas travel in blocks of their own, in
        // compact JSON, and NEVER in a file the importer would refuse: if everything together would
        // pass what ReadBackupUpload accepts, the two collections (Pautas and moments) are left out
        // WHOLE and the manifest and the README say so. All or nothing: never half a chain, never
        // Pautas without their moments.
        [$sheetBlocks, $blockOf] = $this->packSheetBlocks($evaluationSheetExports);
        $backupArguments = [
            $organization,
            $user,
            $classes,
            $students,
            $enrollments,
            $academicYears,
            $subjects,
            $academicPeriods,
            $scales,
            $instrumentTypes,
            $domains,
            $profiles,
            $profileVersions,
            $instruments,
            $instrumentGroups,
            $instrumentItems,
            $itemScores,
            $classifications,
            $selfAssessmentTemplates,
            $selfAssessmentQuestions,
            $selfAssessments,
            $selfAssessmentResponses,
            $interimAssessments,
            $evidenceRecords,
            $interventions,
            $interventionReviews,
            $reports,
            $authors,
            $classGroups,
            $classGroupMemberships,
            $recurringLessonSlots,
            $cancelledLessonOccurrences,
            $lessons,
            $lessonSummaries,
            $lessonPlans,
            $lessonAttendances,
            $resultsAnalysisNotes,
            $classNotebookEntries,
            $timetableActivities,
            $timetableActivitySessions,
            $followupBackupRows,
            $instrumentStudentComments,
            $lessonReminders,
            $evaluationSheetExports,
            $assessmentMoments,
            $adaptationExceptions,
        ];
        $backupJson = $this->technicalBackup(...$backupArguments, sheetBlockOf: $blockOf, omitSheets: false, accompanimentRows: $accompanimentRows, studentGoalRows: $studentGoalRows, diaryTagRows: $diaryTagRows, synthesisRows: $synthesisRows, pedagogicalProfileRows: $pedagogicalProfileRows, studentNotebookRows: $studentNotebookRows, collaborationRequestRows: $collaborationRequestRows, resourceRows: $resourceRows, directCollaborationRows: $directCollaborationRows, higherEducationRows: $higherEducationRows, materialPreferenceRows: $materialPreferenceRows, consequenceLinks: $consequenceLinks, descriptorRows: $descriptorRows, learningRows: $learningRows, completenessRows: $completeness['rows'], calendarExceptionRows: $calendarExceptionRows);
        $omitSheets = $this->sheetsExceedTheReaderLimits($zip, $backupJson, $sheetBlocks, $this->readme($organization, true));

        if ($omitSheets) {
            $backupJson = $this->technicalBackup(...$backupArguments, sheetBlockOf: [], omitSheets: true, accompanimentRows: $accompanimentRows, studentGoalRows: $studentGoalRows, diaryTagRows: $diaryTagRows, synthesisRows: $synthesisRows, pedagogicalProfileRows: $pedagogicalProfileRows, studentNotebookRows: $studentNotebookRows, collaborationRequestRows: $collaborationRequestRows, resourceRows: $resourceRows, directCollaborationRows: $directCollaborationRows, higherEducationRows: $higherEducationRows, materialPreferenceRows: $materialPreferenceRows, consequenceLinks: $consequenceLinks, descriptorRows: $descriptorRows, learningRows: $learningRows, completenessRows: $completeness['rows'], calendarExceptionRows: $calendarExceptionRows);
            $sheetBlocks = [];
        }

        $zip->addFromString('backup-lapis.json', $backupJson);

        foreach ($sheetBlocks as $name => $bytes) {
            $zip->addFromString($name, $bytes);
        }

        $images = $includeImages ? $this->addImages($zip, $students, $organization, $user) : null;

        $zip->addFromString('README.txt', $this->readme($organization, $omitSheets, $images));

        $zip->close();

        return [$omitSheets, $images];
    }

    // ------------------------------------------------------------- XLSX sheets

    /**
     * @param  Collection<int, SchoolClass>  $classes
     * @param  Collection<int, Student>  $students
     * @param  Collection<int, Instrument>  $instruments
     * @param  Collection<int, Classification>  $classifications
     * @param  Collection<int, EvidenceRecord>  $evidenceRecords
     * @param  Collection<int, Report>  $reports
     * @param  Collection<int, ResultsAnalysisNote>  $resultsAnalysisNotes
     * @param  Collection<int, ClassNotebookEntry>  $classNotebookEntries
     */
    protected function addResumoSheet(
        Spreadsheet $spreadsheet,
        Organization $organization,
        User $user,
        Collection $classes,
        Collection $students,
        Collection $instruments,
        Collection $classifications,
        Collection $evidenceRecords,
        Collection $reports,
        Collection $resultsAnalysisNotes,
        Collection $classNotebookEntries,
        int $followupCaseCount = 0,
        int $activitySessionCount = 0,
        int $higherEducationUnitCount = 0,
    ): void {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('Resumo');

        $academicYears = $classes->pluck('academicYear.label')->filter()->unique()->sort()->values()->implode(', ');

        $rows = [
            ['Utilizador', $user->name],
            ...($user->teaching_levels === null ? [] : [['Níveis em que leciono', match ($user->teaching_levels) {
                TeachingLevels::School => 'Ensino básico e secundário',
                TeachingLevels::Higher => 'Ensino superior',
                TeachingLevels::Both => 'Ambos',
            }]]),
            ['Organização', $organization->name],
            ['Tipo de organização', $organization->type->value === 'institutional' ? 'Institucional' : 'Pessoal'],
            ['Data da exportação', Carbon::now()],
            ['Versão do Lapispro', (string) config('app.version')],
            ['Anos letivos incluídos', $academicYears === '' ? '—' : $academicYears],
            ['Nº de turmas', $classes->count()],
            ['Nº de alunos', $students->count()],
            ['Nº de elementos de avaliação', $instruments->count()],
            ['Nº de observações de resultados', $resultsAnalysisNotes->count()],
            ['Nº de registos do caderno da turma', $classNotebookEntries->count()],
            ['Nº de classificações', $classifications->count()],
            ['Nº de registos', $evidenceRecords->count()],
            ['Nº de casos de acompanhamento (TPC, atrasos, material)', $followupCaseCount],
            ['Nº de sessões de outras atividades com registos', $activitySessionCount],
            ['Nº de relatórios', $reports->count()],
            ['Nº de unidades curriculares do ensino superior (pautas)', $higherEducationUnitCount],
        ];

        $sheet->setCellValue('A1', 'Campo');
        $sheet->setCellValue('B1', 'Valor');
        $row = 2;

        foreach ($rows as [$label, $value]) {
            $sheet->setCellValue("A{$row}", $label);

            if ($value instanceof Carbon) {
                $this->writeDate($sheet, "B{$row}", $value, withTime: true);
            } else {
                $sheet->setCellValue("B{$row}", $value);
            }

            $row++;
        }

        $sheet->getColumnDimension('A')->setWidth(28);
        $sheet->getColumnDimension('B')->setWidth(40);
        $this->styleHeaderRow($sheet, 1, 2);
        $sheet->freezePane('A2');
    }

    /**
     * As turmas do exportador que são unidades curriculares do Ensino Superior, pela ordem do
     * ano letivo, da unidade e da turma — a ordem estável das folhas.
     *
     * @param  Collection<int, SchoolClass>  $classes
     * @return Collection<int, SchoolClass>
     */
    protected function higherEducationClasses(Collection $classes): Collection
    {
        return $classes
            ->filter(fn (SchoolClass $class): bool => $class->academicYear->education_level === EducationLevel::Higher)
            ->sortBy([
                fn (SchoolClass $a, SchoolClass $b): int => [$a->academicYear->starts_on->toDateString(), $a->academicYear->label] <=> [$b->academicYear->starts_on->toDateString(), $b->academicYear->label],
                fn (SchoolClass $a, SchoolClass $b): int => [$a->subject->name, $a->label, $a->id] <=> [$b->subject->name, $b->label, $b->id],
            ])
            ->values();
    }

    /**
     * Uma folha por unidade curricular do Ensino Superior, com o prefixo «ES » no título para não
     * se confundir com as folhas do básico e do secundário. As props são as da página da unidade
     * (`HigherEducationUnitView::propsFor`) e o gerador é o do Excel da unidade: o ficheiro, o ecrã
     * e a exportação da unidade dizem sempre o mesmo. Sem texto livre: o gerador não escreve
     * justificações nem o histórico (esses vão no backup técnico).
     *
     * @param  Collection<int, SchoolClass>  $classes
     */
    protected function addHigherEducationSheets(Spreadsheet $spreadsheet, Collection $classes): void
    {
        $taken = [];

        foreach ($spreadsheet->getSheetNames() as $name) {
            $taken[mb_strtolower($name)] = true;
        }

        $view = app(HigherEducationUnitView::class);
        $units = array_values(array_map(fn (SchoolClass $class): array => $view->propsFor($class), $classes->all()));

        app(HigherEducationXlsxWriter::class)->appendUnits($spreadsheet, $units, CarbonImmutable::now(config('app.timezone')), $taken, 'ES ');
    }

    /**
     * @param  Collection<int, SchoolClass>  $classes
     */
    protected function addTurmasSheet(Spreadsheet $spreadsheet, Collection $classes): void
    {
        $headers = ['Ano letivo', 'Disciplina', 'Ano', 'Turma', 'Estado', 'Professor(es)'];
        $sheet = $this->newSheet($spreadsheet, 'Turmas', $headers);

        $row = 2;

        foreach ($classes as $class) {
            /** @var SchoolClass $class */
            $sheet->setCellValue("A{$row}", $class->academicYear->label);
            $sheet->setCellValue("B{$row}", $class->subject->name);
            $sheet->setCellValue("C{$row}", $class->grade_level ?? '—');
            $sheet->setCellValue("D{$row}", $class->label);
            $sheet->setCellValue("E{$row}", $class->status->label());
            $sheet->setCellValue("F{$row}", $class->teachers->pluck('name')->implode(', '));
            $row++;
        }

        $this->finishSheet($sheet, count($headers), $row - 1);
    }

    /**
     * @param  Collection<int, Enrollment>  $enrollments
     * @param  Collection<int, SchoolClass>  $classes
     */
    protected function addAlunosSheet(Spreadsheet $spreadsheet, Collection $enrollments, Collection $classes): void
    {
        $headers = ['Ano letivo', 'Turma', 'N.º', 'Nome', 'Estado'];
        $sheet = $this->newSheet($spreadsheet, 'Alunos', $headers);

        $row = 2;

        foreach ($enrollments as $enrollment) {
            /** @var Enrollment $enrollment */
            $class = $classes->firstWhere('id', $enrollment->class_id);
            $sheet->setCellValue("A{$row}", $class === null ? '—' : $class->academicYear->label);
            $sheet->setCellValue("B{$row}", $class === null ? '—' : $class->label);
            $sheet->setCellValueExplicit("C{$row}", $enrollment->student?->identity?->processNumber() ?? '—', 's');
            $sheet->setCellValue("D{$row}", $this->studentDisplayName($enrollment));
            $sheet->setCellValue("E{$row}", $enrollment->status->label());
            $row++;
        }

        $this->finishSheet($sheet, count($headers), $row - 1);
    }

    /**
     * @param  Collection<int, Instrument>  $instruments
     * @param  Collection<int, SchoolClass>  $classes
     */
    protected function addInstrumentsSheet(Spreadsheet $spreadsheet, Collection $instruments, Collection $classes): void
    {
        $headers = ['Ano letivo', 'Turma', 'Elemento de avaliação', 'Tipo', 'Data', 'Peso', 'Estado'];
        $sheet = $this->newSheet($spreadsheet, 'Elementos de Avaliação', $headers);

        $row = 2;

        foreach ($instruments as $instrument) {
            /** @var Instrument $instrument */
            $class = $classes->firstWhere('id', $instrument->class_id);
            $sheet->setCellValue("A{$row}", $class === null ? '—' : $class->academicYear->label);
            $sheet->setCellValue("B{$row}", $class === null ? '—' : $class->label);
            $sheet->setCellValue("C{$row}", $instrument->title);
            $sheet->setCellValue("D{$row}", $instrument->type->name);
            $this->writeDate($sheet, "E{$row}", $instrument->applied_on);
            $sheet->setCellValue("F{$row}", $instrument->weight !== null ? (float) $instrument->weight : null);
            $sheet->setCellValue("G{$row}", $instrument->status->label());
            $row++;
        }

        $this->finishSheet($sheet, count($headers), $row - 1);
    }

    /**
     * @param  Collection<int, StudentItemScore>  $itemScores
     * @param  Collection<int, SchoolClass>  $classes
     * @param  Collection<int, Instrument>  $instruments
     */
    protected function addAvaliacoesSheet(Spreadsheet $spreadsheet, Collection $itemScores, Collection $classes, Collection $instruments): void
    {
        $headers = ['Ano letivo', 'Turma', 'Elemento de avaliação', 'Item', 'Aluno', 'Resultado', 'Estado'];
        $sheet = $this->newSheet($spreadsheet, 'Avaliações', $headers);

        $row = 2;

        foreach ($itemScores as $score) {
            /** @var StudentItemScore $score */
            $instrument = $instruments->firstWhere('id', $score->instrument_id);
            $class = $instrument === null ? null : $classes->firstWhere('id', $instrument->class_id);
            $sheet->setCellValue("A{$row}", $class === null ? '—' : $class->academicYear->label);
            $sheet->setCellValue("B{$row}", $class === null ? '—' : $class->label);
            $sheet->setCellValue("C{$row}", $instrument === null ? '—' : $instrument->title);
            $sheet->setCellValue("D{$row}", $score->item->label ?? $score->item->code);
            $sheet->setCellValue("E{$row}", $this->studentDisplayName($score->enrollment));
            $sheet->setCellValue("F{$row}", $score->points_earned !== null ? (float) $score->points_earned : null);
            $sheet->setCellValue("G{$row}", $score->result_state->label());
            $row++;
        }

        $this->finishSheet($sheet, count($headers), $row - 1);
    }

    /**
     * The teacher's own qualitative observations for an instrument's
     * Resultados tab (schema v13) — text only, never a statistic or an
     * average; those are always recalculated on read, exactly as the
     * Resultados screen itself does.
     *
     * @param  Collection<int, ResultsAnalysisNote>  $notes
     * @param  Collection<int, SchoolClass>  $classes
     * @param  Collection<int, Instrument>  $instruments
     */
    protected function addObservacoesResultadosSheet(Spreadsheet $spreadsheet, Collection $notes, Collection $classes, Collection $instruments): void
    {
        $headers = ['Ano letivo', 'Turma', 'Elemento de avaliação', 'Data do elemento', 'Observações', 'Última alteração'];
        $sheet = $this->newSheet($spreadsheet, 'Observações dos Resultados', $headers);

        $row = 2;

        foreach ($notes as $note) {
            /** @var ResultsAnalysisNote $note */
            $instrument = $instruments->firstWhere('id', $note->instrument_id);
            $class = $instrument === null ? null : $classes->firstWhere('id', $instrument->class_id);

            $sheet->setCellValue("A{$row}", $class === null ? '—' : $class->academicYear->label);
            $sheet->setCellValue("B{$row}", $class === null ? '—' : $class->label);
            $sheet->setCellValue("C{$row}", $instrument === null ? '—' : $instrument->title);

            if ($instrument !== null) {
                $this->writeDate($sheet, "D{$row}", $instrument->applied_on);
            }

            $sheet->setCellValueExplicit("E{$row}", (string) $note->body, 's');
            $sheet->getStyle("E{$row}")->getAlignment()->setWrapText(true);

            if ($note->updated_at !== null) {
                $this->writeDate($sheet, "F{$row}", $note->updated_at, withTime: true);
            }

            $row++;
        }

        $this->finishSheet($sheet, count($headers), $row - 1);
    }

    /**
     * The teacher's private comments on a student in an element of assessment
     * (schema v23) — a sibling of «Observações dos Resultados», which holds the
     * general observation. Written as explicit strings so a comment that looks
     * like a number or a formula is never reinterpreted.
     *
     * @param  Collection<int, InstrumentStudentComment>  $comments
     * @param  Collection<int, SchoolClass>  $classes
     * @param  Collection<int, Instrument>  $instruments
     */
    protected function addComentariosSobreAlunosSheet(Spreadsheet $spreadsheet, Collection $comments, Collection $classes, Collection $instruments): void
    {
        $headers = ['Ano letivo', 'Turma', 'Elemento de avaliação', 'Data do elemento', 'Aluno', 'Comentário', 'Última alteração'];
        $sheet = $this->newSheet($spreadsheet, 'Comentários sobre alunos', $headers);

        $row = 2;

        foreach ($comments as $comment) {
            /** @var InstrumentStudentComment $comment */
            $instrument = $instruments->firstWhere('id', $comment->instrument_id);
            $class = $instrument === null ? null : $classes->firstWhere('id', $instrument->class_id);

            $sheet->setCellValue("A{$row}", $class === null ? '—' : $class->academicYear->label);
            $sheet->setCellValue("B{$row}", $class === null ? '—' : $class->label);
            $sheet->setCellValue("C{$row}", $instrument === null ? '—' : $instrument->title);

            if ($instrument !== null) {
                $this->writeDate($sheet, "D{$row}", $instrument->applied_on);
            }

            $sheet->setCellValue("E{$row}", $this->studentDisplayName($comment->enrollment));
            $sheet->setCellValueExplicit("F{$row}", (string) $comment->body, 's');
            $sheet->getStyle("F{$row}")->getAlignment()->setWrapText(true);

            if ($comment->updated_at !== null) {
                $this->writeDate($sheet, "G{$row}", $comment->updated_at, withTime: true);
            }

            $row++;
        }

        $this->finishSheet($sheet, count($headers), $row - 1);
    }

    /**
     * The exporter's own class notebook (schema v14) — only ever their own
     * entries, see the query in `buildZip()`. A title is optional (`—` when
     * there is none); the body is written as an explicit string so a text
     * that looks like a number or a formula is never reinterpreted, and wrapped
     * so its paragraphs stay readable.
     *
     * @param  Collection<int, ClassNotebookEntry>  $entries
     * @param  Collection<int, SchoolClass>  $classes
     */
    protected function addCadernoDaTurmaSheet(Spreadsheet $spreadsheet, Collection $entries, Collection $classes): void
    {
        $headers = ['Ano letivo', 'Turma', 'Título', 'Registo', 'Fixado', 'Criado em', 'Editado em'];
        $sheet = $this->newSheet($spreadsheet, 'Caderno da turma', $headers);

        $row = 2;

        foreach ($entries as $entry) {
            /** @var ClassNotebookEntry $entry */
            $class = $classes->firstWhere('id', $entry->class_id);

            $sheet->setCellValue("A{$row}", $class === null ? '—' : $class->academicYear->label);
            $sheet->setCellValue("B{$row}", $class === null ? '—' : $class->label);
            $sheet->setCellValueExplicit("C{$row}", $entry->title ?? '—', 's');
            $sheet->setCellValueExplicit("D{$row}", (string) $entry->body, 's');
            $sheet->getStyle("D{$row}")->getAlignment()->setWrapText(true);
            $sheet->setCellValue("E{$row}", $entry->is_pinned ? 'Sim' : 'Não');

            if ($entry->created_at !== null) {
                $this->writeDate($sheet, "F{$row}", $entry->created_at, withTime: true);
            }

            if ($entry->edited_at !== null) {
                $this->writeDate($sheet, "G{$row}", $entry->edited_at, withTime: true);
            }

            $row++;
        }

        $this->finishSheet($sheet, count($headers), $row - 1);
    }

    /**
     * The exporter's own per-session records of their «outras atividades»
     * (schema v19): date, hours, activity, kind, class, number, state and the
     * whole summary. The rows come from `ActivitySessionsXlsxWriter`, the same
     * place the history's own Excel file takes them from, so the two never
     * disagree; every text cell is an explicit string, so a summary that starts
     * with `=` is text and never a formula.
     *
     * @param  Collection<int, TimetableActivitySession>  $sessions
     */
    protected function addOutrasAtividadesSheet(Spreadsheet $spreadsheet, Collection $sessions): void
    {
        $headers = ActivitySessionsXlsxWriter::headers();
        $sheet = $this->newSheet($spreadsheet, ActivitySessionsXlsxWriter::SHEET_TITLE, $headers);

        $lastRow = ActivitySessionsXlsxWriter::fillRows($sheet, $sessions);

        $this->finishSheet($sheet, count($headers), $lastRow);
        $sheet->getColumnDimension(Coordinate::stringFromColumnIndex(count($headers)))->setAutoSize(false)->setWidth(80);
    }

    /**
     * The follow-up state (schema v15): per student, class, category and
     * period — the occurrences now and their dates, the status, the alert,
     * the «Registado no Inovar» declaration in force (who, when, which dates)
     * and the declarations undone. Dates written as text lists so a list of
     * days never turns into one Excel date.
     *
     * @param  list<array<string, mixed>>  $rows  RecordFollowupExport::sheetRows()
     */
    protected function addAcompanhamentoSheet(Spreadsheet $spreadsheet, array $rows): void
    {
        $headers = [
            'Ano letivo', 'Turma', 'Disciplina', 'N.º', 'Aluno', 'Tipo', 'Período', 'Ocorrências', 'Datas das ocorrências',
            'Estado', 'Alerta em', 'Registado no Inovar em', 'Marcado por', 'Ocorrências declaradas', 'Marcações desfeitas',
        ];
        $sheet = $this->newSheet($spreadsheet, 'Acompanhamento', $headers);
        $day = fn (string $date): string => Carbon::parse($date)->format('d/m/Y');

        $line = 2;

        foreach ($rows as $row) {
            $sheet->setCellValue("A{$line}", $row['academic_year']);
            $sheet->setCellValueExplicit("B{$line}", (string) $row['class'], 's');
            $sheet->setCellValue("C{$line}", $row['subject']);

            if ($row['number'] !== null) {
                $sheet->setCellValue("D{$line}", $row['number']);
            }

            $sheet->setCellValueExplicit("E{$line}", (string) $row['student'], 's');
            $sheet->setCellValue("F{$line}", $row['category']);
            $sheet->setCellValueExplicit("G{$line}", (string) $row['period'], 's');
            $sheet->setCellValue("H{$line}", $row['occurrences']);
            $sheet->setCellValueExplicit("I{$line}", implode(', ', array_map($day, $row['dates'])), 's');
            $sheet->setCellValue("J{$line}", $row['status']);

            if ($row['alerted_at'] instanceof CarbonInterface) {
                $this->writeDate($sheet, "K{$line}", $row['alerted_at'], withTime: true);
            }

            if ($row['confirmed_at'] instanceof CarbonInterface) {
                $this->writeDate($sheet, "L{$line}", $row['confirmed_at'], withTime: true);
            }

            $sheet->setCellValueExplicit("M{$line}", (string) ($row['confirmed_by'] ?? ''), 's');
            $sheet->setCellValueExplicit("N{$line}", implode(', ', array_map($day, $row['declared_dates'])), 's');
            $sheet->setCellValueExplicit("O{$line}", implode('; ', $row['history']), 's');

            $line++;
        }

        $this->finishSheet($sheet, count($headers), $line - 1);
    }

    /**
     * @param  Collection<int, Classification>  $classifications
     * @param  Collection<int, SchoolClass>  $classes
     * @param  array<int, ClassProgression>  $progressionByClass
     */
    protected function addClassificacoesSheet(Spreadsheet $spreadsheet, Collection $classifications, Collection $classes, array $progressionByClass): void
    {
        $headers = [
            'Ano letivo', 'Turma', 'Aluno', 'Período', 'Âmbito',
            'Média Ponderada', 'Proposta', 'Classificação atribuída', 'Estado',
        ];
        $sheet = $this->newSheet($spreadsheet, 'Classificações', $headers);

        $row = 2;

        foreach ($classifications as $classification) {
            /** @var Classification $classification */
            $enrollment = $classification->enrollment;
            $class = $enrollment === null ? null : $classes->firstWhere('id', $enrollment->class_id);
            $scale = $class?->profileVersion?->scale;
            $decision = DecisionScale::for($scale);

            $weightedAverage = $this->weightedAverageFor($progressionByClass, $class, $enrollment, $classification);

            $sheet->setCellValue("A{$row}", $class === null ? '—' : $class->academicYear->label);
            $sheet->setCellValue("B{$row}", $class === null ? '—' : $class->label);
            $sheet->setCellValue("C{$row}", $this->studentDisplayName($enrollment));
            $sheet->setCellValue("D{$row}", $classification->academicPeriod->label);
            $sheet->setCellValue("E{$row}", $classification->scope->label());
            $sheet->setCellValue("F{$row}", $weightedAverage);

            if ($weightedAverage !== null) {
                $sheet->getStyle("F{$row}")->getNumberFormat()->setFormatCode('0.0"%"');
            }

            $proposal = $this->proposals->resolve(
                $scale,
                $classification->proposed_scale_level_id,
                $classification->proposed_normalized_value,
                $classification->proposed_value,
            );
            $sheet->setCellValue("G{$row}", $proposal->value === null
                ? '—'
                : ($proposal->isPercentage ? "{$proposal->value}%" : $proposal->value));

            $finalLevelLabel = $classification->finalScaleLevel === null ? null : $classification->finalScaleLevel->label;
            $sheet->setCellValue("H{$row}", $classification->final_value ?? $finalLevelLabel ?? '—');
            $sheet->setCellValue("I{$row}", $classification->status->label());
            $row++;
        }

        // The header itself carries the decision label used by this profile
        // ("Nível atribuído" vs "Classificação atribuída", DecisionScale) —
        // classifications in this export can span more than one profile
        // version, so the column stays generically named rather than picking
        // one class's label for the whole sheet.
        $this->finishSheet($sheet, count($headers), $row - 1);
    }

    /**
     * @param  array<int, ClassProgression>  $progressionByClass
     */
    protected function weightedAverageFor(array $progressionByClass, ?SchoolClass $class, ?Enrollment $enrollment, Classification $classification): ?float
    {
        if ($class === null || $enrollment === null) {
            return null;
        }

        $progression = $progressionByClass[$class->id] ?? null;

        if ($progression === null) {
            return null;
        }

        foreach ($progression['students'] as $student) {
            if ((int) $student['enrollment_id'] !== $enrollment->id) {
                continue;
            }

            foreach ($student['periods'] as $period) {
                if ((int) $period['period_id'] !== $classification->academic_period_id) {
                    continue;
                }

                $value = $classification->scope === ClassificationScope::Accumulated
                    ? $period['accumulated_average']
                    : $period['weighted_average'];

                return $value === null ? null : (float) $value;
            }
        }

        return null;
    }

    /**
     * @param  Collection<int, SelfAssessment>  $selfAssessments
     * @param  Collection<int, SchoolClass>  $classes
     * @param  Collection<int, SelfAssessmentTemplate>  $templates
     */
    protected function addAutoavaliacoesSheet(Spreadsheet $spreadsheet, Collection $selfAssessments, Collection $classes, Collection $templates): void
    {
        $headers = ['Ano letivo', 'Turma', 'Aluno', 'Modelo', 'Preenchida por', 'Estado', 'Submetida em'];
        $sheet = $this->newSheet($spreadsheet, 'Autoavaliações', $headers);

        $row = 2;

        foreach ($selfAssessments as $selfAssessment) {
            /** @var SelfAssessment $selfAssessment */
            $enrollment = $selfAssessment->enrollment;
            $class = $enrollment === null ? null : $classes->firstWhere('id', $enrollment->class_id);
            $template = $templates->get($selfAssessment->self_assessment_template_id);

            $sheet->setCellValue("A{$row}", $class === null ? '—' : $class->academicYear->label);
            $sheet->setCellValue("B{$row}", $class === null ? '—' : $class->label);
            $sheet->setCellValue("C{$row}", $this->studentDisplayName($enrollment));
            $sheet->setCellValue("D{$row}", $template === null ? '—' : $template->name);
            $sheet->setCellValue("E{$row}", $selfAssessment->filled_by->label());
            $sheet->setCellValue("F{$row}", $selfAssessment->status->label());

            if ($selfAssessment->submitted_at !== null) {
                $this->writeDate($sheet, "G{$row}", $selfAssessment->submitted_at, withTime: true);
            }

            $row++;
        }

        $this->finishSheet($sheet, count($headers), $row - 1);
    }

    /**
     * @param  Collection<int, Intervention>  $interventions
     * @param  Collection<int, SchoolClass>  $classes
     */
    protected function addEstrategiasSheet(Spreadsheet $spreadsheet, Collection $interventions, Collection $classes): void
    {
        $headers = ['Ano letivo', 'Turma', 'Âmbito', 'Título', 'Estado'];
        $sheet = $this->newSheet($spreadsheet, 'Estratégias e Medidas', $headers);

        $row = 2;

        foreach ($interventions as $intervention) {
            /** @var Intervention $intervention */
            $class = $classes->firstWhere('id', $intervention->class_id);
            $sheet->setCellValue("A{$row}", $class === null ? '—' : $class->academicYear->label);
            $sheet->setCellValue("B{$row}", $class === null ? '—' : $class->label);
            $sheet->setCellValue("C{$row}", $intervention->target_type->label());
            $sheet->setCellValue("D{$row}", $intervention->title);
            $sheet->setCellValue("E{$row}", $intervention->status->label());
            $row++;
        }

        $this->finishSheet($sheet, count($headers), $row - 1);
    }

    /**
     * @param  Collection<int, EvidenceRecord>  $evidenceRecords
     * @param  Collection<int, SchoolClass>  $classes
     */
    protected function addRegistosSheet(Spreadsheet $spreadsheet, Collection $evidenceRecords, Collection $classes): void
    {
        $headers = ['Ano letivo', 'Turma', 'Aluno', 'Data', 'Tipo', 'Descrição'];
        $sheet = $this->newSheet($spreadsheet, 'Registos', $headers);

        $row = 2;

        foreach ($evidenceRecords as $record) {
            /** @var EvidenceRecord $record */
            $class = $classes->firstWhere('id', $record->class_id);
            $sheet->setCellValue("A{$row}", $class === null ? '—' : $class->academicYear->label);
            $sheet->setCellValue("B{$row}", $class === null ? '—' : $class->label);
            $sheet->setCellValue("C{$row}", $this->studentDisplayName($record->enrollment));
            $this->writeDate($sheet, "D{$row}", $record->occurred_at);
            $sheet->setCellValue("E{$row}", $record->kind->label());
            $sheet->setCellValueExplicit("F{$row}", $record->description, 's');
            $sheet->getStyle("F{$row}")->getAlignment()->setWrapText(true);
            $row++;
        }

        $this->finishSheet($sheet, count($headers), $row - 1);
    }

    /**
     * @param  Collection<int, Report>  $reports
     * @param  Collection<int, SchoolClass>  $classes
     */
    protected function addRelatoriosSheet(Spreadsheet $spreadsheet, Collection $reports, Collection $classes): void
    {
        $headers = ['Ano letivo', 'Turma', 'Aluno', 'Título', 'Estado'];
        $sheet = $this->newSheet($spreadsheet, 'Relatórios', $headers);

        $row = 2;

        foreach ($reports as $report) {
            /** @var Report $report */
            $class = $classes->firstWhere('id', $report->class_id);
            $sheet->setCellValue("A{$row}", $class === null ? '—' : $class->academicYear->label);
            $sheet->setCellValue("B{$row}", $class === null ? '—' : $class->label);
            $sheet->setCellValue("C{$row}", $this->studentDisplayName($report->enrollment, 'Turma'));
            $sheet->setCellValue("D{$row}", $report->title);
            $sheet->setCellValue("E{$row}", $report->status->label());
            $row++;
        }

        $this->finishSheet($sheet, count($headers), $row - 1);
    }

    /**
     * Owner-only, and still bounded by what `OrganizationPolicy`/`AuditEvent::
     * scopeVisibleTo` already grant this exact user — never a pedagogical
     * bypass, just the governance data an owner already sees on the Equipa
     * and Atividade pages. Kept as CSV inside the ZIP (not a workbook sheet):
     * this is platform/governance data, not something a teacher reads
     * alongside their own classes.
     */
    protected function addInstitutionalExtras(ZipArchive $zip, Organization $organization): void
    {
        $members = $organization->members()->get();
        $zip->addFromString('configuracao/equipa.csv', $this->csv(
            ['nome', 'email', 'responsavel'],
            $members->map(fn (User $member): array => [
                $member->name,
                $member->email,
                $member->is($organization->owner) ? 'sim' : 'não',
            ]),
        ));

        $events = AuditEvent::query()->orderByDesc('created_at')->limit(5000)->get();
        $zip->addFromString('configuracao/auditoria.csv', $this->csv(
            ['data', 'evento', 'resumo'],
            $events->map(fn ($event): array => [
                $event->created_at->toDateTimeString(),
                $event->event,
                PlatformAuthorship::visibleSummary($event),
            ]),
        ));
    }

    /**
     * Only for `ReportStatus::Finalized` reports: a draft "regenerates from
     * whatever the data says now" (`ReportStatus` docblock) and is not a
     * frozen document, so it is listed in the Relatórios sheet but never
     * rendered here. Re-checks `Gate::authorize('export', $report)` per
     * report — the export's own class-teacher scope already implies this in
     * practice, but a report is sensitive enough to verify directly rather
     * than assume.
     *
     * @param  Collection<int, Report>  $reports
     */
    protected function addReportPdfs(ZipArchive $zip, Collection $reports, User $user): void
    {
        foreach ($reports as $report) {
            /** @var Report $report */
            if ($report->status !== ReportStatus::Finalized) {
                continue;
            }

            if (Gate::forUser($user)->denies('export', $report)) {
                continue;
            }

            $report->loadMissing(['sections', 'author', 'schoolClass.subject', 'enrollment.student.identity', 'organization.identity']);

            $bytes = $this->pdfRenderer->render($this->reportBuilder->build($report));
            $name = str($report->title)->slug()->limit(80, '')->value();
            $name = $name === '' ? "relatorio-{$report->ulid}" : $name;

            $zip->addFromString("documentos/relatorios/{$name}.pdf", $bytes);
        }
    }

    // ------------------------------------------------------------- helpers

    /**
     * @param  list<string>  $headers
     */
    protected function newSheet(Spreadsheet $spreadsheet, string $title, array $headers): Worksheet
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle($title);

        foreach ($headers as $index => $header) {
            $sheet->setCellValue([$index + 1, 1], $header);
        }

        return $sheet;
    }

    protected function styleHeaderRow(Worksheet $sheet, int $headerRow, int $columnCount): void
    {
        $lastColumn = Coordinate::stringFromColumnIndex($columnCount);
        $range = "A{$headerRow}:{$lastColumn}{$headerRow}";

        $style = $sheet->getStyle($range);
        $style->getFont()->setBold(true);
        $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E5E7EB');
        $style->getAlignment()->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
    }

    /**
     * Freezes the header, autofilters the data, bolds/shades row 1, and
     * autosizes every column — the "immediately usable" bar from the brief,
     * applied once per sheet instead of repeated per call site.
     */
    protected function finishSheet(Worksheet $sheet, int $columnCount, int $lastDataRow): void
    {
        $this->styleHeaderRow($sheet, 1, $columnCount);

        $lastColumn = Coordinate::stringFromColumnIndex($columnCount);

        if ($lastDataRow >= 1) {
            $sheet->setAutoFilter("A1:{$lastColumn}1");
        }

        $sheet->freezePane('A2');

        for ($column = 1; $column <= $columnCount; $column++) {
            $sheet->getColumnDimensionByColumn($column)->setAutoSize(true);
        }
    }

    protected function writeDate(Worksheet $sheet, string $cell, CarbonInterface $date, bool $withTime = false): void
    {
        $sheet->setCellValue($cell, Date::PHPToExcel($date->toDateTime()));
        $sheet->getStyle($cell)->getNumberFormat()->setFormatCode(
            $withTime ? 'dd/mm/yyyy hh:mm' : NumberFormat::FORMAT_DATE_DDMMYYYY,
        );
    }

    protected function renderXlsx(Spreadsheet $spreadsheet): string
    {
        $tempPath = tempnam(sys_get_temp_dir(), 'lapis_export_xlsx_');

        if ($tempPath === false) {
            throw new RuntimeException('Não foi possível preparar o ficheiro Excel da exportação.');
        }

        try {
            (new Xlsx($spreadsheet))->save($tempPath);
            $contents = file_get_contents($tempPath);

            return $contents === false ? '' : $contents;
        } finally {
            @unlink($tempPath);
        }
    }

    /**
     * A `Student` never carries its own name (§11.2) — it lives on the
     * separate, optional `StudentIdentity` row. Centralised here since the
     * same three-hop lookup repeats across every sheet that lists students.
     */
    protected function studentDisplayName(?Enrollment $enrollment, string $fallback = '—'): string
    {
        $identity = $enrollment?->student?->identity;

        return $identity === null ? $fallback : $identity->display_name;
    }

    /**
     * @param  list<string>  $header
     * @param  iterable<array<int, mixed>>  $rows
     */
    protected function csv(array $header, iterable $rows): string
    {
        $stream = fopen('php://temp', 'r+');

        if ($stream === false) {
            throw new RuntimeException('Não foi possível preparar o CSV da exportação.');
        }

        fputcsv($stream, $header);

        foreach ($rows as $row) {
            fputcsv($stream, $row);
        }

        rewind($stream);
        $contents = stream_get_contents($stream);
        fclose($stream);

        return $contents === false ? '' : $contents;
    }

    /**
     * Every model with an author-shaped FK in the technical backup, resolved
     * once into a single email lookup (§30-31 of the import brief). Emails,
     * never names or internal ids — the ONLY safe cross-database match a
     * restore can make on its own is "this row's author is literally the
     * person confirming the import" (their own email); anything else is
     * either dropped (nullable author column) or blocks the row (required
     * one) rather than guessing.
     *
     * @param  Collection<int, Instrument>  $instruments
     * @param  Collection<int, StudentItemScore>  $itemScores
     * @param  Collection<int, Classification>  $classifications
     * @param  Collection<int, SelfAssessment>  $selfAssessments
     * @param  Collection<int, EvidenceRecord>  $evidenceRecords
     * @param  Collection<int, Intervention>  $interventions
     * @param  Collection<int, InterventionReview>  $interventionReviews
     * @param  Collection<int, InterimAssessment>  $interimAssessments
     * @param  Collection<int, Report>  $reports
     * @param  Collection<int, Lesson>  $lessons
     * @param  Collection<int, LessonPlan>  $lessonPlans
     * @param  Collection<int, CancelledLessonOccurrence>  $cancelledLessonOccurrences
     * @param  Collection<int, LessonSummary>  $lessonSummaries
     * @param  Collection<int, LessonAttendance>  $lessonAttendances
     * @param  Collection<int, ResultsAnalysisNote>  $resultsAnalysisNotes
     * @param  Collection<int, ClassNotebookEntry>  $classNotebookEntries
     * @param  Collection<int, InstrumentStudentComment>  $instrumentStudentComments
     * @param  Collection<int, EvaluationSheetExport>  $evaluationSheetExports
     * @param  Collection<int, AssessmentMoment>  $assessmentMoments
     * @param  Collection<int, AssessmentAdaptationException>  $adaptationExceptions
     * @return Collection<int, User>
     */
    protected function loadReferencedAuthors(
        Collection $instruments,
        Collection $itemScores,
        Collection $classifications,
        Collection $selfAssessments,
        Collection $evidenceRecords,
        Collection $interventions,
        Collection $interventionReviews,
        Collection $interimAssessments,
        Collection $reports,
        Collection $lessons,
        Collection $lessonPlans,
        Collection $cancelledLessonOccurrences,
        Collection $lessonSummaries,
        Collection $lessonAttendances,
        Collection $resultsAnalysisNotes,
        Collection $classNotebookEntries,
        Collection $instrumentStudentComments,
        Collection $evaluationSheetExports,
        Collection $assessmentMoments,
        Collection $adaptationExceptions,
    ): Collection {
        $ids = $instruments->pluck('completed_by')
            ->merge($instruments->pluck('cancelled_by'))
            ->merge($itemScores->pluck('assessed_by'))
            ->merge($classifications->pluck('confirmed_by'))
            ->merge($classifications->pluck('overridden_by'))
            ->merge($classifications->pluck('rectified_by'))
            ->merge($selfAssessments->pluck('reviewed_by'))
            ->merge($evidenceRecords->pluck('created_by'))
            ->merge($interventions->pluck('created_by'))
            ->merge($interventionReviews->pluck('reviewed_by'))
            ->merge($interimAssessments->pluck('created_by'))
            ->merge($reports->pluck('created_by'))
            ->merge($reports->pluck('finalized_by'))
            ->merge($lessons->pluck('created_by'))
            ->merge($lessons->pluck('attendance_recorded_by'))
            ->merge($lessonPlans->pluck('created_by'))
            ->merge($cancelledLessonOccurrences->pluck('cancelled_by'))
            ->merge($lessonSummaries->pluck('reviewed_by'))
            ->merge($lessonAttendances->pluck('updated_by'))
            ->merge($resultsAnalysisNotes->pluck('created_by'))
            ->merge($resultsAnalysisNotes->pluck('updated_by'))
            ->merge($classNotebookEntries->pluck('author_id'))
            ->merge($instrumentStudentComments->pluck('created_by'))
            ->merge($instrumentStudentComments->pluck('updated_by'))
            ->merge($evaluationSheetExports->pluck('exported_by'))
            ->merge($assessmentMoments->pluck('confirmed_by'))
            ->merge($assessmentMoments->pluck('annulled_by'))
            ->merge($interventions->map(fn (Intervention $intervention): ?int => $intervention->readingAnchor?->created_by))
            ->merge($adaptationExceptions->pluck('created_by'))
            ->merge($adaptationExceptions->pluck('updated_by'))
            ->filter()->unique();

        return User::query()->withoutGlobalScopes()->whereIn('id', $ids)->get();
    }

    /**
     * Every domain referenced anywhere — profile version weights, an item's
     * split allocation, a logbook entry, an intervention, a self-assessment
     * question — plus, one level up, the parent of any of those that isn't
     * already in the set. A domain tree is shallow in practice; one extra
     * pass is enough to keep a restored child's parent link resolvable
     * without walking the whole organization's domain list (§83).
     *
     * @param  Collection<int, AssessmentProfileVersion>  $profileVersions
     * @param  Collection<int, InstrumentItem>  $instrumentItems
     * @param  Collection<int, EvidenceRecord>  $evidenceRecords
     * @param  Collection<int, Intervention>  $interventions
     * @param  Collection<int, SelfAssessmentQuestion>  $selfAssessmentQuestions
     * @return Collection<int, Domain>
     */
    protected function loadReferencedDomains(
        Collection $profileVersions,
        Collection $instrumentItems,
        Collection $evidenceRecords,
        Collection $interventions,
        Collection $selfAssessmentQuestions,
    ): Collection {
        $ids = $profileVersions->flatMap(fn (AssessmentProfileVersion $version) => $version->domains->pluck('domain_id'))
            ->merge($instrumentItems->flatMap(fn (InstrumentItem $item) => $item->domainAllocations->pluck('domain_id')))
            ->merge($evidenceRecords->pluck('domain_id'))
            ->merge($interventions->pluck('domain_id'))
            ->merge($interventions->map(fn (Intervention $intervention): ?int => $intervention->readingAnchor?->domain_id))
            ->merge($selfAssessmentQuestions->pluck('domain_id'))
            ->filter()->unique();

        $domains = Domain::query()->whereIn('id', $ids)->with('subject')->get();
        $parentIds = $domains->pluck('parent_domain_id')->filter()->unique()->diff($domains->pluck('id'));

        return $domains->merge(Domain::query()->whereIn('id', $parentIds)->with('subject')->get());
    }

    /**
     * Every lookup a row-builder method might need to resolve a reference,
     * gathered once. A single loosely-typed bag (`@phpstan-type BackupRefs`)
     * rather than passing a dozen individual collections into every one of
     * the ~25 row builders below — and, in practice, the fix for a real
     * problem: a single technicalBackup() with all of this inlined as
     * nested closures made the surrounding array literal too large for
     * PHPStan to analyse within composer types:check's own memory limit.
     * Splitting each collection's row shape into its own named method
     * (loosely typed `array<string, mixed>`, the same convention already
     * used by BuildImportPlan's row builders) is what keeps this checkable
     * at all, not just easier to read.
     *
     * @param  Collection<int, SchoolClass>  $classes
     * @param  Collection<int, AcademicPeriod>  $academicPeriods
     * @param  Collection<int, Domain>  $domains
     * @param  Collection<int, Scale>  $scales
     * @param  Collection<int, AssessmentProfile>  $profiles
     * @param  Collection<int, AssessmentProfileVersion>  $profileVersions
     * @param  Collection<int, InstrumentType>  $instrumentTypes
     * @param  Collection<int, InstrumentGroup>  $instrumentGroups
     * @param  Collection<int, Instrument>  $instruments
     * @param  Collection<int, SelfAssessmentTemplate>  $selfAssessmentTemplates
     * @param  Collection<int, SelfAssessmentQuestion>  $selfAssessmentQuestions
     * @param  Collection<int, SelfAssessment>  $selfAssessments
     * @param  Collection<int, Classification>  $classifications
     * @param  Collection<int, Intervention>  $interventions
     * @param  Collection<int, Report>  $reports
     * @param  Collection<int, User>  $authors
     * @param  Collection<int, ClassGroup>  $classGroups
     * @param  Collection<int, RecurringLessonSlot>  $recurringLessonSlots
     * @param  Collection<int, Lesson>  $lessons
     * @return BackupRefs
     */
    protected function buildBackupRefs(
        Collection $classes,
        Collection $academicPeriods,
        Collection $domains,
        Collection $scales,
        Collection $profiles,
        Collection $profileVersions,
        Collection $instrumentTypes,
        Collection $instrumentGroups,
        Collection $instruments,
        Collection $selfAssessmentTemplates,
        Collection $selfAssessmentQuestions,
        Collection $selfAssessments,
        Collection $classifications,
        Collection $interventions,
        Collection $reports,
        Collection $authors,
        Collection $classGroups,
        Collection $recurringLessonSlots,
        Collection $lessons,
    ): array {
        $scaleLevelIndex = [];

        foreach ($scales as $scale) {
            foreach ($scale->levels as $level) {
                $scaleLevelIndex[$level->id] = ['scale' => $scale, 'level' => $level];
            }
        }

        return [
            'classesById' => $classes->keyBy('id'),
            'academicPeriodsById' => $academicPeriods->keyBy('id'),
            'domainsById' => $domains->keyBy('id'),
            'scalesById' => $scales->keyBy('id'),
            'scaleLevelIndex' => $scaleLevelIndex,
            'profilesById' => $profiles->keyBy('id'),
            'profileVersionsById' => $profileVersions->keyBy('id'),
            'instrumentTypesById' => $instrumentTypes->keyBy('id'),
            'instrumentGroupsById' => $instrumentGroups->keyBy('id'),
            'instrumentsById' => $instruments->keyBy('id'),
            'selfAssessmentTemplatesById' => $selfAssessmentTemplates->keyBy('id'),
            'selfAssessmentQuestionsById' => $selfAssessmentQuestions->keyBy('id'),
            'selfAssessmentsById' => $selfAssessments->keyBy('id'),
            'classificationsById' => $classifications->keyBy('id'),
            'interventionsById' => $interventions->keyBy('id'),
            'reportsById' => $reports->keyBy('id'),
            'authorsById' => $authors->keyBy('id'),
            'classGroupsById' => $classGroups->keyBy('id'),
            'recurringLessonSlotsById' => $recurringLessonSlots->keyBy('id'),
            'lessonsById' => $lessons->keyBy('id'),
        ];
    }

    /**
     * @param  BackupRefs  $refs
     */
    protected function classGroupUlidRef(?int $classGroupId, array $refs): ?string
    {
        return $classGroupId === null ? null : $refs['classGroupsById']->get($classGroupId)?->ulid;
    }

    /**
     * @param  BackupRefs  $refs
     */
    protected function recurringLessonSlotUlidRef(?int $slotId, array $refs): ?string
    {
        return $slotId === null ? null : $refs['recurringLessonSlotsById']->get($slotId)?->ulid;
    }

    /**
     * @param  BackupRefs  $refs
     */
    protected function lessonUlidRef(?int $lessonId, array $refs): ?string
    {
        return $lessonId === null ? null : $refs['lessonsById']->get($lessonId)?->ulid;
    }

    /** @return array<string, mixed>|null */
    protected function scaleRef(?Scale $scale): ?array
    {
        return $scale === null ? null : ['ulid' => $scale->ulid, 'name' => $scale->name, 'is_system' => $scale->isSystem()];
    }

    /**
     * @param  BackupRefs  $refs
     * @return array<string, mixed>|null
     */
    protected function scaleRefById(?int $scaleId, array $refs): ?array
    {
        return $scaleId === null ? null : $this->scaleRef($refs['scalesById']->get($scaleId));
    }

    /**
     * @param  BackupRefs  $refs
     * @return array<string, mixed>|null
     */
    protected function scaleLevelRef(?int $scaleLevelId, array $refs): ?array
    {
        if ($scaleLevelId === null || ! isset($refs['scaleLevelIndex'][$scaleLevelId])) {
            return null;
        }

        return [
            'scale' => $this->scaleRef($refs['scaleLevelIndex'][$scaleLevelId]['scale']),
            'code' => $refs['scaleLevelIndex'][$scaleLevelId]['level']->code,
        ];
    }

    /**
     * @param  BackupRefs  $refs
     */
    protected function domainUlid(?int $domainId, array $refs): ?string
    {
        return $domainId === null ? null : $refs['domainsById']->get($domainId)?->ulid;
    }

    /**
     * @param  BackupRefs  $refs
     */
    protected function periodUlid(?int $periodId, array $refs): ?string
    {
        return $periodId === null ? null : $refs['academicPeriodsById']->get($periodId)?->ulid;
    }

    /**
     * @param  BackupRefs  $refs
     */
    protected function classUlidRef(?int $classId, array $refs): ?string
    {
        return $classId === null ? null : $refs['classesById']->get($classId)?->ulid;
    }

    /**
     * @param  BackupRefs  $refs
     */
    protected function authorEmail(?int $userId, array $refs): ?string
    {
        return $userId === null ? null : $refs['authorsById']->get($userId)?->email;
    }

    /**
     * @param  BackupRefs  $refs
     * @return array<string, mixed>|null
     */
    protected function instrumentTypeRef(?int $typeId, array $refs): ?array
    {
        $type = $typeId === null ? null : $refs['instrumentTypesById']->get($typeId);

        return $type === null ? null : ['ulid' => $type->ulid, 'code' => $type->code, 'is_system' => $type->isSystem()];
    }

    /** @return array<string, mixed> */
    protected function academicPeriodRow(AcademicPeriod $period): array
    {
        return [
            'ulid' => $period->ulid,
            'academic_year' => $period->academicYear->label,
            'academic_year_ulid' => $period->academicYear->ulid,
            'label' => $period->label,
            'kind' => $period->kind->value,
            'sequence' => $period->sequence,
            'starts_on' => $period->starts_on->toDateString(),
            'ends_on' => $period->ends_on->toDateString(),
            'status' => $period->status->value,
        ];
    }

    /** @return array<string, mixed> */
    protected function academicYearRow(AcademicYear $year): array
    {
        return [
            'ulid' => $year->ulid, 'label' => $year->label,
            'starts_on' => $year->starts_on->toDateString(), 'ends_on' => $year->ends_on->toDateString(),
            'status' => $year->status->value, 'country_code' => $year->country_code, 'region_code' => $year->region_code,
            // Schema v55 — o nível e a instituição: um ano do superior volta como superior.
            'education_level' => $year->education_level->value, 'institution_name' => $year->institution_name,
            // Schema v56 — a chave normalizada da instituição (a identidade do ano é nível + chave + designação).
            'institution_key' => $year->institution_key,
        ];
    }

    /** @return array<string, mixed> */
    protected function subjectRow(Subject $subject): array
    {
        return ['ulid' => $subject->ulid, 'name' => $subject->name, 'code' => $subject->code];
    }

    /** @return array<string, mixed> */
    protected function scaleRow(Scale $scale): array
    {
        return [
            'ulid' => $scale->ulid,
            'name' => $scale->name,
            'kind' => $scale->kind,
            'is_system' => $scale->isSystem(),
            'min_value' => $scale->min_value,
            'max_value' => $scale->max_value,
            'levels' => $scale->levels->map(fn (ScaleLevel $level): array => [
                'code' => $level->code,
                'label' => $level->label,
                'inovar_code' => $level->inovar_code,
                'sequence' => $level->sequence,
                'numeric_value' => $level->numeric_value,
                'normalized_value' => $level->normalized_value,
                'band_min_normalized' => $level->band_min_normalized,
                'band_max_normalized' => $level->band_max_normalized,
                'is_negative' => $level->is_negative,
            ])->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    protected function instrumentTypeRow(InstrumentType $type): array
    {
        return [
            'ulid' => $type->ulid,
            'name' => $type->name,
            'code' => $type->code,
            'is_system' => $type->isSystem(),
            'default_purpose' => $type->default_purpose,
            'is_active' => $type->is_active,
        ];
    }

    /**
     * @param  BackupRefs  $refs
     * @return array<string, mixed>
     */
    protected function domainRow(Domain $domain, array $refs): array
    {
        return [
            'ulid' => $domain->ulid,
            'name' => $domain->name,
            'code' => $domain->code,
            'subject' => $domain->subject?->name,
            // Schema v62 — a referência estável da disciplina: o nome não é único na conta.
            'subject_ulid' => $domain->subject?->ulid,
            'parent_domain_ulid' => $this->domainUlid($domain->parent_domain_id, $refs),
            'sequence' => $domain->sequence,
            'is_active' => $domain->is_active,
        ];
    }

    /** @return array<string, mixed> */
    protected function profileRow(AssessmentProfile $profile): array
    {
        return [
            'ulid' => $profile->ulid,
            'name' => $profile->name,
            'description' => $profile->description,
            'academic_year' => $profile->academicYear?->label,
            'academic_year_ulid' => $profile->academicYear?->ulid,
            'subject' => $profile->subject?->name,
            // Schema v62 — a referência estável da disciplina: o nome não é único na conta.
            'subject_ulid' => $profile->subject?->ulid,
            'grade_levels' => $profile->gradeLevels->pluck('grade_level')->all(),
            'is_institutional_template' => $profile->is_institutional_template,
            // Um perfil arquivado continua arquivado depois do restauro (schema v30).
            'archived_at' => $profile->archived_at?->toIso8601String(),
        ];
    }

    /**
     * @param  BackupRefs  $refs
     * @return array<string, mixed>
     */
    protected function profileVersionRow(AssessmentProfileVersion $version, array $refs): array
    {
        return [
            'ulid' => $version->ulid,
            'profile_ulid' => $version->profile->ulid,
            'version_number' => $version->version_number,
            'status' => $version->status->value,
            'is_current' => $refs['profilesById']->get($version->assessment_profile_id)?->current_version_id === $version->id,
            'scale' => $this->scaleRef($version->scale),
            'domain_weight_mode' => $version->domain_weight_mode,
            'period_result_mode' => $version->period_result_mode,
            'accumulated_mode' => $version->accumulated_mode,
            'absence_mode' => $version->absence_mode,
            'rounding_mode' => $version->rounding_mode,
            'rounding_scale' => $version->rounding_scale,
            'rounding_stage' => $version->rounding_stage,
            'minimum_rules' => $version->minimum_rules,
            'activated_at' => $version->activated_at?->toIso8601String(),
            'frozen_at' => $version->frozen_at?->toIso8601String(),
            'superseded_at' => $version->superseded_at?->toIso8601String(),
            'change_note' => $version->change_note,
        ];
    }

    /**
     * @param  BackupRefs  $refs
     * @return array<int, array<string, mixed>>
     */
    protected function profileVersionDomainRows(AssessmentProfileVersion $version, array $refs): array
    {
        return $version->domains->map(fn (ProfileVersionDomain $row): array => [
            'version_ulid' => $version->ulid,
            'domain_ulid' => $this->domainUlid($row->domain_id, $refs),
            'weight_percent' => $row->weight_percent,
            'sequence' => $row->sequence,
            'expected_element_count' => $row->expected_element_count,
            'minimum_element_count' => $row->minimum_element_count,
        ])->values()->all();
    }

    /**
     * @param  BackupRefs  $refs
     * @return array<int, array<string, mixed>>
     */
    protected function profileVersionPeriodRows(AssessmentProfileVersion $version, array $refs): array
    {
        return $version->periods->map(fn (ProfileVersionPeriod $row): array => [
            'version_ulid' => $version->ulid,
            'academic_period_ulid' => $this->periodUlid($row->academic_period_id, $refs),
            'is_cumulative' => $row->is_cumulative,
            'period_weight_percent' => $row->period_weight_percent,
            'contributes_to_accumulated' => $row->contributes_to_accumulated,
        ])->values()->all();
    }

    /**
     * @param  BackupRefs  $refs
     * @param  array<int, string>  $tones  class_id => the exporter's colour for the class (ClassIdentityTones)
     * @return array<string, mixed>
     */
    protected function classRow(SchoolClass $class, array $refs, array $tones = []): array
    {
        return [
            'ulid' => $class->ulid,
            'label' => $class->label,
            // Novo na v8. Sem ele uma turma de apoio restaurada voltava
            // silenciosamente a ser uma turma normal.
            'is_support_class' => $class->is_support_class,
            // Schema v62 — o ano de escolaridade da turma (7.º, 10.º…); sem ele a turma restaurada perdia-o.
            'grade_level' => $class->grade_level,
            'status' => $class->status->value,
            // Schema v62 — a data de arquivo: sem ela, uma turma arquivada voltava como ativa.
            'archived_at' => $class->archived_at?->toIso8601String(),
            // Schema v62 — a cor que o exportador deu à turma (cada professor tem a sua).
            'identity_tone' => $tones[$class->getKey()] ?? null,
            'academic_year' => $class->academicYear->label,
            'academic_year_ulid' => $class->academicYear->ulid,
            'subject' => $class->subject?->name,
            // Schema v62 — a referência estável da disciplina: o nome não é único na conta.
            'subject_ulid' => $class->subject?->ulid,
            'assessment_profile_version_ulid' => $class->assessment_profile_version_id === null
                ? null
                : $refs['profileVersionsById']->get($class->assessment_profile_version_id)?->ulid,
        ];
    }

    /**
     * @param  BackupRefs  $refs
     * @return array<string, mixed>
     */
    protected function instrumentRow(Instrument $instrument, array $refs): array
    {
        return [
            'ulid' => $instrument->ulid,
            'class_ulid' => $this->classUlidRef($instrument->class_id, $refs),
            'title' => $instrument->title,
            'status' => $instrument->status->value,
            'applied_on' => $instrument->applied_on->toDateString(),
            'academic_period_ulid' => $this->periodUlid($instrument->academic_period_id, $refs),
            'instrument_type' => $this->instrumentTypeRef($instrument->instrument_type_id, $refs),
            'purpose' => $instrument->purpose,
            'counts_toward_classification' => $instrument->counts_toward_classification,
            'total_points' => $instrument->total_points,
            'scale' => $this->scaleRefById($instrument->scale_id, $refs),
            'weight' => $instrument->weight,
            'allow_bonus' => $instrument->allow_bonus,
            // Schema v62 — as notas internas, a anulação (motivo, data e o estado a que a reversão volta) e a
            // data da correção concluída. Sem o estado anterior, reverter a anulação de um elemento restaurado
            // deixava-o sem estado.
            'internal_notes' => $instrument->internal_notes,
            'cancellation_reason' => $instrument->cancellation_reason,
            'cancelled_at' => $instrument->cancelled_at?->toIso8601String(),
            'status_before_cancellation' => $instrument->status_before_cancellation,
            'completed_at' => $instrument->completed_at?->toIso8601String(),
        ];
    }

    /**
     * @param  BackupRefs  $refs
     * @return array<string, mixed>
     */
    protected function instrumentGroupRow(InstrumentGroup $group, array $refs): array
    {
        return [
            'ulid' => $group->ulid,
            'instrument_ulid' => $refs['instrumentsById']->get($group->instrument_id)?->ulid,
            'label' => $group->label,
            'sequence' => $group->sequence,
        ];
    }

    /**
     * @param  BackupRefs  $refs
     * @return array<string, mixed>
     */
    protected function instrumentItemRow(InstrumentItem $item, array $refs): array
    {
        return [
            'ulid' => $item->ulid,
            'instrument_ulid' => $refs['instrumentsById']->get($item->instrument_id)?->ulid,
            'group_ulid' => $refs['instrumentGroupsById']->get($item->instrument_group_id)?->ulid,
            'code' => $item->code,
            'label' => $item->label,
            'sequence' => $item->sequence,
            'points_possible' => $item->points_possible,
            'scoring_mode' => $item->scoring_mode,
            'scale' => $this->scaleRefById($item->scale_id, $refs),
            'is_bonus' => $item->is_bonus,
            'source_group_label' => $item->source_group_label,
            'criterion_note' => $item->criterion_note,
        ];
    }

    /**
     * Schema v13 — never carries `id`, `organization_id`, `instrument_id`
     * or `lock_version`: only the destination's own install may assign
     * those, and `lock_version` in particular is this table's own
     * optimistic-lock counter, never something a backup transports (see
     * `ResultsAnalysisNote` docblock).
     *
     * @param  BackupRefs  $refs
     * @return array<string, mixed>
     */
    protected function resultsAnalysisNoteRow(ResultsAnalysisNote $note, array $refs): array
    {
        return [
            'ulid' => $note->ulid,
            'context_kind' => $note->context_kind,
            'instrument_ulid' => $refs['instrumentsById']->get($note->instrument_id)?->ulid,
            'body' => $note->body,
            'created_at' => $note->created_at?->toIso8601String(),
            'updated_at' => $note->updated_at?->toIso8601String(),
            'created_by_email' => $this->authorEmail($note->created_by, $refs),
            'updated_by_email' => $this->authorEmail($note->updated_by, $refs),
        ];
    }

    /**
     * Schema v23 — never carries `id`, `organization_id`, `instrument_id`,
     * `enrollment_id` or `lock_version`: the instrument and the enrolment travel
     * as their ulids, and `lock_version` is this installation's own
     * optimistic-lock counter. Text about a child: only ever the body.
     *
     * @param  BackupRefs  $refs
     * @return array<string, mixed>
     */
    protected function instrumentStudentCommentRow(InstrumentStudentComment $comment, array $refs): array
    {
        return [
            'ulid' => $comment->ulid,
            'instrument_ulid' => $refs['instrumentsById']->get($comment->instrument_id)?->ulid,
            'enrollment_ulid' => $comment->enrollment?->ulid,
            'body' => $comment->body,
            'created_at' => $comment->created_at?->toIso8601String(),
            'updated_at' => $comment->updated_at?->toIso8601String(),
            'created_by_email' => $this->authorEmail($comment->created_by, $refs),
            'updated_by_email' => $this->authorEmail($comment->updated_by, $refs),
        ];
    }

    /**
     * Schema v14 — never carries `id`, `organization_id`, `class_id`,
     * `author_id`, `lock_version` or `deleted_at`. The class travels as its
     * ulid and the author as the exporter's email: the importer only restores
     * an entry whose email is the account confirming the import (the notebook
     * is private to its author), and `lock_version` is this installation's own
     * optimistic-lock counter (see `ClassNotebookEntry`).
     *
     * @param  BackupRefs  $refs
     * @return array<string, mixed>
     */
    protected function classNotebookEntryRow(ClassNotebookEntry $entry, array $refs): array
    {
        return [
            'ulid' => $entry->ulid,
            'class_ulid' => $this->classUlidRef($entry->class_id, $refs),
            'author_email' => $this->authorEmail($entry->author_id, $refs),
            'title' => $entry->title,
            'body' => $entry->body,
            'is_pinned' => $entry->is_pinned,
            'created_at' => $entry->created_at?->toIso8601String(),
            'updated_at' => $entry->updated_at?->toIso8601String(),
            'edited_at' => $entry->edited_at?->toIso8601String(),
        ];
    }

    /**
     * Schema v17 — never carries `id`, `organization_id`, `user_id` or
     * `class_id`. The owner travels as the exporter's email (every row here is
     * the exporter's own) and the optional class as its ulid, `null` when the
     * activity has none or the export does not carry that class.
     *
     * @param  BackupRefs  $refs
     * @return array<string, mixed>
     */
    protected function timetableActivityRow(TimetableActivity $activity, User $owner, array $refs): array
    {
        return [
            'ulid' => $activity->ulid,
            'author_email' => $owner->email,
            'kind' => $activity->kind->value,
            'title' => $activity->title,
            'class_ulid' => $this->classUlidRef($activity->class_id, $refs),
            'day_of_week' => $activity->day_of_week,
            'starts_at' => substr($activity->starts_at, 0, 5),
            'ends_at' => substr($activity->ends_at, 0, 5),
            'starts_on' => $activity->starts_on?->toDateString(),
            'ends_on' => $activity->ends_on?->toDateString(),
            'numbering_enabled' => $activity->numbering_enabled,
            'numbering_start' => $activity->numbering_start,
            // Schema v34 (E13, incremento D): a support's modality, place and
            // participants with their entry and exit dates.
            'modality' => $activity->modality?->value,
            'location' => $activity->location,
            'participants' => $activity->participants
                ->sortBy('id')
                ->map(fn (TimetableActivityParticipant $participant): array => [
                    'student' => $this->supportStudentBlock($participant->student),
                    'starts_on' => $participant->starts_on->toDateString(),
                    'ends_on' => $participant->ends_on?->toDateString(),
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * Schema v34 — a support student as it travels in the file: ulid, pseudonym
     * and (while the exporter may still read it) the identification they chose.
     *
     * @return array{ulid: string, pseudonym_code: string, display_name: string|null, birth_date: string|null}
     */
    protected function supportStudentBlock(Student $student): array
    {
        return [
            'ulid' => $student->ulid,
            'pseudonym_code' => $student->pseudonym_code,
            'display_name' => isset($this->readableSupportStudents[$student->getKey()]) ? $student->identity?->display_name : null,
            // Schema v62 — the date of birth, under the same rule as the name.
            'birth_date' => isset($this->readableSupportStudents[$student->getKey()]) ? $student->identity?->birth_date?->toDateString() : null,
        ];
    }

    /**
     * Schema v33 (E13) — the exporter's own accompaniments. Never carries `id`,
     * `organization_id`, `user_id`, `student_id`, `assigned_by` nor `ended_by`: the
     * professional travels as the exporter's email, the student as a block with
     * its ulid, pseudonym and identification.
     *
     * THE IDENTIFICATION TRAVELS ONLY WHILE THE EXPORTER MAY STILL READ IT: the
     * accompaniment is in force, or the student is in one of the exporter's classes
     * (in which case it is already in `students`). A finished accompaniment of a
     * student the exporter no longer reaches carries the pseudonym alone (D8,
     * minimisation) — the same rule the list «Alunos acompanhados» follows.
     *
     * `purpose` and `shared_note` are the exporter's own writing and travel as
     * plain text in the file, exactly like the student's name does: the file is
     * the account holder's own data, and the pipeline's secret scanner and the
     * zip's handling are unchanged. Nobody else's reach this file.
     *
     * @param  Collection<int, Accompaniment>  $accompaniments
     * @param  Collection<int, Student>  $students  the students of the exporter's classes
     * @return array<int, array<string, mixed>>
     */
    protected function accompanimentRows(Collection $accompaniments, Collection $students, User $user): array
    {
        $inClasses = $students->pluck('id')->flip();

        return $accompaniments->map(function (Accompaniment $accompaniment) use ($inClasses, $user): array {
            $student = $accompaniment->student;
            $identifiable = $accompaniment->isCurrent() || $inClasses->has($accompaniment->student_id);

            return [
                'ulid' => $accompaniment->ulid,
                'professional_email' => $user->email,
                'student' => [
                    'ulid' => $student->ulid,
                    'pseudonym_code' => $student->pseudonym_code,
                    'display_name' => $identifiable ? $student->identity?->display_name : null,
                    // Schema v62 — the date of birth, under the same rule as the name.
                    'birth_date' => $identifiable ? $student->identity?->birth_date?->toDateString() : null,
                ],
                // The principal one (the first of the list) — kept for readers of a backup ≤44.
                'responsibility' => $accompaniment->responsibility->value,
                // Schema v45 — every responsibility of the accompaniment, in the vocabulary's order.
                'responsibilities' => $accompaniment->responsibilityValues(),
                'starts_on' => $accompaniment->starts_on->toDateString(),
                'ends_on' => $accompaniment->ends_on?->toDateString(),
                'ended_at' => $accompaniment->ended_at?->toIso8601String(),
                'purpose' => $accompaniment->purpose,
                'shared_note' => $accompaniment->shared_note,
                // Schema v35 (E13, incremento F).
                'measures' => $accompaniment->measures->map(fn (Intervention $measure): array => $this->anchoredMeasureRow($measure))->values()->all(),
            ];
        })->values()->all();
    }

    /**
     * Schema v35 (E13, incremento F) — a measure anchored on the student in one of the
     * exporter's accompaniments. Never `id`, `organization_id`, `student_id`,
     * `accompaniment_id` nor the named responsible professionals (destination state);
     * the subjects travel by ulid, the reviews nested, oldest first.
     *
     * @return array<string, mixed>
     */
    protected function anchoredMeasureRow(Intervention $measure): array
    {
        return [
            'ulid' => $measure->ulid,
            'intervention_type' => $measure->intervention_type?->value,
            'intervention_type_label' => $measure->intervention_type_label,
            'purpose' => $measure->purpose?->value,
            'motive_code' => $measure->motive_code,
            'motive_label' => $measure->motive_label,
            'strategy_code' => $measure->strategy_code,
            'strategy_label' => $measure->strategy_label,
            'objective' => $measure->objective,
            'frequency' => $measure->frequency,
            'tracking_indicator' => $measure->tracking_indicator,
            'application_context' => $measure->application_context,
            'class_guidance' => $measure->class_guidance,
            // Schema v50 (EE06) — the content of a curricular adaptation.
            'curricular_changes' => $measure->curricular_changes,
            'curricular_expectations' => $measure->curricular_expectations,
            'curricular_assessment' => $measure->curricular_assessment,
            'title' => $measure->title,
            'description' => $measure->description,
            'status' => $measure->status->value,
            'started_on' => $measure->started_on->toDateString(),
            'expected_end_on' => $measure->expected_end_on?->toDateString(),
            'review_on' => $measure->review_on?->toDateString(),
            'concluded_on' => $measure->concluded_on?->toDateString(),
            'support_measure_level' => $measure->support_measure_level?->value,
            'support_measure_code' => $measure->support_measure_code?->value,
            'evaluation_adaptation_code' => $measure->evaluation_adaptation_code?->value,
            'legal_mapping_source' => $measure->legal_mapping_source?->value,
            'legal_framework_code' => $measure->legal_framework_code,
            'support_measures' => $measure->supportMeasures->map(fn (InterventionSupportMeasure $pair): array => [
                'level' => $pair->support_measure_level->value,
                'code' => $pair->support_measure_code->value,
                'legal_mapping_source' => $pair->legal_mapping_source?->value,
                'legal_framework_code' => $pair->legal_framework_code,
            ])->values()->all(),
            'subject_ulids' => $measure->subjects->pluck('ulid')->sort()->values()->all(),
            'created_by_email' => $measure->creator?->email,
            'reviews' => $measure->reviews->sortBy([['reviewed_on', 'asc'], ['id', 'asc']])->map(fn (InterventionReview $review): array => [
                'ulid' => $review->ulid,
                'reviewed_on' => $review->reviewed_on->toDateString(),
                'effectiveness' => $review->effectiveness?->value,
                'implementation' => $review->implementation?->value,
                'adequacy' => $review->adequacy?->value,
                'decision' => $review->decision?->value,
                'notes' => $review->notes,
            ])->values()->all(),
        ];
    }

    /**
     * Schema v19 — never carries `id`, `organization_id`, `user_id`,
     * `timetable_activity_id`, `class_id` or `academic_year_id`. The owner
     * travels as the exporter's email, the activity as its ulid (`null` when
     * the block no longer exists: the session keeps the copy it carries, which
     * is what identifies it) and the optional class as its ulid.
     *
     * @param  BackupRefs  $refs
     * @return array<string, mixed>
     */
    protected function timetableActivitySessionRow(TimetableActivitySession $session, User $owner, array $refs): array
    {
        return [
            'ulid' => $session->ulid,
            'author_email' => $owner->email,
            'activity_ulid' => $session->activity?->ulid,
            'activity_kind' => $session->activity_kind,
            'activity_title' => $session->activity_title,
            'class_ulid' => $this->classUlidRef($session->class_id, $refs),
            'occurs_on' => $session->occurs_on->toDateString(),
            'starts_at' => substr($session->starts_at, 0, 5),
            'ends_at' => substr($session->ends_at, 0, 5),
            'summary' => $session->summary,
            'status' => $session->status->value,
            'sequence_number' => $session->session_number,
            // Schema v34 (E13, incremento D): the intervention diary. Per-student
            // lines are the exporter's own writing about their own sessions; the
            // measures link travels by ulid and is restored only where the measure
            // exists.
            'duration_minutes' => $session->duration_minutes,
            'next_steps' => $session->next_steps,
            'share_next_steps' => $session->share_next_steps,
            'not_held_reason' => $session->not_held_reason?->value,
            'rescheduled_from_ulid' => $session->rescheduledFrom?->ulid,
            'intervention_ulids' => $session->interventions->pluck('ulid')->sort()->values()->all(),
            'participants' => $session->participants
                ->sortBy('id')
                ->map(fn (TimetableActivitySessionParticipant $participant): array => [
                    'student' => $this->supportStudentBlock($participant->student),
                    'presence' => $participant->presence->value,
                    'observation' => $participant->observation,
                    'share' => $participant->share_with_class_teachers,
                    // Schema v37: the qualitative appraisal, only when there is one.
                    ...($participant->appraisal === null ? [] : ['appraisal' => $participant->appraisal->value]),
                ])
                ->values()
                ->all(),
            // Schema v37: the session's diary tags, only when it has any — the system ones by
            // their stable code, the exporter's own by ulid (carried in `diary_tags`).
            ...($session->tags->isEmpty() ? [] : [
                'system_tag_codes' => array_values($session->tags->filter(fn (DiaryTag $tag): bool => $tag->isSystem())->pluck('code')->all()),
                'tag_ulids' => array_values($session->tags->reject(fn (DiaryTag $tag): bool => $tag->isSystem())->pluck('ulid')->all()),
            ]),
        ];
    }

    /**
     * @param  BackupRefs  $refs
     * @return array<int, array<string, mixed>>
     */
    protected function itemDomainAllocationRows(InstrumentItem $item, array $refs): array
    {
        return $item->domainAllocations->map(fn (ItemDomainAllocation $allocation): array => [
            'item_ulid' => $item->ulid,
            'domain_ulid' => $this->domainUlid($allocation->domain_id, $refs),
            'allocation_percent' => $allocation->allocation_percent,
        ])->values()->all();
    }

    /**
     * @param  BackupRefs  $refs
     * @return array<string, mixed>
     */
    protected function studentItemScoreRow(StudentItemScore $score, array $refs): array
    {
        return [
            'item_ulid' => $score->item->ulid,
            'enrollment_ulid' => $score->enrollment?->ulid,
            'result_state' => $score->result_state->value,
            'points_earned' => $score->points_earned,
            'scale_level' => $this->scaleLevelRef($score->scale_level_id, $refs),
            'state_reason' => $score->state_reason,
            'assessed_at' => $score->assessed_at?->toIso8601String(),
            'assessed_by_email' => $this->authorEmail($score->assessed_by, $refs),
        ];
    }

    /**
     * @param  BackupRefs  $refs
     * @return array<string, mixed>
     */
    protected function classificationRow(Classification $classification, array $refs): array
    {
        return [
            'ulid' => $classification->ulid,
            'enrollment_ulid' => $classification->enrollment?->ulid,
            'academic_period_ulid' => $this->periodUlid($classification->academic_period_id, $refs),
            'assessment_profile_version_ulid' => $refs['profileVersionsById']->get($classification->assessment_profile_version_id)?->ulid,
            'scope' => $classification->scope->value,
            'status' => $classification->status->value,
            'proposed_normalized_value' => $classification->proposed_normalized_value,
            'proposed_value' => $classification->proposed_value,
            'proposed_scale_level' => $this->scaleLevelRef($classification->proposed_scale_level_id, $refs),
            'final_value' => $classification->final_value,
            'final_scale_level' => $this->scaleLevelRef($classification->final_scale_level_id, $refs),
            'override_reason' => $classification->override_reason,
            'overridden_by_email' => $this->authorEmail($classification->overridden_by, $refs),
            'overridden_at' => $classification->overridden_at?->toIso8601String(),
            'confirmed_by_email' => $this->authorEmail($classification->confirmed_by, $refs),
            'confirmed_at' => $classification->confirmed_at?->toIso8601String(),
            'published_at' => $classification->published_at?->toIso8601String(),
            'superseded_by_ulid' => $classification->superseded_by_id === null
                ? null
                : $refs['classificationsById']->get($classification->superseded_by_id)?->ulid,
            // Schema v20 — the other end of the chain and the four facts of a
            // rectification. The previous row is always among the exported ones:
            // a cell's whole chain belongs to one class.
            'rectifies_ulid' => $classification->rectifies_id === null
                ? null
                : $refs['classificationsById']->get($classification->rectifies_id)?->ulid,
            'rectification_reason' => $classification->rectification_reason?->value,
            'rectification_note' => $classification->rectification_note,
            'rectified_by_email' => $this->authorEmail($classification->rectified_by, $refs),
            'rectified_at' => $classification->rectified_at?->toIso8601String(),
        ];
    }

    /**
     * @param  BackupRefs  $refs
     * @return array<string, mixed>
     */
    protected function selfAssessmentTemplateRow(SelfAssessmentTemplate $template, array $refs): array
    {
        return [
            'ulid' => $template->ulid,
            'name' => $template->name,
            'is_active' => $template->is_active,
            'assessment_profile_version_ulid' => $refs['profileVersionsById']->get($template->assessment_profile_version_id)?->ulid,
            'class_ulid' => $this->classUlidRef($template->class_id, $refs),
        ];
    }

    /**
     * @param  BackupRefs  $refs
     * @return array<string, mixed>
     */
    protected function selfAssessmentQuestionRow(SelfAssessmentQuestion $question, array $refs): array
    {
        return [
            'template_ulid' => $refs['selfAssessmentTemplatesById']->get($question->self_assessment_template_id)?->ulid,
            'role' => $question->role?->value,
            'prompt' => $question->prompt,
            'answer_kind' => $question->answer_kind,
            'domain_ulid' => $this->domainUlid($question->domain_id, $refs),
            'scale' => $this->scaleRefById($question->scale_id, $refs),
            'sequence' => $question->sequence,
        ];
    }

    /**
     * @param  BackupRefs  $refs
     * @return array<string, mixed>
     */
    protected function selfAssessmentRow(SelfAssessment $selfAssessment, array $refs): array
    {
        return [
            'ulid' => $selfAssessment->ulid,
            'enrollment_ulid' => $selfAssessment->enrollment?->ulid,
            'academic_period_ulid' => $this->periodUlid($selfAssessment->academic_period_id, $refs),
            'template_ulid' => $refs['selfAssessmentTemplatesById']->get($selfAssessment->self_assessment_template_id)?->ulid,
            'status' => $selfAssessment->status->value,
            'filled_by' => $selfAssessment->filled_by->value,
            'reflection' => $selfAssessment->reflection,
            'submitted_at' => $selfAssessment->submitted_at?->toIso8601String(),
            'reviewed_at' => $selfAssessment->reviewed_at?->toIso8601String(),
            'reviewed_by_email' => $this->authorEmail($selfAssessment->reviewed_by, $refs),
        ];
    }

    /**
     * @param  BackupRefs  $refs
     * @return array<string, mixed>
     */
    protected function selfAssessmentResponseRow(SelfAssessmentResponse $response, array $refs): array
    {
        $question = $refs['selfAssessmentQuestionsById']->get($response->self_assessment_question_id);

        return [
            'self_assessment_ulid' => $refs['selfAssessmentsById']->get($response->self_assessment_id)?->ulid,
            'question_role' => $question?->role?->value,
            'question_sequence' => $question?->sequence,
            'scale_level' => $this->scaleLevelRef($response->scale_level_id, $refs),
            // The number written on a scale without levels, as the decimal string
            // it is stored as — null when the answer is a level or a text.
            'numeric_value' => $response->numeric_value === null ? null : (string) $response->numeric_value,
            'text_value' => $response->text_value,
            'boolean_value' => $response->boolean_value,
        ];
    }

    /**
     * @param  BackupRefs  $refs
     * @return array<string, mixed>
     */
    protected function interimAssessmentRow(InterimAssessment $interim, array $refs): array
    {
        return [
            'ulid' => $interim->ulid,
            'class_ulid' => $this->classUlidRef($interim->class_id, $refs),
            'academic_period_ulid' => $this->periodUlid($interim->academic_period_id, $refs),
            'name' => $interim->name,
            'reference_date' => $interim->reference_date->toDateString(),
            'note' => $interim->note,
            'snapshot_version' => $interim->snapshot_version,
            'snapshot' => $interim->snapshot,
            'snapshot_hash' => $interim->snapshot_hash,
            'created_by_email' => $this->authorEmail($interim->created_by, $refs),
        ];
    }

    /**
     * Schema v25 — a saved Pauta. The payload and its hash travel exactly as stored: the
     * restore verifies the hash and never rebuilds the sheet. The Excel of an export
     * (`file_*`) does not travel: only the record does.
     *
     * @param  array{sheets: Collection<int, string>, interims: Collection<int, string>, moments: Collection<int, string>, blocks: array<string, string>}  $momentRefs
     * @param  BackupRefs  $refs
     * @return array<string, mixed>
     */
    protected function evaluationSheetExportRow(EvaluationSheetExport $sheet, array $momentRefs, array $refs): array
    {
        return [
            'ulid' => $sheet->ulid,
            'class_ulid' => $this->classUlidRef($sheet->class_id, $refs),
            'academic_period_ulid' => $this->periodUlid($sheet->academic_period_id, $refs),
            'scope' => $sheet->scope->value,
            'interim_assessment_ulid' => $sheet->interim_assessment_id === null ? null : $momentRefs['interims']->get($sheet->interim_assessment_id),
            'adapter' => $sheet->adapter,
            'moment_label' => $sheet->moment_label,
            'effective_at' => $sheet->effective_at?->toDateString(),
            // Schema v28 — the interval of a custom moment's reading; both null on every other Pauta.
            'interval_starts_on' => $sheet->interval_starts_on?->toDateString(),
            'interval_ends_on' => $sheet->interval_ends_on?->toDateString(),
            // The payload travels in its own block of the zip (`packSheetBlocks`); the row says where.
            'payload_block' => $momentRefs['blocks'][$sheet->ulid] ?? null,
            'payload_hash' => $sheet->payload_hash,
            'exported_with_warnings' => (bool) $sheet->exported_with_warnings,
            'warning_count' => (int) $sheet->warning_count,
            'exported_by_email' => $this->authorEmail($sheet->exported_by, $refs),
            'exported_at' => $sheet->exported_at->toIso8601String(),
        ];
    }

    /**
     * Schema v25 — a consolidation moment: the header of a saved reading (two Pautas, or one
     * interim assessment), its basis and its place in a chain of versions. The rectification
     * reason (and, from v26, the annulment reason) is the teacher's own text and travels like the
     * reasons of the classification rectifications. Nothing here is a result.
     *
     * @param  array{sheets: Collection<int, string>, interims: Collection<int, string>, moments: Collection<int, string>, blocks: array<string, string>}  $momentRefs
     * @param  BackupRefs  $refs
     * @return array<string, mixed>
     */
    protected function assessmentMomentRow(AssessmentMoment $moment, array $momentRefs, array $refs): array
    {
        return [
            'ulid' => $moment->ulid,
            'class_ulid' => $this->classUlidRef($moment->class_id, $refs),
            'academic_period_ulid' => $this->periodUlid($moment->academic_period_id, $refs),
            'kind' => $moment->kind->value,
            'label' => $moment->label,
            'reference_date' => $moment->reference_date->toDateString(),
            'interval_starts_on' => $moment->interval_starts_on->toDateString(),
            'interval_ends_on' => $moment->interval_ends_on->toDateString(),
            'origin' => $moment->origin->value,
            'period_sheet_ulid' => $moment->period_sheet_id === null ? null : $momentRefs['sheets']->get($moment->period_sheet_id),
            'accumulated_sheet_ulid' => $moment->accumulated_sheet_id === null ? null : $momentRefs['sheets']->get($moment->accumulated_sheet_id),
            'interim_assessment_ulid' => $moment->interim_assessment_id === null ? null : $momentRefs['interims']->get($moment->interim_assessment_id),
            'assessment_profile_version_ulid' => $moment->assessment_profile_version_id === null
                ? null
                : $refs['profileVersionsById']->get($moment->assessment_profile_version_id)?->ulid,
            'basis' => $moment->basis,
            'basis_hash' => $moment->basis_hash,
            // Schema v27 — the year-final's continuous assessment (Quadro Síntese), frozen; null elsewhere.
            'synthesis' => $moment->synthesis,
            'synthesis_hash' => $moment->synthesis_hash,
            // Schema v52 (M5) — the class statistics reading frozen at consolidation, in the shape of an interim snapshot; null before.
            'statistics' => $moment->statistics,
            'statistics_hash' => $moment->statistics_hash,
            'version' => (int) $moment->version,
            'root_ulid' => $moment->root_id === null ? null : $momentRefs['moments']->get($moment->root_id),
            'rectifies_ulid' => $moment->rectifies_id === null ? null : $momentRefs['moments']->get($moment->rectifies_id),
            'rectification_reason' => $moment->rectification_reason,
            'status' => $moment->status->value,
            'superseded_at' => $moment->superseded_at?->toIso8601String(),
            // Schema v26 — the annulment: when, by whom (an email, like `confirmed_by_email`) and why.
            'annulled_at' => $moment->annulled_at?->toIso8601String(),
            'annulled_by_email' => $this->authorEmail($moment->annulled_by, $refs),
            'annulment_reason' => $moment->annulment_reason,
            'confirmed_by_email' => $this->authorEmail($moment->confirmed_by, $refs),
            'confirmed_at' => $moment->confirmed_at->toIso8601String(),
        ];
    }

    /**
     * @param  BackupRefs  $refs
     * @return array<string, mixed>
     */
    protected function evidenceRecordRow(EvidenceRecord $record, array $refs): array
    {
        return [
            'ulid' => $record->ulid,
            'class_ulid' => $this->classUlidRef($record->class_id, $refs),
            'enrollment_ulid' => $record->enrollment?->ulid,
            'academic_period_ulid' => $this->periodUlid($record->academic_period_id, $refs),
            'domain_ulid' => $this->domainUlid($record->domain_id, $refs),
            'quick_rating_scale_level' => $this->scaleLevelRef($record->quick_rating_scale_level_id, $refs),
            'occurred_at' => $record->occurred_at->toIso8601String(),
            'kind' => $record->kind->value,
            'description' => $record->description,
            'activity_include_in_report' => $record->activity_include_in_report,
            'homework_status' => $record->homework_status?->value,
            'participation_level' => $record->participation_level?->value,
            'activity_evaluation' => $record->activity_evaluation?->value,
            'disciplinary_severity' => $record->disciplinary_severity?->value,
            // Schema v57 — how the grade reads: null = the 2026-08 labels, '2026-12' = the new G2.
            'severity_scheme' => $record->severity_scheme,
            // Schema v57 (Fase 1 dos registos) — the reason of an unavailable equipment, the KEYS
            // of the quick phrases (never text), the lesson it was written from (null when that
            // lesson does not travel) and the materials of the situation, with the label they had.
            'unavailability_reason' => $record->unavailability_reason?->value,
            'quick_phrases' => $record->quick_phrases,
            'lesson_ulid' => $this->lessonUlidRef($record->lesson_id, $refs),
            'materials' => $record->materials->map(fn (EvidenceRecordMaterial $material): array => [
                'material_key' => $material->material_key,
                'label' => $material->label,
            ])->values()->all(),
            'created_by_email' => $this->authorEmail($record->created_by, $refs),
        ];
    }

    /**
     * @param  BackupRefs  $refs
     * @return array<string, mixed>
     */
    protected function interventionRow(Intervention $intervention, array $refs): array
    {
        return [
            'ulid' => $intervention->ulid,
            'created_batch_ulid' => $intervention->created_batch_ulid,
            'class_ulid' => $this->classUlidRef($intervention->class_id, $refs),
            'enrollment_ulid' => $intervention->enrollment?->ulid,
            'participant_enrollment_ulids' => $intervention->participants->pluck('ulid')->values()->all(),
            'academic_period_ulid' => $this->periodUlid($intervention->academic_period_id, $refs),
            'domain_ulid' => $this->domainUlid($intervention->domain_id, $refs),
            'target_type' => $intervention->target_type->value,
            'intervention_type' => $intervention->intervention_type,
            'motive_code' => $intervention->motive_code,
            'motive_label' => $intervention->motive_label,
            'strategy_code' => $intervention->strategy_code,
            'strategy_label' => $intervention->strategy_label,
            'objective' => $intervention->objective,
            'domain_relation' => $intervention->domain_relation,
            'title' => $intervention->title,
            'description' => $intervention->description,
            'description_source' => $intervention->description_source,
            'status' => $intervention->status->value,
            'started_on' => $intervention->started_on->toDateString(),
            'expected_end_on' => $intervention->expected_end_on?->toDateString(),
            'concluded_on' => $intervention->concluded_on?->toDateString(),
            'review_on' => $intervention->review_on?->toDateString(),
            'available_for_reports' => $intervention->available_for_reports,
            // Schema v62 — «destacar no relatório»: sem ele a estratégia restaurada deixava de ser citada nos relatórios.
            'include_in_report' => $intervention->include_in_report,
            // Schema v62 — o que o formulário da estratégia regista e as medidas ancoradas já levavam.
            'intervention_type_label' => $intervention->intervention_type_label,
            'purpose' => $intervention->purpose?->value,
            'frequency' => $intervention->frequency,
            'tracking_indicator' => $intervention->tracking_indicator,
            'origin' => $intervention->origin?->value,
            'support_measure_level' => $intervention->support_measure_level,
            'support_measure_code' => $intervention->support_measure_code,
            'evaluation_adaptation_code' => $intervention->evaluation_adaptation_code,
            'legal_mapping_source' => $intervention->legal_mapping_source,
            // The version of the law the framing was decided under. Exported
            // because a backup that loses it turns a stamped record back into
            // one that can only be dated — which is the safeguard, gone.
            'legal_framework_code' => $intervention->legal_framework_code,
            'support_measures' => $intervention->supportMeasures->map(fn (InterventionSupportMeasure $measure) => [
                'level' => $measure->support_measure_level->value,
                'code' => $measure->support_measure_code->value,
                'legal_mapping_source' => $measure->legal_mapping_source?->value,
                'legal_framework_code' => $measure->legal_framework_code,
            ])->values()->all(),
            // Schema v50 (EE06) — the content of a curricular adaptation.
            'curricular_changes' => $intervention->curricular_changes,
            'curricular_expectations' => $intervention->curricular_expectations,
            'curricular_assessment' => $intervention->curricular_assessment,
            'created_by_email' => $this->authorEmail($intervention->created_by, $refs),
        ];
    }

    /**
     * @param  array<string, mixed>  $momentRefs
     * @param  BackupRefs  $refs
     * @return array<string, mixed>
     */
    protected function readingAnchorRow(InterventionReadingAnchor $anchor, array $momentRefs, array $refs): array
    {
        return [
            'ulid' => $anchor->ulid,
            'measure_ulid' => $refs['interventionsById']->get($anchor->intervention_id)?->ulid,
            'source_kind' => $anchor->source_kind->value,
            'moment_ulid' => $anchor->assessment_moment_id === null ? null : ($momentRefs['moments'][$anchor->assessment_moment_id] ?? null),
            'domain_ulid' => $this->domainUlid($anchor->domain_id, $refs),
            'criterion' => $anchor->criterion->value,
            'read_on' => $anchor->read_on->toDateString(),
            'basis' => $anchor->basis,
            'student_values' => $anchor->student_values,
            'created_at' => $anchor->created_at?->toIso8601String(),
            'created_by_email' => $this->authorEmail($anchor->created_by, $refs),
        ];
    }

    /**
     * @param  BackupRefs  $refs
     * @return array<string, mixed>
     */
    protected function interventionReviewRow(InterventionReview $review, array $refs): array
    {
        return [
            'ulid' => $review->ulid,
            'intervention_ulid' => $refs['interventionsById']->get($review->intervention_id)?->ulid,
            'reviewed_on' => $review->reviewed_on->toDateString(),
            'effectiveness' => $review->effectiveness?->value,
            // v31: three optional, independent elements of a review. The grounds
            // of a decision are `notes`, which already travels.
            'implementation' => $review->implementation?->value,
            'adequacy' => $review->adequacy?->value,
            'decision' => $review->decision?->value,
            'notes' => $review->notes,
            'reviewed_by_email' => $this->authorEmail($review->reviewed_by, $refs),
        ];
    }

    /**
     * @param  BackupRefs  $refs
     * @return array<string, mixed>
     */
    protected function reportRow(Report $report, array $refs): array
    {
        return [
            'ulid' => $report->ulid,
            'type' => $report->type,
            'title' => $report->title,
            'tone' => $report->tone,
            'scope_kind' => $report->scope_kind,
            'scope_label' => $report->scope_label,
            'starts_on' => $report->starts_on?->toDateString(),
            'ends_on' => $report->ends_on?->toDateString(),
            'class_ulid' => $this->classUlidRef($report->class_id, $refs),
            'enrollment_ulid' => $report->enrollment?->ulid,
            'academic_year' => $report->academicYear?->label,
            'academic_year_ulid' => $report->academicYear?->ulid,
            'academic_period_ulid' => $this->periodUlid($report->academic_period_id, $refs),
            'interim_assessment_ulid' => $report->interimAssessment?->ulid,
            // Schema v52 (M5) — the version of the consolidated moment a historical report rests on.
            'assessment_moment_ulid' => $report->assessmentMoment?->ulid,
            'document' => $report->document,
            'document_version' => $report->document_version,
            'document_hash' => $report->document_hash,
            'finalized_at' => $report->finalized_at?->toIso8601String(),
            'finalized_by_email' => $this->authorEmail($report->finalized_by, $refs),
            'created_by_email' => $this->authorEmail($report->created_by, $refs),
            'based_on_report_ulid' => $report->based_on_report_id === null
                ? null
                : $refs['reportsById']->get($report->based_on_report_id)?->ulid,
            'template_key' => $report->template_key,
            'template_snapshot' => $report->template_snapshot,
        ];
    }

    /**
     * @param  BackupRefs  $refs
     * @return array<string, mixed>
     */
    protected function classGroupRow(ClassGroup $group, array $refs): array
    {
        return [
            'ulid' => $group->ulid,
            'class_ulid' => $this->classUlidRef($group->class_id, $refs),
            'label' => $group->label,
            'position' => $group->position,
            'archived_at' => $group->archived_at?->toIso8601String(),
        ];
    }

    /**
     * @param  BackupRefs  $refs
     * @return array<string, mixed>
     */
    protected function classGroupMembershipRow(ClassGroupMembership $membership, array $refs): array
    {
        return [
            'ulid' => $membership->ulid,
            'class_group_ulid' => $this->classGroupUlidRef($membership->class_group_id, $refs),
            'enrollment_ulid' => $membership->enrollment?->ulid,
            'effective_from' => $membership->effective_from->toDateString(),
            'effective_until' => $membership->effective_until?->toDateString(),
        ];
    }

    /**
     * @param  BackupRefs  $refs
     * @return array<string, mixed>
     */
    protected function recurringLessonSlotRow(RecurringLessonSlot $slot, array $refs): array
    {
        return [
            'ulid' => $slot->ulid,
            'class_ulid' => $this->classUlidRef($slot->class_id, $refs),
            'class_group_ulid' => $this->classGroupUlidRef($slot->class_group_id, $refs),
            'day_of_week' => $slot->day_of_week,
            'starts_at' => $slot->starts_at,
            'ends_at' => $slot->ends_at,
            'starts_on' => $slot->starts_on?->toDateString(),
            'ends_on' => $slot->ends_on?->toDateString(),
            'split_lesson_key' => $slot->split_lesson_key,
        ];
    }

    /**
     * No ulid of its own — see `CancelledLessonOccurrence`'s own docblock
     * for why: it is never reachable through a URL or a screen.
     *
     * @param  BackupRefs  $refs
     * @return array<string, mixed>
     */
    protected function cancelledLessonOccurrenceRow(CancelledLessonOccurrence $occurrence, array $refs): array
    {
        return [
            'class_ulid' => $this->classUlidRef($occurrence->class_id, $refs),
            'class_group_ulid' => $this->classGroupUlidRef($occurrence->class_group_id, $refs),
            'recurring_lesson_slot_ulid' => $this->recurringLessonSlotUlidRef($occurrence->recurring_lesson_slot_id, $refs),
            'occurs_at' => $occurrence->occurs_at->toIso8601String(),
            'cancelled_by_email' => $this->authorEmail($occurrence->cancelled_by, $refs),
        ];
    }

    /**
     * O histórico das correções dos resultados de aulas que o utilizador que exporta PODE LER (as suas):
     * a regra é a do resto da exportação (`mayReadLessonDetails`), por isso o histórico de um colega
     * nunca viaja — nem sequer como linha reduzida. O email do autor só vai se for o de quem exporta.
     *
     * @param  Collection<int, Lesson>  $lessons
     * @param  BackupRefs  $refs
     * @return list<array<string, mixed>>
     */
    protected function lessonOutcomeRectificationRows(Collection $lessons, array $refs, User $user): array
    {
        $readable = $lessons
            ->filter(fn (Lesson $lesson): bool => $this->mayReadLessonDetails($lesson, $refs, $user))
            ->pluck('ulid', 'id');

        if ($readable->isEmpty()) {
            return [];
        }

        $rows = LessonOutcomeRectification::query()
            ->whereIn('lesson_id', $readable->keys())
            ->with('rectifier')
            ->orderBy('id')
            ->get()
            ->map(fn (LessonOutcomeRectification $rectification): array => [
                'ulid' => $rectification->ulid,
                'lesson_ulid' => $readable->get($rectification->lesson_id),
                'rectified_by_email' => $rectification->rectifier !== null && $rectification->rectifier->is($user) ? $user->email : null,
                'rectified_at' => $rectification->rectified_at->toIso8601String(),
                'kind' => $rectification->kind,
                'previous' => $rectification->previous,
                'current' => $rectification->current,
                'motive' => $rectification->motive,
            ])
            ->all();

        return array_values($rows);
    }

    /**
     * O utilizador que exporta pode ler o que esta aula guarda de reservado? A MESMA regra da
     * interface (`LessonOutcomeDetails::mayRead`).
     *
     * @param  BackupRefs  $refs
     */
    protected function mayReadLessonDetails(Lesson $lesson, array $refs, User $user): bool
    {
        $class = $refs['classesById']->get($lesson->class_id);
        $teacherIds = $class === null ? [] : array_values($class->teachers->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());

        return LessonOutcomeDetails::mayRead($lesson->outcome_recorded_by === null ? null : (int) $lesson->outcome_recorded_by, (int) $user->getKey(), $teacherIds);
    }

    /**
     * Esta linha foi REDUZIDA na exportação: tem dado reservado de um colega que não viaja.
     *
     * @param  BackupRefs  $refs
     */
    protected function lessonDetailsReduced(Lesson $lesson, array $refs, User $user): bool
    {
        $hasReserved = $lesson->outcome_reason !== null || $lesson->outcome_teacher_situation?->isIndividual() === true || $lesson->outcome_cause_note !== null;

        return $hasReserved && ! $this->mayReadLessonDetails($lesson, $refs, $user);
    }

    /**
     * @param  BackupRefs  $refs
     * @return array<string, mixed>
     */
    protected function lessonRow(Lesson $lesson, array $refs, User $user): array
    {
        // ESTA É A EXPORTAÇÃO PESSOAL, NÃO UM BACKUP INTEGRAL: leva inteiro o que o utilizador
        // registou e o que a turma lhe mostra; o que um colega registou e lhe está reservado
        // (motivo de ausência, especificação perante a greve, descrição de «Outra causa») viaja no
        // valor válido menos específico, para a linha continuar restaurável sem entregar o dado.
        // A causa («Greve») é da turma e viaja. A recuperação integral é a cópia diária da base
        // (scripts/backup-database.sh), só da operação — nunca um ficheiro entregue a um professor.
        $mayRead = $this->mayReadLessonDetails($lesson, $refs, $user);

        return [
            'ulid' => $lesson->ulid,
            'class_ulid' => $this->classUlidRef($lesson->class_id, $refs),
            'class_group_ulid' => $this->classGroupUlidRef($lesson->class_group_id, $refs),
            'recurring_lesson_slot_ulid' => $this->recurringLessonSlotUlidRef($lesson->recurring_lesson_slot_id, $refs),
            'starts_at' => $lesson->starts_at->toIso8601String(),
            'ends_at' => $lesson->ends_at?->toIso8601String(),
            'lesson_number' => $lesson->lesson_number,
            // v18 (0.169.0): o fim de uma aula que corresponde a várias lições, e
            // se o número foi indicado pelo professor (nunca recalculado).
            'lesson_number_end' => $lesson->lesson_number_end,
            'lesson_number_manual' => $lesson->lesson_number_manual,
            'lesson_unit_key' => $lesson->lesson_unit_key,
            'status' => $lesson->status->value,
            // v11 (0.146.0): o resultado real da ocorrência.
            'outcome' => $lesson->outcome?->value,
            'outcome_reason' => $mayRead ? $lesson->outcome_reason?->value : ($lesson->outcome_reason === null ? null : TeacherAbsenceReason::Other->value),
            'outcome_note' => $lesson->outcome_note,
            // v21: a causa de uma aula não realizada. Reservada ao titular na
            // interface; aqui viaja inteira, porque sem ela o restauro invalidaria a linha.
            'outcome_cause' => $lesson->outcome_cause?->value,
            'outcome_teacher_situation' => $mayRead || $lesson->outcome_teacher_situation?->isIndividual() === false ? $lesson->outcome_teacher_situation?->value : null,
            'outcome_cause_note' => $mayRead || $lesson->outcome_cause_note === null ? $lesson->outcome_cause_note : __('Reservado'),
            'outcome_recorded_at' => $lesson->outcome_recorded_at?->toIso8601String(),
            'outcome_recorded_by_email' => $this->authorEmail($lesson->outcome_recorded_by, $refs),
            'attendance_recorded_at' => $lesson->attendance_recorded_at?->toIso8601String(),
            'attendance_recorded_by_email' => $this->authorEmail($lesson->attendance_recorded_by, $refs),
            'created_by_email' => $this->authorEmail($lesson->created_by, $refs),
        ];
    }

    /**
     * @param  BackupRefs  $refs
     * @return array<string, mixed>
     */
    protected function lessonSummaryRow(LessonSummary $summary, array $refs): array
    {
        return [
            'ulid' => $summary->ulid,
            'lesson_ulid' => $this->lessonUlidRef($summary->lesson_id, $refs),
            'content' => $summary->content,
            'resources' => $summary->resources,
            'homework' => $summary->homework,
            'reviewed_at' => $summary->reviewed_at?->toIso8601String(),
            'reviewed_by_email' => $this->authorEmail($summary->reviewed_by, $refs),
        ];
    }

    /**
     * Schema v24 — o lembrete pessoal do exportador numa aula. `owner_email` é o
     * do exportador (o ficheiro é a exportação pessoal dele); o restauro atribui
     * sempre o lembrete a quem importa.
     *
     * @param  BackupRefs  $refs
     * @return array<string, mixed>
     */
    protected function lessonReminderRow(LessonReminder $reminder, User $owner, array $refs): array
    {
        return [
            'ulid' => $reminder->ulid,
            'lesson_ulid' => $this->lessonUlidRef($reminder->lesson_id, $refs),
            'body' => $reminder->body,
            'owner_email' => $owner->email,
            'created_at' => $reminder->created_at?->toIso8601String(),
            'updated_at' => $reminder->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @param  BackupRefs  $refs
     * @return array<string, mixed>
     */
    protected function lessonPlanRow(LessonPlan $plan, array $refs): array
    {
        return [
            'ulid' => $plan->ulid,
            'lesson_ulid' => $this->lessonUlidRef($plan->lesson_id, $refs),
            // Sem o parágrafo «Notas privadas: …» que um plano LEGADO possa ter
            // (issue #76): era texto sem titular, e não viaja no ficheiro de ninguém.
            'planned_summary' => LessonPreparationContext::publicPlan($plan->planned_summary),
            'created_by_email' => $this->authorEmail($plan->created_by, $refs),
        ];
    }

    /**
     * @param  BackupRefs  $refs
     * @return array<string, mixed>
     */
    protected function lessonAttendanceRow(LessonAttendance $attendance, array $refs): array
    {
        return [
            'ulid' => $attendance->ulid,
            'lesson_ulid' => $this->lessonUlidRef($attendance->lesson_id, $refs),
            'enrollment_ulid' => $attendance->enrollment?->ulid,
            'status' => $attendance->status->value,
            'updated_by_email' => $this->authorEmail($attendance->updated_by, $refs),
        ];
    }

    /**
     * The technical backup — stable ids and relations, for a future
     * import/restore. Deliberately not meant to be comfortable reading: the
     * XLSX is the document for that.
     *
     * schema_version 5 (Fatia 6.2, docs/backup-schema.md — the "schema v2"
     * capability tier): completes the pedagogical restore that schema
     * versions 2-3 left structural-only. Adds assessment structure
     * (academic periods, scales, instrument types, domains, assessment
     * profiles/versions/weights), elements/items/scores, the full
     * classification record, self-assessments, interim assessments,
     * pedagogical records (Registos) and finalized reports. Every one of
     * these is a PERSISTED FACT a teacher or the confirm-time engine already
     * wrote to a row — never a value this export computes. Weighted
     * averages, accumulated averages, evolution and class statistics are
     * deliberately absent: `BuildResultsProgression`/`ClassResultsCalculator`
     * recompute them from what this payload restores, exactly as they do
     * for data that was never exported at all (§20-22 of the import brief).
     *
     * @param  Collection<int, SchoolClass>  $classes
     * @param  Collection<int, Student>  $students
     * @param  Collection<int, Enrollment>  $enrollments
     * @param  Collection<int, AcademicYear>  $academicYears
     * @param  Collection<int, Subject>  $subjects
     * @param  Collection<int, AcademicPeriod>  $academicPeriods
     * @param  Collection<int, Scale>  $scales
     * @param  Collection<int, InstrumentType>  $instrumentTypes
     * @param  Collection<int, Domain>  $domains
     * @param  Collection<int, AssessmentProfile>  $profiles
     * @param  Collection<int, AssessmentProfileVersion>  $profileVersions
     * @param  Collection<int, Instrument>  $instruments
     * @param  Collection<int, InstrumentGroup>  $instrumentGroups
     * @param  Collection<int, InstrumentItem>  $instrumentItems
     * @param  Collection<int, StudentItemScore>  $itemScores
     * @param  Collection<int, Classification>  $classifications
     * @param  Collection<int, SelfAssessmentTemplate>  $selfAssessmentTemplates
     * @param  Collection<int, SelfAssessmentQuestion>  $selfAssessmentQuestions
     * @param  Collection<int, SelfAssessment>  $selfAssessments
     * @param  Collection<int, SelfAssessmentResponse>  $selfAssessmentResponses
     * @param  Collection<int, InterimAssessment>  $interimAssessments
     * @param  Collection<int, EvidenceRecord>  $evidenceRecords
     * @param  Collection<int, Intervention>  $interventions
     * @param  Collection<int, InterventionReview>  $interventionReviews
     * @param  Collection<int, Report>  $reports
     * @param  Collection<int, User>  $authors
     * @param  Collection<int, ClassGroup>  $classGroups
     * @param  Collection<int, ClassGroupMembership>  $classGroupMemberships
     * @param  Collection<int, RecurringLessonSlot>  $recurringLessonSlots
     * @param  Collection<int, CancelledLessonOccurrence>  $cancelledLessonOccurrences
     * @param  Collection<int, Lesson>  $lessons
     * @param  Collection<int, LessonSummary>  $lessonSummaries
     * @param  Collection<int, LessonPlan>  $lessonPlans
     * @param  Collection<int, LessonAttendance>  $lessonAttendances
     * @param  Collection<int, ResultsAnalysisNote>  $resultsAnalysisNotes
     * @param  Collection<int, ClassNotebookEntry>  $classNotebookEntries
     * @param  Collection<int, TimetableActivity>  $timetableActivities
     * @param  Collection<int, TimetableActivitySession>  $timetableActivitySessions
     * @param  array{record_followup_cases: list<array<string, mixed>>, record_followup_confirmations: list<array<string, mixed>>}  $followupRows
     * @param  Collection<int, InstrumentStudentComment>|null  $instrumentStudentComments
     * @param  Collection<int, LessonReminder>|null  $lessonReminders
     * @param  Collection<int, EvaluationSheetExport>|null  $evaluationSheetExports
     * @param  Collection<int, AssessmentMoment>|null  $assessmentMoments
     * @param  Collection<int, AssessmentAdaptationException>|null  $adaptationExceptions  schema v51
     * @param  array<string, string>  $sheetBlockOf  Pauta ulid => the zip entry that holds its payload
     * @param  bool  $omitSheets  leave out the Pautas and the moments, whole (they did not fit)
     * @param  array<int, array<string, mixed>>  $accompanimentRows  schema v33: the exporter's own accompaniments
     * @param  list<array<string, mixed>>  $studentGoalRows  schema v36: the exporter's own individual goals
     * @param  array{diary_tags: list<array<string, mixed>>, diary_tag_preferences: list<array<string, mixed>>}|null  $diaryTagRows  schema v37
     * @param  list<array<string, mixed>>  $synthesisRows  schema v38: the exporter's own finalized evaluation syntheses
     * @param  list<array<string, mixed>>  $pedagogicalProfileRows  schema v39: the pedagogical profiles, only the exporter's parts
     * @param  list<array<string, mixed>>  $studentNotebookRows  schema v41: the exporter's own pedagogical notebook entries
     * @param  list<array<string, mixed>>  $collaborationRequestRows  schema v42: the exporter's own external collaboration requests
     * @param  list<array<string, mixed>>  $directCollaborationRows  schema v47: the direct requests between personal accounts the exporter took part in (read-only record)
     * @param  array{regimes?: list<array<string, mixed>>, components?: list<array<string, mixed>>, scores?: list<array<string, mixed>>, improvements?: list<array<string, mixed>>, attempts?: list<array<string, mixed>>, events?: list<array<string, mixed>>, corrections?: list<array<string, mixed>>, grids?: list<array<string, mixed>>}  $higherEducationRows  schema v55/v56: the higher education regimes, components, scores, improvements and exam attempts
     * @param  array{pedagogical_resources: list<array<string, mixed>>, pedagogical_resource_links: list<array<string, mixed>>}|null  $resourceRows  schema v43
     * @param  list<array<string, mixed>>  $descriptorRows  schema v61: the exporter's own descriptors (P8.2)
     * @param  array{learning_entries?: list<array<string, mixed>>, learning_links?: list<array<string, mixed>>}  $learningRows  schema v63: the exporter's own learnings and the associations of the elements carried
     * @param  array<string, array<int, array<string, mixed>>>  $completenessRows  schema v62: the collections CompletenessBackupRows writes
     * @param  array<int, array<string, mixed>>  $calendarExceptionRows  schema v62: the exceptions to the school calendar of the years carried
     * @param  list<array{material_key: string, label: string|null, hidden: bool, position: int}>  $materialPreferenceRows  schema v57: the exporter's own customisation of the materials catalogue
     * @param  list<array{consequence_ulid: string, fact_ulid: string, created_by: int}>  $consequenceLinks  schema v57: a warning (G2) and the facts that motivated it
     */
    protected function technicalBackup(
        Organization $organization,
        User $user,
        Collection $classes,
        Collection $students,
        Collection $enrollments,
        Collection $academicYears,
        Collection $subjects,
        Collection $academicPeriods,
        Collection $scales,
        Collection $instrumentTypes,
        Collection $domains,
        Collection $profiles,
        Collection $profileVersions,
        Collection $instruments,
        Collection $instrumentGroups,
        Collection $instrumentItems,
        Collection $itemScores,
        Collection $classifications,
        Collection $selfAssessmentTemplates,
        Collection $selfAssessmentQuestions,
        Collection $selfAssessments,
        Collection $selfAssessmentResponses,
        Collection $interimAssessments,
        Collection $evidenceRecords,
        Collection $interventions,
        Collection $interventionReviews,
        Collection $reports,
        Collection $authors,
        Collection $classGroups,
        Collection $classGroupMemberships,
        Collection $recurringLessonSlots,
        Collection $cancelledLessonOccurrences,
        Collection $lessons,
        Collection $lessonSummaries,
        Collection $lessonPlans,
        Collection $lessonAttendances,
        Collection $resultsAnalysisNotes,
        Collection $classNotebookEntries,
        Collection $timetableActivities,
        Collection $timetableActivitySessions,
        array $followupRows = ['record_followup_cases' => [], 'record_followup_confirmations' => []],
        ?Collection $instrumentStudentComments = null,
        ?Collection $lessonReminders = null,
        ?Collection $evaluationSheetExports = null,
        ?Collection $assessmentMoments = null,
        ?Collection $adaptationExceptions = null,
        array $sheetBlockOf = [],
        bool $omitSheets = false,
        array $accompanimentRows = [],
        array $studentGoalRows = [],
        ?array $diaryTagRows = null,
        array $synthesisRows = [],
        array $pedagogicalProfileRows = [],
        array $studentNotebookRows = [],
        array $collaborationRequestRows = [],
        ?array $resourceRows = null,
        array $directCollaborationRows = [],
        array $higherEducationRows = [],
        array $materialPreferenceRows = [],
        array $consequenceLinks = [],
        array $descriptorRows = [],
        array $learningRows = [],
        array $completenessRows = [],
        array $calendarExceptionRows = [],
    ): string {
        $instrumentStudentComments ??= new Collection;
        $lessonReminders ??= new Collection;
        $evaluationSheetExports ??= new Collection;
        $assessmentMoments ??= new Collection;
        $adaptationExceptions ??= new Collection;
        // Schema v62 — a cor que o exportador deu a cada turma (cada professor tem a sua).
        $tones = app(ClassIdentityTones::class)->forTeacher((int) $user->getKey(), $classes->pluck('id')->all());

        // Estudantes com inscrições em anos do Ensino Superior: os únicos cujo número de processo viaja (v56).
        $higherClassIds = $classes->filter(fn (SchoolClass $class): bool => $class->academicYear->education_level === EducationLevel::Higher)->pluck('id')->flip();
        $higherStudentIds = $enrollments->filter(fn (Enrollment $enrollment): bool => $higherClassIds->has($enrollment->class_id))->pluck('student_id')->flip()->all();

        // The moments point at their content by ulid; every one of these is in the file.
        $momentRefs = [
            'sheets' => $evaluationSheetExports->pluck('ulid', 'id'),
            'interims' => $interimAssessments->pluck('ulid', 'id'),
            'moments' => $assessmentMoments->pluck('ulid', 'id'),
            'blocks' => $sheetBlockOf,
        ];

        $refs = $this->buildBackupRefs(
            $classes, $academicPeriods, $domains, $scales, $profiles, $profileVersions,
            $instrumentTypes, $instrumentGroups, $instruments, $selfAssessmentTemplates,
            $selfAssessmentQuestions, $selfAssessments, $classifications, $interventions, $reports, $authors,
            $classGroups, $recurringLessonSlots, $lessons,
        );

        return json_encode([
            'schema_version' => BackupSchemaCompatibility::CURRENT,
            'app_version' => (string) config('app.version'),
            'generated_at' => Carbon::now()->toIso8601String(),
            'organization' => ['ulid' => $organization->ulid, 'name' => $organization->name, 'type' => $organization->type->value],
            'exported_by' => ['name' => $user->name, 'email' => $user->email],
            // EXPORTAÇÃO PESSOAL: o âmbito é o do utilizador que exporta. `reduced_lessons` conta as
            // aulas cujo dado reservado de um colega viaja reduzido («Outro», sem especificação,
            // «Reservado»): quem restaura sabe que esse detalhe não está no ficheiro.
            'scope' => 'personal',
            // Schema v25 — explicit, so a reader can tell «no Pautas» from «the Pautas did not fit»: the
            // two collections are then absent, whole (docs/backup-schema.md).
            'evaluation_sheets_omitted' => $omitSheets,
            'evaluation_sheets_omitted_reason' => $omitSheets ? 'size' : null,
            'reduced_lessons' => $lessons->filter(fn (Lesson $lesson): bool => $this->lessonDetailsReduced($lesson, $refs, $user))->count(),
            'capabilities' => [
                'classes', 'students', 'enrollments', 'academic_years', 'subjects', 'academic_periods', 'scales', 'instrument_types', 'domains',
                'assessment_profiles', 'assessment_profile_versions', 'profile_version_domains', 'profile_version_periods',
                'instruments', 'instrument_groups', 'instrument_items', 'item_domain_allocations', 'student_item_scores',
                'classifications', 'self_assessment_templates', 'self_assessment_questions', 'self_assessments',
                'self_assessment_responses', 'interim_assessments', 'evidence_records', 'interventions',
                'intervention_reviews', 'intervention_reading_anchors', 'reports',
                'class_groups', 'class_group_memberships', 'recurring_lesson_slots', 'cancelled_lesson_occurrences',
                'lessons', 'lesson_summaries', 'lesson_plans', 'lesson_attendances', 'lesson_outcome_rectifications', 'lesson_reminders',
                'results_analysis_notes',
                'instrument_student_comments',
                'assessment_adaptation_exceptions',
                'class_notebook_entries',
                'record_followup_cases', 'record_followup_confirmations',
                'timetable_activities',
                'timetable_activity_occurrences',
                'accompaniments',
                'student_goals',
                'diary_tags',
                'diary_tag_preferences',
                'accompaniment_syntheses',
                'student_pedagogical_profiles',
                'student_notebook_entries',
                'collaboration_requests',
                'direct_collaboration_requests',
                'pedagogical_resources',
                'pedagogical_resource_links',
                'descriptors',
                // Schema v63.
                'learning_entries',
                'learning_links',
                // Schema v62.
                'enrollment_characterisations',
                'class_characterisations',
                'domain_appreciation_decisions',
                'subject_participations',
                'external_subject_results',
                'calendar_events',
                'academic_calendar_exceptions',
                'lesson_sequences',
                'student_distinctions',
                'higher_education_regimes',
                'higher_education_components',
                'higher_education_component_scores',
                'higher_education_improvements',
                'higher_education_exam_attempts',
                'higher_education_score_events',
                'higher_education_corrections',
                'higher_education_grids',
                'record_material_preferences',
                'evidence_record_consequences',
                ...($omitSheets ? [] : ['evaluation_sheet_exports', 'assessment_moments']),
            ],

            'academic_years' => $academicYears->map(fn (AcademicYear $year): array => $this->academicYearRow($year))->values(),
            'subjects' => $subjects->map(fn (Subject $subject): array => $this->subjectRow($subject))->values(),
            'academic_periods' => $academicPeriods->map(fn (AcademicPeriod $period): array => $this->academicPeriodRow($period))->values(),
            'scales' => $scales->map(fn (Scale $scale): array => $this->scaleRow($scale))->values(),
            'instrument_types' => $instrumentTypes->map(fn (InstrumentType $type): array => $this->instrumentTypeRow($type))->values(),
            'domains' => $domains->map(fn (Domain $domain): array => $this->domainRow($domain, $refs))->values(),
            'assessment_profiles' => $profiles->map(fn (AssessmentProfile $profile): array => $this->profileRow($profile))->values(),
            'assessment_profile_versions' => $profileVersions->map(fn (AssessmentProfileVersion $version): array => $this->profileVersionRow($version, $refs))->values(),
            'profile_version_domains' => $profileVersions->flatMap(fn (AssessmentProfileVersion $version): array => $this->profileVersionDomainRows($version, $refs))->values(),
            'profile_version_periods' => $profileVersions->flatMap(fn (AssessmentProfileVersion $version): array => $this->profileVersionPeriodRows($version, $refs))->values(),

            'classes' => $classes->map(fn (SchoolClass $class): array => $this->classRow($class, $refs, $tones))->values(),
            // Schema v56 — `school_number` SÓ para estudantes com inscrições em anos do Ensino Superior (no superior o
            // número é a chave da importação de listas). A cópia escolar fica igual: um estudante só da escola não o leva.
            'students' => $students->map(function (Student $student) use ($higherStudentIds): array {
                $row = [
                    'ulid' => $student->ulid,
                    'pseudonym_code' => $student->pseudonym_code,
                    'display_name' => $student->identity?->display_name,
                ];

                if (isset($higherStudentIds[$student->getKey()]) && $student->identity?->school_number !== null) {
                    $row['school_number'] = $student->identity->school_number;
                }

                // Schema v62 — the date of birth, when the teacher recorded one.
                $row['birth_date'] = $student->identity?->birth_date?->toDateString();

                return $row;
            })->values(),
            'enrollments' => $enrollments->map(fn (Enrollment $enrollment): array => [
                'ulid' => $enrollment->ulid,
                'class_ulid' => $classes->firstWhere('id', $enrollment->class_id)?->ulid,
                'student_ulid' => $enrollment->student?->ulid,
                'status' => $enrollment->status->value,
                // Schema v58 — o motivo do estado: sem ele, uma inscrição anulada voltava a aparecer.
                'status_reason' => $enrollment->status_reason?->value,
                'enrolled_on' => $enrollment->enrolled_on->toDateString(),
                'left_on' => $enrollment->left_on?->toDateString(),
                'class_number' => $enrollment->class_number,
            ])->values(),

            'instruments' => $instruments->map(fn (Instrument $instrument): array => $this->instrumentRow($instrument, $refs))->values(),
            'instrument_groups' => $instrumentGroups->map(fn (InstrumentGroup $group): array => $this->instrumentGroupRow($group, $refs))->values(),
            'instrument_items' => $instrumentItems->map(fn (InstrumentItem $item): array => $this->instrumentItemRow($item, $refs))->values(),
            'item_domain_allocations' => $instrumentItems->flatMap(fn (InstrumentItem $item): array => $this->itemDomainAllocationRows($item, $refs))->values(),
            'student_item_scores' => $itemScores->map(fn (StudentItemScore $score): array => $this->studentItemScoreRow($score, $refs))->values(),

            'classifications' => $classifications->map(fn (Classification $classification): array => $this->classificationRow($classification, $refs))->values(),

            'self_assessment_templates' => $selfAssessmentTemplates->map(fn (SelfAssessmentTemplate $template): array => $this->selfAssessmentTemplateRow($template, $refs))->values(),
            'self_assessment_questions' => $selfAssessmentQuestions->map(fn (SelfAssessmentQuestion $question): array => $this->selfAssessmentQuestionRow($question, $refs))->values(),
            'self_assessments' => $selfAssessments->map(fn (SelfAssessment $selfAssessment): array => $this->selfAssessmentRow($selfAssessment, $refs))->values(),
            'self_assessment_responses' => $selfAssessmentResponses->map(fn (SelfAssessmentResponse $response): array => $this->selfAssessmentResponseRow($response, $refs))->values(),

            'interim_assessments' => $interimAssessments->map(fn (InterimAssessment $interim): array => $this->interimAssessmentRow($interim, $refs))->values(),
            // Schema v25 (E08) — the saved Pautas, then the moments that point at them (and at the
            // interim assessments above). Facts only: every payload and hash is copied as stored.
            ...($omitSheets ? [] : [
                'evaluation_sheet_exports' => $evaluationSheetExports->map(fn (EvaluationSheetExport $sheet): array => $this->evaluationSheetExportRow($sheet, $momentRefs, $refs))->values(),
                'assessment_moments' => $assessmentMoments->map(fn (AssessmentMoment $moment): array => $this->assessmentMomentRow($moment, $momentRefs, $refs))->values(),
            ]),
            'evidence_records' => $evidenceRecords->map(fn (EvidenceRecord $record): array => $this->evidenceRecordRow($record, $refs))->values(),

            'interventions' => $interventions->map(fn (Intervention $intervention): array => $this->interventionRow($intervention, $refs))->values(),
            'intervention_reviews' => $interventionReviews->map(fn (InterventionReview $review): array => $this->interventionReviewRow($review, $refs))->values(),

            // Schema v53 (E17, P2) — the observation that grounded a measure: where it was read, when,
            // the domain, the criterion and, for a live reading only, the values of the measure's students.
            'intervention_reading_anchors' => $interventions
                ->map(fn (Intervention $intervention): ?InterventionReadingAnchor => $intervention->readingAnchor)
                ->filter()
                ->map(fn (InterventionReadingAnchor $anchor): array => $this->readingAnchorRow($anchor, $momentRefs, $refs))
                ->values(),

            // Only finalized reports: a draft "regenerates from whatever the
            // data says now" (ReportStatus docblock) — it is not a frozen
            // fact yet, so it stays out of the restorable payload entirely
            // (§28 of the import brief). Its own PDF still travels via
            // addReportPdfs(), unchanged.
            'reports' => $reports->where('status', ReportStatus::Finalized)->map(fn (Report $report): array => $this->reportRow($report, $refs))->values(),

            // Aulas e assiduidade (schema_version 9) — mesmo princípio: só
            // factos já escritos (o horário recorrente, a aula, a
            // assiduidade lançada), nunca a materialização em si
            // (MaterializeLessonsForRange volta a criar as aulas futuras a
            // partir do horário restaurado).
            'class_groups' => $classGroups->map(fn (ClassGroup $group): array => $this->classGroupRow($group, $refs))->values(),
            'class_group_memberships' => $classGroupMemberships->map(fn (ClassGroupMembership $membership): array => $this->classGroupMembershipRow($membership, $refs))->values(),
            'recurring_lesson_slots' => $recurringLessonSlots->map(fn (RecurringLessonSlot $slot): array => $this->recurringLessonSlotRow($slot, $refs))->values(),
            'cancelled_lesson_occurrences' => $cancelledLessonOccurrences->map(fn (CancelledLessonOccurrence $occurrence): array => $this->cancelledLessonOccurrenceRow($occurrence, $refs))->values(),
            'lessons' => $lessons->map(fn (Lesson $lesson): array => $this->lessonRow($lesson, $refs, $user))->values(),
            'lesson_outcome_rectifications' => $this->lessonOutcomeRectificationRows($lessons, $refs, $user),
            'lesson_summaries' => $lessonSummaries->map(fn (LessonSummary $summary): array => $this->lessonSummaryRow($summary, $refs))->values(),
            'lesson_plans' => $lessonPlans->map(fn (LessonPlan $plan): array => $this->lessonPlanRow($plan, $refs))->values(),
            // Schema v24 — só os lembretes pessoais do exportador.
            'lesson_reminders' => $lessonReminders->map(fn (LessonReminder $reminder): array => $this->lessonReminderRow($reminder, $user, $refs))->values(),
            'lesson_attendances' => $lessonAttendances->map(fn (LessonAttendance $attendance): array => $this->lessonAttendanceRow($attendance, $refs))->values(),

            'results_analysis_notes' => $resultsAnalysisNotes->map(fn (ResultsAnalysisNote $note): array => $this->resultsAnalysisNoteRow($note, $refs))->values(),

            // Schema v23 — private comments on a student in an element of assessment.
            'instrument_student_comments' => $instrumentStudentComments->map(fn (InstrumentStudentComment $comment): array => $this->instrumentStudentCommentRow($comment, $refs))->values(),

            // Schema v51 (EE06) — the exceptions to the application of an adaptation.
            'assessment_adaptation_exceptions' => $adaptationExceptions->map(fn (AssessmentAdaptationException $exception): array => [
                'ulid' => $exception->ulid,
                'instrument_ulid' => $exception->instrument?->ulid,
                'enrollment_ulid' => $exception->enrollment?->ulid,
                'measure_ulid' => $exception->intervention?->ulid,
                'adaptation_code' => $exception->adaptation_code,
                'outcome' => $exception->outcome->value,
                'note' => $exception->note,
                'created_at' => $exception->created_at?->toIso8601String(),
                'updated_at' => $exception->updated_at?->toIso8601String(),
                'created_by_email' => $this->authorEmail($exception->created_by, $refs),
                'updated_by_email' => $this->authorEmail($exception->updated_by, $refs),
            ])->values(),

            'class_notebook_entries' => $classNotebookEntries->map(fn (ClassNotebookEntry $entry): array => $this->classNotebookEntryRow($entry, $refs))->values(),

            // Schema v15 — facts only (RecordFollowupExport::backupRows()): the
            // case and its alert, and every declaration with who/when as
            // emails and the occurrences it covered. Counts are recomputed.
            'record_followup_cases' => $followupRows['record_followup_cases'],
            'record_followup_confirmations' => $followupRows['record_followup_confirmations'],

            // Schema v17 — the exporter's own non-teaching activities.
            'timetable_activities' => $timetableActivities->map(fn (TimetableActivity $activity): array => $this->timetableActivityRow($activity, $user, $refs))->values(),

            // Schema v19 — the exporter's own per-session records of them.
            // Schema v33 (E13) — the exporter's own accompaniments. Restorable only into
            // a PERSONAL organization, for the same account; an institution's
            // assignments are the destination's state and are never restored.
            'accompaniments' => $accompanimentRows,
            // Schema v36 (E13, EE10) — the exporter's own individual goals, anchored on the
            // accompaniments above. Restorable only into a PERSONAL organization, same account.
            'student_goals' => $studentGoalRows,
            // Schema v55 (ensino superior, experimental) — todos os dados, haja ou não a capacidade.
            'higher_education_regimes' => $higherEducationRows['regimes'] ?? [],
            'higher_education_components' => $higherEducationRows['components'] ?? [],
            'higher_education_component_scores' => $higherEducationRows['scores'] ?? [],
            'higher_education_improvements' => $higherEducationRows['improvements'] ?? [],
            'higher_education_exam_attempts' => $higherEducationRows['attempts'] ?? [],
            // Schema v56 — o histórico das classificações (só se acrescenta, nunca se reescreve).
            'higher_education_score_events' => $higherEducationRows['events'] ?? [],
            // Schema v58 — o histórico das retificações (nome e número, inscrições e unidade), só acrescentado.
            'higher_education_corrections' => $higherEducationRows['corrections'] ?? [],
            'higher_education_grids' => $higherEducationRows['grids'] ?? [],
            // Schema v37 (E13, contributo 1, decisão 4) — the exporter's own diary tags (personal,
            // private) and the favourites/hidden marks they set on the system set (by `system_code`).
            'diary_tags' => $diaryTagRows['diary_tags'] ?? [],
            'diary_tag_preferences' => $diaryTagRows['diary_tag_preferences'] ?? [],
            // Schema v38 (E13, contributo 1, decisão 1) — the exporter's own FINALIZED evaluation
            // syntheses, anchored on the accompaniments above: the frozen document and its hash,
            // never the draft rows. Restorable only into a PERSONAL organization, same account.
            'accompaniment_syntheses' => $synthesisRows,
            // Schema v39 (E13, contributo 1, decisão 5) — the pedagogical profiles of the students this
            // file carries: only the parts the exporter wrote last. Restorable only into a PERSONAL
            // organization, same account, onto a student that has no profile yet.
            'student_pedagogical_profiles' => $pedagogicalProfileRows,
            // Schema v41 (§10.22) — the exporter's OWN live entries of the students' pedagogical
            // notebook. Restorable only into a PERSONAL organization, same account, never twice.
            'student_notebook_entries' => $studentNotebookRows,
            // Schema v42 (E14) — the exporter's own EXTERNAL collaboration requests (personal
            // account): the prepared text, the state and the events. Internal requests of an
            // institution never travel. Restorable only into a PERSONAL organization, same account.
            'collaboration_requests' => $collaborationRequestRows,
            // Schema v47 — the direct requests between personal accounts in which the exporter took
            // part: what they wrote, what was addressed to them and the events. A READ-ONLY record:
            // a restore never recreates relationships or requests (DirectCollaborationBackupRows).
            'direct_collaboration_requests' => $directCollaborationRows,
            // Schema v43 (E13, EE17) — the exporter's own resources and strategies (never a
            // colleague's), with their tags, and the references to them in the exporter's goals and
            // sessions carried above. Restorable only into a PERSONAL organization, same account.
            'pedagogical_resources' => $resourceRows['pedagogical_resources'] ?? [],
            'pedagogical_resource_links' => $resourceRows['pedagogical_resource_links'] ?? [],
            // Schema v61 (P8.2, D2) — the exporter's own descriptors (consolidated learning,
            // difficulties, guidance), the archived ones too; never a colleague's. Restored for the
            // same account, private, in any destination (the library does not depend on classes).
            'descriptors' => $descriptorRows,
            // Schema v63 — the exporter's own learnings (with their other names inside each row) and
            // the associations of the questions of the elements carried, removed ones included. Restored
            // for the same account, private, by ulid — never matched by name.
            'learning_entries' => $learningRows['learning_entries'] ?? [],
            'learning_links' => $learningRows['learning_links'] ?? [],
            // Schema v62 — see CompletenessBackupRows and docs/backup-schema.md («Esquema 62»).
            'enrollment_characterisations' => $completenessRows['enrollment_characterisations'] ?? [],
            'class_characterisations' => $completenessRows['class_characterisations'] ?? [],
            'domain_appreciation_decisions' => $completenessRows['domain_appreciation_decisions'] ?? [],
            'subject_participations' => $completenessRows['subject_participations'] ?? [],
            'external_subject_results' => $completenessRows['external_subject_results'] ?? [],
            'calendar_events' => $completenessRows['calendar_events'] ?? [],
            'academic_calendar_exceptions' => $calendarExceptionRows,
            'lesson_sequences' => $completenessRows['lesson_sequences'] ?? [],
            'student_distinctions' => $completenessRows['student_distinctions'] ?? [],
            // Schema v57 — the exporter's own customisation of the records' materials catalogue
            // (RecordMaterialPreference), never another person's. Restored for the account that
            // imports, only where it has no choice of its own for that material yet.
            'record_material_preferences' => $materialPreferenceRows,
            // Schema v57 — «Advertência (G2) associada aos factos»: which warning each fact
            // motivated, by the two records' ulids (both in `evidence_records` above). Restored
            // only between two records the same restore writes as new (WritePedagogicalRecords).
            'evidence_record_consequences' => array_map(fn (array $link): array => [
                'consequence_ulid' => $link['consequence_ulid'],
                'fact_ulid' => $link['fact_ulid'],
                'created_by_email' => $this->authorEmail($link['created_by'], $refs),
            ], $consequenceLinks),
            'timetable_activity_occurrences' => $timetableActivitySessions->map(fn (TimetableActivitySession $session): array => $this->timetableActivitySessionRow($session, $user, $refs))->values(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) ?: '{}';
    }

    /**
     * The payloads of the saved Pautas, in compact JSON, grouped in numbered blocks
     * (`pautas-guardadas/001.json`, …) each an object `ulid => payload` and each well below the
     * reader's limit per entry. A single payload larger than a block goes alone in its own.
     *
     * @param  Collection<int, EvaluationSheetExport>  $sheets
     * @return array{0: array<string, string>, 1: array<string, string>} the blocks (name => bytes) and where each Pauta is (ulid => name)
     */
    protected function packSheetBlocks(Collection $sheets): array
    {
        $cap = (int) (config('lapis.backup.sheet_block_bytes') ?: 8 * 1024 * 1024);
        $cap = min($cap, ReadBackupUpload::MAX_ENTRY_UNCOMPRESSED_BYTES);

        /** @var array<string, string> $blocks */
        $blocks = [];
        /** @var array<string, string> $blockOf */
        $blockOf = [];
        /** @var list<string> $fragments */
        $fragments = [];
        $size = 2;
        $number = 1;

        $flush = function () use (&$blocks, &$fragments, &$size, &$number): void {
            if ($fragments === []) {
                return;
            }

            $blocks[sprintf('%s%03d.json', ReadBackupUpload::SHEET_BLOCK_DIRECTORY, $number)] = '{'.implode(',', $fragments).'}';
            $fragments = [];
            $size = 2;
            $number++;
        };

        foreach ($sheets as $sheet) {
            $fragment = json_encode((string) $sheet->ulid).':'.json_encode($sheet->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            if ($fragments !== [] && $size + strlen($fragment) + 1 > $cap) {
                $flush();
            }

            $fragments[] = $fragment;
            $size += strlen($fragment) + 1;
            $blockOf[(string) $sheet->ulid] = sprintf('%s%03d.json', ReadBackupUpload::SHEET_BLOCK_DIRECTORY, $number);
        }

        $flush();

        return [$blocks, $blockOf];
    }

    /**
     * Whether adding the Pauta blocks would make the zip something `ReadBackupUpload` refuses:
     * the total of the uncompressed sizes, the size of one entry or the number of entries.
     * The limits are the reader's own constants (`config('lapis.backup.max_uncompressed_bytes')`
     * can only lower the total, for tests). Computed on the entries already in the zip plus the
     * ones about to be added.
     *
     * @param  array<string, string>  $blocks
     */
    protected function sheetsExceedTheReaderLimits(ZipArchive $zip, string $backupJson, array $blocks, string $readme): bool
    {
        if ($blocks === []) {
            return false;
        }

        $totalLimit = ReadBackupUpload::MAX_TOTAL_UNCOMPRESSED_BYTES;
        $override = config('lapis.backup.max_uncompressed_bytes');

        if (is_int($override) && $override > 0) {
            $totalLimit = min($totalLimit, $override);
        }

        $total = strlen($backupJson) + strlen($readme);
        $largest = strlen($backupJson);

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $size = (int) ($zip->statIndex($index)['size'] ?? 0);
            $total += $size;
            $largest = max($largest, $size);
        }

        foreach ($blocks as $bytes) {
            $total += strlen($bytes);
            $largest = max($largest, strlen($bytes));
        }

        return $total > $totalLimit
            || $largest > ReadBackupUpload::MAX_ENTRY_UNCOMPRESSED_BYTES
            || $zip->numFiles + 2 + count($blocks) > ReadBackupUpload::MAX_ENTRIES;
    }

    /**
     * @param  bool  $omittedSheets  the Pautas and the moments did not fit in what the importer reads
     */
    /**
     * The optional images (`BackupImages`): the photos of the students this export carries and,
     * for the owner of the organization, the school logo, each within the limit of its upload
     * and all within their own total. Only files that are really there and really images: what
     * would not pass the restore's checks is left out and counted, never written.
     *
     * @param  Collection<int, Student>  $students
     * @return array{photos: int, logo: bool, omitted: int}
     */
    protected function addImages(ZipArchive $zip, Collection $students, Organization $organization, User $user): array
    {
        $disk = Storage::disk('local');
        $index = ['student_photos' => [], 'school_logo' => null];
        $total = 0;
        $omitted = 0;

        foreach ($students as $student) {
            $path = $student->identity?->photo_path;

            if (! is_string($path) || $path === '') {
                continue;
            }

            // The photos the application itself would still show (an active enrolment in a
            // school class — `StudentPolicy::viewPhoto`): a student who left or was transferred
            // does not travel with a photo.
            if (Gate::forUser($user)->denies('viewPhoto', $student)) {
                continue;
            }

            if (! $disk->exists($path)) {
                $omitted++;

                continue;
            }

            // From the disk, never through memory: `addFile` streams at `close()`, so three hundred
            // megabytes of photographs never sit in the PHP process at once.
            $absolute = $disk->path($path);
            $size = (int) filesize($absolute);
            $extension = BackupImages::extensionOfFile($absolute);

            if ($extension === null || $size > BackupImages::MAX_PHOTO_BYTES
                || $total + $size > BackupImages::MAX_TOTAL_BYTES || count($index['student_photos']) >= BackupImages::MAX_PHOTOS) {
                $omitted++;

                continue;
            }

            $entry = "imagens/alunos/{$student->ulid}.{$extension}";
            $zip->addFile($absolute, $entry);
            $zip->setCompressionName($entry, ZipArchive::CM_STORE);
            $index['student_photos'][] = ['student_ulid' => $student->ulid, 'entry' => $entry, 'sha256' => (string) hash_file('sha256', $absolute)];
            $total += $size;
        }

        $logoPath = $user->owns($organization) ? $organization->identity?->logo_path : null;

        if (is_string($logoPath) && $logoPath !== '' && $disk->exists($logoPath)) {
            $absolute = $disk->path($logoPath);
            $size = (int) filesize($absolute);
            $extension = BackupImages::extensionOfFile($absolute);

            if ($extension !== null && $size <= BackupImages::MAX_LOGO_BYTES && BackupImages::isValidLogo((string) $disk->get($logoPath)) && $total + $size <= BackupImages::MAX_TOTAL_BYTES) {
                $entry = "imagens/logotipo.{$extension}";
                $zip->addFile($absolute, $entry);
                $index['school_logo'] = ['entry' => $entry, 'sha256' => (string) hash_file('sha256', $absolute)];
            } else {
                $omitted++;
            }
        }

        $zip->addFromString(BackupImages::INDEX_ENTRY, (string) json_encode($index, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

        return ['photos' => count($index['student_photos']), 'logo' => $index['school_logo'] !== null, 'omitted' => $omitted];
    }

    /**
     * @param  array{photos: int, logo: bool, omitted: int}|null  $images  null = the images were not asked for
     */
    protected function readme(Organization $organization, bool $omittedSheets = false, ?array $images = null): string
    {
        $hours = $this->retentionPolicy->dataExportAvailabilityHours();
        $imagesNote = $images === null ? '' : "imagens/\n  As fotografias dos alunos inscritos ({$images['photos']})".($images['logo'] ? ' e o logótipo da escola' : '')
            .", pedidas ao exportar. São fotografias de alunos, muitos deles menores:\n  guarde esta cópia num local seguro.".($images['omitted'] > 0 ? " {$images['omitted']} imagem(ns) ficaram de fora\n  (não eram imagens válidas ou ultrapassavam o tamanho que o restauro lê)." : '')."\n";
        $imagesLine = $images === null
            ? "as fotografias dos alunos e o logótipo da escola (pode incluí-los,\n            se quiser, ao pedir a exportação); "
            : '';
        $omission = $omittedSheets
            ? "\nAs pautas guardadas e os momentos de consolidação não foram incluídos em\nbackup-lapis.json: com eles o ficheiro ultrapassaria o tamanho que o restauro\naceita. Continuam na sua conta.\n"
            : '';

        return <<<TXT
        Lapispro — exportação de dados

        Organização: {$organization->name}
        Gerado em: {$this->now()}

        Este ficheiro contém os dados a que a sua conta tem acesso — as suas
        próprias turmas e o que lhes está associado. Não inclui trabalho
        pedagógico de colegas, nem dados de outras organizações.

        Exportacao-Lapispro.xlsx
          Ficheiro para consulta e utilização — abra no Excel ou equivalente.
          Nomes de turmas, alunos e disciplinas em vez de identificadores
          técnicos, uma folha por tipo de dado.

        backup-lapis.json
          Cópia técnica estruturada, para futura compatibilidade com o Lapispro
          (importação/restauro). Não se destina a leitura direta.

        Não inclui, em nenhuma circunstância: password, autenticação de dois
        fatores, passkeys, tokens de sessão ou de convite, nem segredos de
        configuração da plataforma.

        {$imagesNote}
        O que esta cópia NÃO leva (e por isso um restauro não repõe):
          - {$imagesLine}o cabeçalho da escola nos documentos também não;
          - o número de aluno, exceto no Ensino Superior;
          - o trabalho de colegas: rascunhos de relatórios, caderno da turma,
            lembretes, calendário e sequências de aulas de outras pessoas;
          - os modelos de relatório e os rascunhos de secções (cada relatório
            finalizado leva o modelo com que foi feito);
          - o histórico de alterações da caracterização, das mudanças de perfil
            e de domínios das turmas, das fusões de alunos e das substituições
            de professores;
          - os códigos de acesso dos alunos à autoavaliação (geram-se de novo);
          - as partilhas entre contas e de materiais e os convites;
          - as médias, evoluções e estatísticas calculadas: o Lapispro volta a
            calculá-las a partir dos dados (as pautas guardadas e as
            classificações levam os valores que tinham);
          - a configuração da Sala de Aula;
          - as aceitações de termos e condições, a faturação, a subscrição, o
            suporte, a utilização e a inteligência artificial.
        O texto pedagógico (caracterização, registos, comentários) vai em claro
        dentro deste ficheiro: guarde-o num local seguro.

        Cópias protegidas com palavra-passe: se pediu a exportação com
        palavra-passe, recebeu este ficheiro dentro de «copia-cifrada.zip»
        (ZIP com AES-256), que se abre com a chave de recuperação, ou com a
        palavra-passe através de «abrir-com-palavra-passe.zip». O LEIA-ME.txt
        que vem ao lado explica como se abre com o 7-Zip, sem o Lapispro. Depois
        de aberta, a cópia fica em claro no seu computador: apague-a quando
        já não precisar dela.

        Este ficheiro fica disponível durante {$hours} horas e é depois
        removido automaticamente — não é um backup técnico da plataforma.
        {$omission}
        TXT;
    }

    protected function now(): string
    {
        return Carbon::now()->toDayDateTimeString();
    }
}
