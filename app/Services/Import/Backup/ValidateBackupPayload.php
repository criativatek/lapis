<?php

namespace App\Services\Import\Backup;

use App\Models\AcademicPeriodKind;
use App\Models\AcademicPeriodStatus;
use App\Models\AcademicYearStatus;
use App\Models\Accompaniment;
use App\Models\AccompanimentResponsibility;
use App\Models\ActivityEvaluation;
use App\Models\AttendanceStatus;
use App\Models\ClassIdentityTone;
use App\Models\ClassificationScope;
use App\Models\ClassificationStatus;
use App\Models\ClassNotebookEntry;
use App\Models\ClassStatus;
use App\Models\DisciplinarySeverity;
use App\Models\EducationLevel;
use App\Models\EnrollmentStatus;
use App\Models\EnrollmentStatusReason;
use App\Models\EvaluationAdaptationCode;
use App\Models\EvidenceKind;
use App\Models\HomeworkStatus;
use App\Models\InstrumentItem;
use App\Models\InstrumentStatus;
use App\Models\InstrumentStudentComment;
use App\Models\InterventionAdequacy;
use App\Models\InterventionDecision;
use App\Models\InterventionEffectiveness;
use App\Models\InterventionImplementation;
use App\Models\InterventionOrigin;
use App\Models\InterventionPurpose;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\InterventionType;
use App\Models\LegalMappingSource;
use App\Models\LessonNotHeldCause;
use App\Models\LessonOutcome;
use App\Models\LessonOutcomeRectification;
use App\Models\LessonReminder;
use App\Models\LessonStatus;
use App\Models\ParticipationLevel;
use App\Models\ProfileVersionStatus;
use App\Models\RectificationReason;
use App\Models\Report;
use App\Models\ReportScopeKind;
use App\Models\ReportTone;
use App\Models\ReportType;
use App\Models\ResultsAnalysisNote;
use App\Models\ResultState;
use App\Models\SelfAssessmentFilledBy;
use App\Models\SelfAssessmentStatus;
use App\Models\SessionAppraisal;
use App\Models\SessionNotHeldReason;
use App\Models\SessionPresence;
use App\Models\SupportMeasureCode;
use App\Models\SupportMeasureLevel;
use App\Models\SupportModality;
use App\Models\TeacherAbsenceReason;
use App\Models\TeacherStrikeSituation;
use App\Models\TimetableActivityKind;
use App\Models\TimetableActivitySession;
use App\Models\TimetableActivitySessionStatus;
use App\Services\Export\InovarCodeResolver;
use App\Services\HigherEducation\StudentList\StudentListNormalizer;
use App\Support\Assessment\SupportedCalculationRules;
use App\Support\HigherEducation\InstitutionKey;
use App\Support\Import\Backup\BackupSchemaCompatibility;
use App\Support\Import\Backup\BackupValidationException;
use App\Support\Import\Backup\SecretScanner;
use App\Support\Interventions\CurricularAdaptationContent;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

/**
 * Turns raw JSON text into a whitelisted, structurally sound
 * `canonical_snapshot` — every field this importer will ever read, and
 * nothing else (§6 of the import brief: no insert/update happens here,
 * only reading and rejecting).
 *
 * Two different severities, deliberately:
 *   - a broken TOP-LEVEL contract (bad JSON, missing schema_version,
 *     missing `organization`, a secret-shaped key anywhere) rejects the
 *     whole file — BackupValidationException, nothing is stored.
 *   - a broken ROW inside any collection is dropped from the canonical
 *     snapshot and recorded in `$rowIssues` instead of failing the whole
 *     backup. One malformed enrollment should not block fifty good ones
 *     (§6, §52).
 *
 * Never copies an unrecognised key forward. A field this class does not
 * explicitly whitelist below simply does not reach `canonical_snapshot`,
 * which is what makes the secret scan defense-in-depth rather than the
 * only guard.
 *
 * Fatia 6.2 (schema_version 5, docs/backup-schema.md): one validator for
 * every schema_version this importer still reads, not a
 * BackupSchemaV1Validator/V2Validator pair (§89 of the import brief). A
 * backup older than schema_version 4 simply never HAS the newer collection
 * keys — `$decoded['assessment_profiles'] ?? []` already resolves to an
 * empty list for it, the same way an old export missing any other optional
 * key always has — so no branch on `$decoded['schema_version']` exists
 * anywhere below.
 */
class ValidateBackupPayload
{
    /** O limite do número de estudante na aplicação (StoreStudentRequest, lista de estudantes). */
    private const int MAX_SCHOOL_NUMBER = 30;

    public function __construct(
        private readonly SecretScanner $secretScanner,
        private readonly ValidateRecordFollowupRows $followupRows,
        private readonly ValidateClassificationChains $classificationChains,
        private readonly ValidateAssessmentMomentRows $assessmentMomentRows,
    ) {}

    /**
     * @return array{canonical: array<string, mixed>, schemaCompatibility: BackupSchemaCompatibility, rowIssues: list<array{domain: string, ulid: string|null, reason: string}>}
     *
     * @throws BackupValidationException
     */
    public function validate(string $rawJson): array
    {
        $decoded = json_decode($rawJson, true);

        if (! is_array($decoded)) {
            throw BackupValidationException::invalidJson();
        }

        $secretPaths = $this->secretScanner->scan($decoded);

        if ($secretPaths !== []) {
            throw BackupValidationException::suspiciousContent();
        }

        $this->requireField($decoded, 'schema_version');
        $compatibility = BackupSchemaCompatibility::for($decoded['schema_version']);

        if ($compatibility === BackupSchemaCompatibility::UnsupportedNewer) {
            throw BackupValidationException::unsupportedNewerSchema();
        }

        if ($compatibility === BackupSchemaCompatibility::Invalid) {
            throw BackupValidationException::unsupportedSchema();
        }

        $organization = $this->validOrganizationBlock($decoded);

        /** @var list<array{domain: string, ulid: string|null, reason: string}> $rowIssues */
        $rowIssues = [];

        $canonical = [
            'schema_version' => (int) $decoded['schema_version'],
            'app_version' => is_string($decoded['app_version'] ?? null) ? $decoded['app_version'] : null,
            // O esquema 62 começou sem `archived_at` nas turmas: só a presença do campo distingue essas cópias.
            'classes_say_archived' => collect(is_array($decoded['classes'] ?? null) ? $decoded['classes'] : [])
                ->contains(fn (mixed $class): bool => is_array($class) && array_key_exists('archived_at', $class)),
            'generated_at' => is_string($decoded['generated_at'] ?? null) ? $decoded['generated_at'] : null,
            'organization' => $organization,
            // Schema v25 — the export left the saved Pautas and the moments out, whole, because they
            // did not fit in what this importer reads. The preview says so; it is not an error.
            'evaluation_sheets_omitted' => ($decoded['evaluation_sheets_omitted'] ?? false) === true,

            'academic_years' => $this->whitelistRows($decoded, 'academic_years', ['ulid', 'label', 'starts_on', 'ends_on', 'status', 'country_code', 'region_code', 'education_level', 'institution_name', 'institution_key'], function (array $row) use (&$rowIssues): ?array {
                return $this->validAcademicYearRow($row, $rowIssues);
            }),
            'subjects' => $this->whitelistRows($decoded, 'subjects', ['ulid', 'name', 'code'], function (array $row) use (&$rowIssues): ?array {
                return $this->validSubjectRow($row, $rowIssues);
            }),
            'academic_periods' => $this->whitelistRows($decoded, 'academic_periods', ['ulid', 'academic_year', 'academic_year_ulid', 'label', 'kind', 'sequence', 'starts_on', 'ends_on', 'status'], function (array $row) use (&$rowIssues): ?array {
                return $this->validAcademicPeriodRow($row, $rowIssues);
            }),
            'scales' => $this->whitelistRows($decoded, 'scales', ['ulid', 'name', 'kind', 'is_system', 'min_value', 'max_value', 'levels'], function (array $row) use (&$rowIssues): ?array {
                return $this->validScaleRow($row, $rowIssues);
            }),
            'instrument_types' => $this->whitelistRows($decoded, 'instrument_types', ['ulid', 'name', 'code', 'is_system', 'default_purpose', 'is_active'], function (array $row) use (&$rowIssues): ?array {
                return $this->validInstrumentTypeRow($row, $rowIssues);
            }),
            'domains' => $this->whitelistRows($decoded, 'domains', ['ulid', 'name', 'code', 'subject', 'subject_ulid', 'parent_domain_ulid', 'sequence', 'is_active'], function (array $row) use (&$rowIssues): ?array {
                return $this->validDomainRow($row, $rowIssues);
            }),
            'assessment_profiles' => $this->whitelistRows($decoded, 'assessment_profiles', ['ulid', 'name', 'description', 'academic_year', 'academic_year_ulid', 'subject', 'subject_ulid', 'grade_level', 'grade_levels', 'is_institutional_template', 'archived_at'], function (array $row) use (&$rowIssues): ?array {
                return $this->validProfileRow($row, $rowIssues);
            }),
            'assessment_profile_versions' => $this->whitelistRows($decoded, 'assessment_profile_versions', ['ulid', 'profile_ulid', 'version_number', 'status', 'is_current', 'scale', 'domain_weight_mode', 'period_result_mode', 'accumulated_mode', 'absence_mode', 'rounding_mode', 'rounding_scale', 'rounding_stage', 'minimum_rules', 'activated_at', 'frozen_at', 'superseded_at', 'change_note'], function (array $row) use (&$rowIssues): ?array {
                return $this->validProfileVersionRow($row, $rowIssues);
            }),
            'profile_version_domains' => $this->whitelistRows($decoded, 'profile_version_domains', ['version_ulid', 'domain_ulid', 'weight_percent', 'sequence', 'expected_element_count', 'minimum_element_count'], function (array $row) use (&$rowIssues): ?array {
                return $this->validProfileVersionDomainRow($row, $rowIssues);
            }),
            'profile_version_periods' => $this->whitelistRows($decoded, 'profile_version_periods', ['version_ulid', 'academic_period_ulid', 'is_cumulative', 'period_weight_percent', 'contributes_to_accumulated'], function (array $row) use (&$rowIssues): ?array {
                return $this->validProfileVersionPeriodRow($row, $rowIssues);
            }),

            'classes' => $this->whitelistRows($decoded, 'classes', ['ulid', 'label', 'is_support_class', 'grade_level', 'status', 'archived_at', 'identity_tone', 'academic_year', 'academic_year_ulid', 'subject', 'subject_ulid', 'assessment_profile_version_ulid'], function (array $row) use (&$rowIssues): ?array {
                return $this->validClassRow($row, $rowIssues);
            }),
            'students' => $this->whitelistRows($decoded, 'students', ['ulid', 'pseudonym_code', 'display_name', 'school_number', 'birth_date'], function (array $row) use (&$rowIssues): ?array {
                return $this->validStudentRow($row, $rowIssues);
            }),
            'enrollments' => $this->whitelistRows($decoded, 'enrollments', ['ulid', 'class_ulid', 'student_ulid', 'status', 'status_reason', 'enrolled_on', 'left_on', 'class_number'], function (array $row) use (&$rowIssues): ?array {
                return $this->validEnrollmentRow($row, $rowIssues);
            }),

            'instruments' => $this->whitelistRows($decoded, 'instruments', ['ulid', 'class_ulid', 'title', 'status', 'applied_on', 'academic_period_ulid', 'instrument_type', 'purpose', 'counts_toward_classification', 'total_points', 'scale', 'weight', 'allow_bonus', 'internal_notes', 'cancellation_reason', 'cancelled_at', 'status_before_cancellation', 'completed_at'], function (array $row) use (&$rowIssues): ?array {
                return $this->validInstrumentRow($row, $rowIssues);
            }),
            'instrument_groups' => $this->whitelistRows($decoded, 'instrument_groups', ['ulid', 'instrument_ulid', 'label', 'sequence'], function (array $row) use (&$rowIssues): ?array {
                return $this->validInstrumentGroupRow($row, $rowIssues);
            }),
            'instrument_items' => $this->whitelistRows($decoded, 'instrument_items', ['ulid', 'instrument_ulid', 'group_ulid', 'code', 'label', 'sequence', 'points_possible', 'scoring_mode', 'scale', 'is_bonus', 'source_group_label', 'criterion_note'], function (array $row) use (&$rowIssues): ?array {
                return $this->validInstrumentItemRow($row, $rowIssues);
            }),
            'item_domain_allocations' => $this->whitelistRows($decoded, 'item_domain_allocations', ['item_ulid', 'domain_ulid', 'allocation_percent'], function (array $row) use (&$rowIssues): ?array {
                return $this->validItemDomainAllocationRow($row, $rowIssues);
            }),
            'student_item_scores' => $this->whitelistRows($decoded, 'student_item_scores', ['item_ulid', 'enrollment_ulid', 'result_state', 'points_earned', 'scale_level', 'state_reason', 'assessed_at', 'assessed_by_email'], function (array $row) use (&$rowIssues): ?array {
                return $this->validStudentItemScoreRow($row, $rowIssues);
            }),

            'classifications' => $this->whitelistRows($decoded, 'classifications', [
                'ulid', 'enrollment_ulid', 'academic_period_ulid', 'assessment_profile_version_ulid', 'scope', 'status',
                'proposed_normalized_value', 'proposed_value', 'proposed_scale_level', 'final_value', 'final_scale_level',
                'override_reason', 'overridden_by_email', 'overridden_at', 'confirmed_by_email', 'confirmed_at',
                'published_at', 'superseded_by_ulid',
                'rectifies_ulid', 'rectification_reason', 'rectification_note', 'rectified_by_email', 'rectified_at',
            ], function (array $row) use (&$rowIssues): ?array {
                return $this->validClassificationRow($row, $rowIssues);
            }),

            'self_assessment_templates' => $this->whitelistRows($decoded, 'self_assessment_templates', ['ulid', 'name', 'is_active', 'assessment_profile_version_ulid', 'class_ulid'], function (array $row) use (&$rowIssues): ?array {
                return $this->validSelfAssessmentTemplateRow($row, $rowIssues);
            }),
            'self_assessment_questions' => $this->whitelistRows($decoded, 'self_assessment_questions', ['template_ulid', 'role', 'prompt', 'answer_kind', 'domain_ulid', 'scale', 'sequence'], function (array $row) use (&$rowIssues): ?array {
                return $this->validSelfAssessmentQuestionRow($row, $rowIssues);
            }),
            'self_assessments' => $this->whitelistRows($decoded, 'self_assessments', ['ulid', 'enrollment_ulid', 'academic_period_ulid', 'template_ulid', 'status', 'filled_by', 'reflection', 'submitted_at', 'reviewed_at', 'reviewed_by_email'], function (array $row) use (&$rowIssues): ?array {
                return $this->validSelfAssessmentRow($row, $rowIssues);
            }),
            'self_assessment_responses' => $this->whitelistRows($decoded, 'self_assessment_responses', ['self_assessment_ulid', 'question_role', 'question_sequence', 'scale_level', 'numeric_value', 'text_value', 'boolean_value'], function (array $row) use (&$rowIssues): ?array {
                return $this->validSelfAssessmentResponseRow($row, $rowIssues);
            }),

            'interim_assessments' => $this->whitelistRows($decoded, 'interim_assessments', ['ulid', 'class_ulid', 'academic_period_ulid', 'name', 'reference_date', 'note', 'snapshot_version', 'snapshot', 'snapshot_hash', 'created_by_email'], function (array $row) use (&$rowIssues): ?array {
                return $this->validInterimAssessmentRow($row, $rowIssues);
            }),
            'evidence_records' => $this->whitelistRows($decoded, 'evidence_records', [
                'ulid', 'class_ulid', 'enrollment_ulid', 'academic_period_ulid', 'domain_ulid', 'quick_rating_scale_level',
                'occurred_at', 'kind', 'description', 'activity_include_in_report', 'homework_status',
                'participation_level', 'activity_evaluation', 'disciplinary_severity', 'created_by_email',
                // v57 (Fase 1 dos registos).
                'unavailability_reason', 'quick_phrases', 'lesson_ulid', 'materials', 'severity_scheme',
            ], function (array $row) use (&$rowIssues): ?array {
                return $this->validEvidenceRecordRow($row, $rowIssues);
            }),

            'interventions' => $this->whitelistRows($decoded, 'interventions', [
                'ulid', 'class_ulid', 'enrollment_ulid', 'participant_enrollment_ulids', 'academic_period_ulid', 'domain_ulid',
                'target_type', 'intervention_type', 'motive_code', 'motive_label', 'strategy_code', 'strategy_label',
                'objective', 'domain_relation', 'title', 'description', 'description_source', 'status', 'started_on',
                'expected_end_on', 'concluded_on', 'review_on', 'available_for_reports', 'include_in_report', 'intervention_type_label', 'purpose', 'frequency', 'tracking_indicator', 'origin', 'support_measure_level',
                'support_measure_code', 'evaluation_adaptation_code', 'legal_mapping_source', 'legal_framework_code', 'created_batch_ulid', 'support_measures', 'created_by_email',
                // v50 (EE06) — the content of a curricular adaptation.
                'curricular_changes', 'curricular_expectations', 'curricular_assessment',
            ], function (array $row) use (&$rowIssues): ?array {
                return $this->validInterventionRow($row, $rowIssues);
            }),
            'intervention_reviews' => $this->whitelistRows($decoded, 'intervention_reviews', ['ulid', 'intervention_ulid', 'reviewed_on', 'effectiveness', 'implementation', 'adequacy', 'decision', 'notes', 'reviewed_by_email'], function (array $row) use (&$rowIssues): ?array {
                return $this->validInterventionReviewRow($row, $rowIssues);
            }),

            'reports' => $this->whitelistRows($decoded, 'reports', [
                'ulid', 'type', 'title', 'tone', 'scope_kind', 'scope_label', 'starts_on', 'ends_on', 'class_ulid',
                'enrollment_ulid', 'academic_year', 'academic_year_ulid', 'academic_period_ulid', 'interim_assessment_ulid', 'assessment_moment_ulid', 'document',
                'document_version', 'document_hash', 'finalized_at', 'finalized_by_email', 'created_by_email',
                'based_on_report_ulid', 'template_key', 'template_snapshot',
            ], function (array $row) use (&$rowIssues): ?array {
                return $this->validReportRow($row, $rowIssues);
            }),

            'class_groups' => $this->whitelistRows($decoded, 'class_groups', ['ulid', 'class_ulid', 'label', 'position', 'archived_at'], function (array $row) use (&$rowIssues): ?array {
                return $this->validClassGroupRow($row, $rowIssues);
            }),
            'class_group_memberships' => $this->whitelistRows($decoded, 'class_group_memberships', ['ulid', 'class_group_ulid', 'enrollment_ulid', 'effective_from', 'effective_until'], function (array $row) use (&$rowIssues): ?array {
                return $this->validClassGroupMembershipRow($row, $rowIssues);
            }),
            'recurring_lesson_slots' => $this->whitelistRows($decoded, 'recurring_lesson_slots', ['ulid', 'class_ulid', 'class_group_ulid', 'day_of_week', 'starts_at', 'ends_at', 'starts_on', 'ends_on', 'split_lesson_key'], function (array $row) use (&$rowIssues): ?array {
                return $this->validRecurringLessonSlotRow($row, $rowIssues);
            }),
            'cancelled_lesson_occurrences' => $this->whitelistRows($decoded, 'cancelled_lesson_occurrences', ['class_ulid', 'class_group_ulid', 'recurring_lesson_slot_ulid', 'occurs_at', 'cancelled_by_email'], function (array $row) use (&$rowIssues): ?array {
                return $this->validCancelledLessonOccurrenceRow($row, $rowIssues);
            }),
            'lessons' => $this->rejectOverlappingManualLessons($this->whitelistRows($decoded, 'lessons', ['ulid', 'class_ulid', 'class_group_ulid', 'recurring_lesson_slot_ulid', 'starts_at', 'ends_at', 'lesson_number', 'lesson_number_end', 'lesson_number_manual', 'lesson_unit_key', 'status', 'outcome', 'outcome_reason', 'outcome_note', 'outcome_cause', 'outcome_teacher_situation', 'outcome_cause_note', 'outcome_recorded_at', 'outcome_recorded_by_email', 'attendance_recorded_at', 'attendance_recorded_by_email', 'created_by_email'], function (array $row) use (&$rowIssues): ?array {
                return $this->validLessonRow($row, $rowIssues);
            }), $rowIssues),
            'lesson_summaries' => $this->whitelistRows($decoded, 'lesson_summaries', ['ulid', 'lesson_ulid', 'content', 'private_notes', 'resources', 'homework', 'reviewed_at', 'reviewed_by_email'], function (array $row) use (&$rowIssues, $decoded): ?array {
                return $this->validLessonSummaryRow($row, $rowIssues, (int) $decoded['schema_version']);
            }),
            'lesson_plans' => $this->whitelistRows($decoded, 'lesson_plans', ['ulid', 'lesson_ulid', 'planned_summary', 'created_by_email'], function (array $row) use (&$rowIssues): ?array {
                return $this->validLessonPlanRow($row, $rowIssues);
            }),
            'lesson_reminders' => $this->validLessonReminderRows($decoded, $rowIssues),
            'lesson_attendances' => $this->whitelistRows($decoded, 'lesson_attendances', ['ulid', 'lesson_ulid', 'enrollment_ulid', 'status', 'updated_by_email'], function (array $row) use (&$rowIssues): ?array {
                return $this->validLessonAttendanceRow($row, $rowIssues);
            }),

            'results_analysis_notes' => $this->validResultsAnalysisNoteRows($decoded, $rowIssues),

            'instrument_student_comments' => $this->validInstrumentStudentCommentRows($decoded, $rowIssues),

            'assessment_adaptation_exceptions' => app(ValidateAdaptationExceptionRows::class)->validate($decoded, $rowIssues),

            'intervention_reading_anchors' => app(ValidateReadingAnchorRows::class)->validate($decoded, $rowIssues),

            'class_notebook_entries' => $this->validClassNotebookEntryRows($decoded, $rowIssues),
        ];

        // Schema v20 — the chains of rectifications are judged as a whole, after
        // every row is valid on its own: a row that points at another needs that
        // other to be there, and a cell that cannot be trusted is not restored.
        $canonical['classifications'] = $this->classificationChains->validate($canonical['classifications'], $rowIssues);

        // Schema v15 — the follow-up cases and the «Registado no Inovar»
        // declarations (ValidateRecordFollowupRows). Absent in a backup ≤14.
        $followups = $this->followupRows->validate($decoded, $rowIssues);
        $canonical['record_followup_cases'] = $followups['cases'];
        $canonical['record_followup_confirmations'] = $followups['confirmations'];

        // Schema v17 — the exporter's own non-teaching timetable activities.
        // Absent in a backup ≤16: `?? []`, zero rows, never an error.
        $canonical['timetable_activities'] = $this->validTimetableActivityRows($decoded, $rowIssues);

        // Schema v31 (E13) — the exporter's own accompaniments. Absent in a backup
        // ≤30: `?? []`, zero rows, never an error.
        $canonical['accompaniments'] = $this->validAccompanimentRows($decoded, $rowIssues);

        // Schema v36 (E13, EE10) — the exporter's own individual goals, with their
        // observations and reviews. Absent in a backup ≤35: zero rows, never an error.
        $canonical['student_goals'] = app(ValidateStudentGoalRows::class)->validate($decoded, $rowIssues);

        // Schema v56 — um número de estudante não se repete na mesma unidade: a segunda ficha é recusada, com a sua inscrição.
        $canonical = $this->withoutRepeatedStudentNumbers($canonical, $rowIssues);

        // Schema v56 — the stable year reference of the rows that point at a year: when the file carries it
        // and the year is in the file, the designation must be that year's. A row that says otherwise is refused.
        $canonical = $this->withCoherentYearReferences($canonical, $rowIssues);

        // Schema v55/v56 (ensino superior) — regimes, components, scores, improvements, exam attempts and
        // score history of the higher education units. Absent in a backup ≤54 (≤55 for the history): zero rows, never an error.
        $canonical = [...$canonical, ...app(ValidateHigherEducationRows::class)->validate($decoded, $rowIssues)];

        // Schema v37 (E13, contributo 1, decisão 4) — the exporter's own diary tags and their marks
        // on the system set. Absent in a backup ≤36: zero rows, never an error.
        $diaryTags = app(ValidateDiaryTagRows::class)->validate($decoded, $rowIssues);
        $canonical['diary_tags'] = $diaryTags['diary_tags'];
        $canonical['diary_tag_preferences'] = $diaryTags['diary_tag_preferences'];

        // Schema v38 (E13, contributo 1, decisão 1) — the exporter's own finalized evaluation
        // syntheses. Absent in a backup ≤37: zero rows, never an error.
        $canonical['accompaniment_syntheses'] = app(ValidateAccompanimentSynthesisRows::class)->validate($decoded, $rowIssues);

        // Schema v39 (E13, contributo 1, decisão 5) — the parts of the students' pedagogical
        // profiles the exporter wrote last. Absent in a backup ≤38: zero rows, never an error.
        $canonical['student_pedagogical_profiles'] = app(ValidatePedagogicalProfileRows::class)->validate($decoded, $rowIssues);

        // Schema v41 (§10.22) — the exporter's own pedagogical notebook entries. Absent in a
        // backup ≤40: zero rows, never an error.
        $canonical['student_notebook_entries'] = app(ValidateStudentNotebookRows::class)->validate($decoded, $rowIssues);
        // Schema v42 (E14) — the exporter's own external collaboration requests, with their
        // events. Absent in a backup ≤41: zero rows, never an error.
        $canonical['collaboration_requests'] = app(ValidateCollaborationRequestRows::class)->validate($decoded, $rowIssues);

        // Schema v43 (E13, EE17) — the exporter's own resources and strategies and the references to
        // them in the exporter's goals and sessions. Absent in a backup ≤42: zero rows, never an error.
        $resources = app(ValidatePedagogicalResourceRows::class)->validate($decoded, $rowIssues);
        $canonical['pedagogical_resources'] = $resources['pedagogical_resources'];
        $canonical['pedagogical_resource_links'] = $resources['pedagogical_resource_links'];

        // Schema v61 (P8.2) — the exporter's own descriptors. Absent in a backup ≤60: zero rows, never an error.
        $canonical['descriptors'] = app(ValidateDescriptorRows::class)->validate($decoded, $rowIssues);

        // Schema v63 — the exporter's own learnings and the associations of the elements carried. Absent in a
        // backup ≤62: zero rows, never an error.
        $learnings = app(ValidateLearningRows::class)->validate($decoded, $rowIssues);
        $canonical['learning_entries'] = $learnings['learning_entries'];
        $canonical['learning_links'] = $learnings['learning_links'];

        // Schema v62 — characterisations, decisions per domain, windows of non-attendance, external results,
        // calendar events and exceptions, lesson sequences and «different students» marks. Absent in a backup
        // ≤61: zero rows, never an error.
        $canonical = [...$canonical, ...app(ValidateCompletenessRows::class)->validate($decoded, $rowIssues)];

        // Schema v57 (Fase 1 dos registos) — the exporter's own customisation of the materials
        // catalogue. Absent in a backup ≤56: zero rows, never an error.
        $canonical['record_material_preferences'] = app(ValidateRecordPhaseOneRows::class)->preferences($decoded['record_material_preferences'] ?? []);

        // Schema v57 — «Advertência (G2) associada aos factos». Only the shape here; whether a link
        // is written is decided when both records are written (WritePedagogicalRecords).
        $canonical['evidence_record_consequences'] = app(ValidateRecordPhaseOneRows::class)->consequences($decoded['evidence_record_consequences'] ?? []);

        // Schema v19 — the exporter's own per-session records of those
        // activities. Absent in a backup ≤18: `?? []`, zero rows, never an error.
        $canonical['timetable_activity_occurrences'] = $this->validTimetableActivitySessionRows($decoded, $rowIssues);

        // Schema v21 — the history of the corrections of the exporter's own lesson outcomes.
        // Absent in a backup ≤20: `?? []`, zero rows, never an error.
        $canonical['lesson_outcome_rectifications'] = $this->validLessonOutcomeRectificationRows($decoded, $rowIssues);

        // Schema v25 — the saved Pautas and the consolidation moments that group them
        // (ValidateAssessmentMomentRows). Absent in a backup ≤24: `?? []`, zero rows, never an error.
        $moments = $this->assessmentMomentRows->validate($decoded, $rowIssues);
        $canonical['evaluation_sheet_exports'] = $moments['sheets'];
        $canonical['assessment_moments'] = $moments['moments'];

        return ['canonical' => $canonical, 'schemaCompatibility' => $compatibility, 'rowIssues' => $rowIssues];
    }

    /**
     * A translated string, never the string|array union __() is typed to
     * return — every call site here passes a literal key with no
     * placeholders that could resolve to anything but a string.
     */
    /**
     * @param  array<string, string>  $replace
     */
    private function t(string $key, array $replace = []): string
    {
        return (string) __($key, $replace);
    }

    /**
     * @param  array<string, mixed>  $decoded
     */
    private function requireField(array $decoded, string $field): void
    {
        if (! array_key_exists($field, $decoded)) {
            throw BackupValidationException::missingRequiredField($field);
        }
    }

    /**
     * @param  array<string, mixed>  $decoded
     * @return array{ulid: string, name: string, type: string}
     */
    private function validOrganizationBlock(array $decoded): array
    {
        $organization = $decoded['organization'] ?? null;

        if (! is_array($organization)
            || ! $this->isUlid($organization['ulid'] ?? null)
            || ! is_string($organization['name'] ?? null)
            || ! in_array($organization['type'] ?? null, ['personal', 'institutional'], true)
        ) {
            throw BackupValidationException::missingRequiredField('organization');
        }

        return ['ulid' => $organization['ulid'], 'name' => $organization['name'], 'type' => $organization['type']];
    }

    /**
     * @param  array<string, mixed>  $decoded
     * @param  list<string>  $allowedKeys
     * @param  Closure(array<string, mixed>): (array<string, mixed>|null)  $rowValidator
     * @return list<array<string, mixed>>
     */
    private function whitelistRows(array $decoded, string $key, array $allowedKeys, Closure $rowValidator): array
    {
        $rows = $decoded[$key] ?? [];

        if (! is_array($rows)) {
            return [];
        }

        $result = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $whitelisted = array_intersect_key($row, array_flip($allowedKeys));
            $validated = $rowValidator($whitelisted);

            if ($validated !== null) {
                $result[] = $validated;
            }
        }

        return $result;
    }

    /**
     * Schema v21 — the history of the corrections the exporting teacher made to the outcome of
     * their own lessons. An invalid row is reported and skipped, never a refused file; the
     * reason is a fixed sentence that carries neither the motive nor any value.
     *
     * @param  array<string, mixed>  $decoded
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return list<array<string, mixed>>
     */
    private function validLessonOutcomeRectificationRows(array $decoded, array &$rowIssues): array
    {
        $rowsIn = $decoded['lesson_outcome_rectifications'] ?? [];

        if (! is_array($rowsIn)) {
            return [];
        }

        $allowedKeys = ['ulid', 'lesson_ulid', 'rectified_by_email', 'rectified_at', 'kind', 'previous', 'current', 'motive'];
        $seen = [];
        $validated = [];

        foreach ($rowsIn as $row) {
            if (! is_array($row)) {
                continue;
            }

            $row = array_intersect_key($row, array_flip($allowedKeys));
            $ulid = $row['ulid'] ?? null;
            $reportUlid = is_string($ulid) && $this->isUlid($ulid) ? $ulid : null;

            $previous = $this->validRectificationSnapshot($row['previous'] ?? null);
            $current = $this->validRectificationSnapshot($row['current'] ?? null);
            $motive = is_string($row['motive'] ?? null) ? trim($row['motive']) : '';
            $at = $this->nullableDateTime($row['rectified_at'] ?? null);
            $kind = $row['kind'] ?? null;

            $valid = $this->isUlid($ulid)
                && $this->isUlid($row['lesson_ulid'] ?? null)
                && $previous !== null && $current !== null && $previous !== $current
                && in_array($kind, [LessonOutcomeRectification::KIND_OUTCOME, LessonOutcomeRectification::KIND_DETAILS, LessonOutcomeRectification::KIND_ADMINISTRATIVE], true)
                && mb_strlen($motive, 'UTF-8') >= 3 && mb_strlen($motive, 'UTF-8') <= 200
                && $at !== null && strtotime($at) !== false;

            if (! $valid) {
                $rowIssues[] = ['domain' => 'lesson_outcome_rectifications', 'ulid' => $reportUlid, 'reason' => $this->t('Correção de resultado com campos em falta ou inválidos.')];

                continue;
            }

            if (isset($seen[$ulid])) {
                $rowIssues[] = ['domain' => 'lesson_outcome_rectifications', 'ulid' => $reportUlid, 'reason' => $this->t('Correção duplicada neste ficheiro.')];

                continue;
            }

            $seen[$ulid] = true;
            $validated[] = [
                'ulid' => $ulid,
                'lesson_ulid' => $row['lesson_ulid'],
                'rectified_by_email' => $this->nullableString($row['rectified_by_email'] ?? null),
                'rectified_at' => Carbon::parse($at)->toIso8601String(),
                'kind' => $kind,
                'previous' => $previous,
                'current' => $current,
                'motive' => $motive,
            ];
        }

        return $validated;
    }

    /**
     * The six outcome fields of a correction, each with a value its enum accepts (or null) —
     * including the legacy `not_informed` situation a row may legitimately carry.
     *
     * @return array<string, string|null>|null
     */
    private function validRectificationSnapshot(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $fields = ['outcome', 'reason', 'note', 'cause', 'situation', 'cause_note'];
        $snapshot = [];

        foreach ($fields as $field) {
            $item = $value[$field] ?? null;

            if ($item !== null && ! is_string($item)) {
                return null;
            }

            $snapshot[$field] = $item;
        }

        $valid = $snapshot['outcome'] !== null && LessonOutcome::tryFrom($snapshot['outcome']) !== null
            && $snapshot['outcome'] !== LessonOutcome::Taught->value
            && ($snapshot['reason'] === null || TeacherAbsenceReason::tryFrom($snapshot['reason']) !== null)
            && ($snapshot['cause'] === null || LessonNotHeldCause::tryFrom($snapshot['cause']) !== null)
            && ($snapshot['situation'] === null || TeacherStrikeSituation::tryFrom($snapshot['situation']) !== null)
            && ($snapshot['note'] === null || mb_strlen($snapshot['note'], 'UTF-8') <= 160)
            && ($snapshot['cause_note'] === null || mb_strlen($snapshot['cause_note'], 'UTF-8') <= 160);

        return $valid ? $snapshot : null;
    }

    private function isUlid(mixed $value): bool
    {
        return is_string($value) && Str::isUlid($value);
    }

    /**
     * @param  array<string, mixed>  $canonical
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>
     */
    private function withCoherentYearReferences(array $canonical, array &$rowIssues): array
    {
        // A year is identified by (level, institution, designation): the same identity twice in one file
        // would be two rows for one year, and the unique index would refuse the second on restore.
        $identities = [];
        $canonical['academic_years'] = array_values(array_filter($canonical['academic_years'] ?? [], function (array $year) use (&$identities, &$rowIssues): bool {
            $level = EducationLevel::tryFrom((string) ($year['education_level'] ?? 'school')) ?? EducationLevel::School;
            $identity = $level->value."\0".InstitutionKey::forYear($level, $year['institution_name'] ?? null)."\0".$year['label'];

            if (isset($identities[$identity])) {
                $rowIssues[] = ['domain' => 'academic_years', 'ulid' => $year['ulid'], 'reason' => $this->t('Ano letivo repetido neste ficheiro (mesmo nível, instituição e designação).')];

                return false;
            }

            $identities[$identity] = true;

            return true;
        }));

        $labelsByUlid = [];

        foreach ($canonical['academic_years'] as $year) {
            $labelsByUlid[$year['ulid']] = $year['label'];
        }

        $stable = (int) ($canonical['schema_version'] ?? 0) >= 56;

        foreach (['classes', 'academic_periods', 'assessment_profiles', 'reports'] as $domain) {
            $canonical[$domain] = array_values(array_filter($canonical[$domain] ?? [], function (array $row) use ($domain, $labelsByUlid, $stable, &$rowIssues): bool {
                $reference = $row['academic_year_ulid'] ?? null;

                // Num ficheiro ≤55 a referência estável não existe: resolve-se só pela designação, dentro do nível.
                if (! $stable) {
                    return true;
                }

                // Esquema ≥56: quem aponta para um ano traz o ulid, e o ulid tem de ser de um ano que o ficheiro tem
                // (um ano recusado deixa as suas linhas sem ano) com a mesma designação. Nunca se procura pela designação.
                $points = ($row['academic_year'] ?? null) !== null;

                if (($points && $reference === null) || ($reference !== null && ! isset($labelsByUlid[$reference])) || ($reference !== null && $labelsByUlid[$reference] !== ($row['academic_year'] ?? null))) {
                    $rowIssues[] = ['domain' => $domain, 'ulid' => $row['ulid'] ?? null, 'reason' => $this->t('O ano letivo referido não existe, ou não corresponde ao ano do ficheiro.')];

                    return false;
                }

                return true;
            }));
        }

        return $canonical;
    }

    /**
     * @param  array<string, mixed>  $canonical
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>
     */
    private function withoutRepeatedStudentNumbers(array $canonical, array &$rowIssues): array
    {
        $normalizer = new StudentListNormalizer;
        $numbers = [];

        foreach ($canonical['students'] ?? [] as $student) {
            if (isset($student['school_number'])) {
                $numbers[$student['ulid']] = $normalizer->numberKey($student['school_number']);
            }
        }

        $seen = [];
        $refused = [];
        // A ficha recusada é identificada pelo código (pseudónimo) e pela unidade, nunca pelo nome nem pelo número.
        $codes = array_column(array_filter($canonical['students'] ?? [], 'is_array'), 'pseudonym_code', 'ulid');
        $unitLabels = array_column(array_filter($canonical['classes'] ?? [], 'is_array'), 'label', 'ulid');

        foreach ($canonical['enrollments'] ?? [] as $enrollment) {
            $key = $numbers[$enrollment['student_ulid'] ?? ''] ?? null;

            if ($key === null) {
                continue;
            }

            $slot = $enrollment['class_ulid']."\0".$key;

            if (isset($seen[$slot]) && $seen[$slot] !== $enrollment['student_ulid']) {
                $refused[$enrollment['student_ulid']] = true;
                $rowIssues[] = ['domain' => 'students', 'ulid' => is_string($enrollment['student_ulid']) ? $enrollment['student_ulid'] : null, 'reason' => $this->t(
                    'Número de estudante repetido na unidade curricular «:unit»: a ficha :code tem o mesmo número que outra ficha desta unidade e não é restaurada (fica a primeira).',
                    ['unit' => (string) ($unitLabels[$enrollment['class_ulid']] ?? '—'), 'code' => (string) ($codes[$enrollment['student_ulid']] ?? '—')],
                )];

                continue;
            }

            $seen[$slot] = $enrollment['student_ulid'];
        }

        if ($refused !== []) {
            $canonical['students'] = array_values(array_filter($canonical['students'], fn (array $student): bool => ! isset($refused[$student['ulid']])));
        }

        return $canonical;
    }

    private function nullableUlid(mixed $value): ?string
    {
        return $this->isUlid($value) ? $value : null;
    }

    /**
     * The stricter sibling of `nullableUlid()`, for a field this importer
     * later relies on to be either genuinely absent OR a real reference —
     * never a third, silent state. `nullableUlid()` coerces anything
     * malformed to `null`, which is correct for a field where "we could not
     * read it" and "there truly is none" are meant to be the same thing.
     * They are NOT the same thing for a lesson-domain parent reference
     * (`class_group_ulid`, `recurring_lesson_slot_ulid`, …): a `null`
     * there means "the whole class" to `BuildLessonsPlan`/`WriteLessons`,
     * a materially different fact than "a group was named and this
     * importer could not read which one". Coercing the latter into the
     * former would silently turn a T1 lesson into a whole-class one.
     *
     * Absent key or explicit JSON `null` → allowed, `value: null`. Present
     * but not a valid ulid (wrong type, empty string, malformed shape) →
     * the row is unsafe and must be dropped entirely, never partially
     * written with this one field quietly blanked.
     *
     * @return array{ok: true, value: string|null}|array{ok: false}
     */
    private function optionalUlidOrInvalidate(mixed $value): array
    {
        if ($value === null) {
            return ['ok' => true, 'value' => null];
        }

        return $this->isUlid($value) ? ['ok' => true, 'value' => $value] : ['ok' => false];
    }

    /**
     * The teacher's note on a question (v22): text up to the column's own limit,
     * or null. Anything else, or a longer text, is read as «no note» — never a
     * refused row, because the note is metadata and the question stands without it.
     */
    private function criterionNote(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' && mb_strlen($value) <= InstrumentItem::NOTE_MAX_LENGTH ? $value : null;
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * The school's own INOVAR code for a band: any short text without spaces,
     * as long as the column allows. Longer than that it cannot be stored, and
     * a band without a code simply blocks the export with a clear message.
     */
    private function inovarCode(mixed $value): ?string
    {
        $code = is_string($value) ? trim($value) : '';

        return $code !== '' && mb_strlen($code) <= InovarCodeResolver::MAX_LENGTH && preg_match('/\s/u', $code) !== 1 ? $code : null;
    }

    private function nullableNumeric(mixed $value): ?string
    {
        return is_scalar($value) && is_numeric($value) ? (string) $value : null;
    }

    /**
     * @return list<string>|null
     */
    private function nullableStringList(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $strings = array_values(array_filter($value, fn (mixed $item): bool => is_string($item) && $item !== ''));

        return $strings;
    }

    private function nullableInt(mixed $value): ?int
    {
        return is_int($value) ? $value : null;
    }

    private function nullableBool(mixed $value): ?bool
    {
        return is_bool($value) ? $value : null;
    }

    private function nullableDate(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }

    private function nullableDateTime(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * A reference to a Scale — {ulid, name, is_system} — used wherever a
     * profile version, an instrument, an item or a question points at one.
     * `is_system` decides how BuildImportPlan resolves it later: a system
     * scale is matched by name only (every database seeds its own copy
     * with its own ulid, so ulids never line up across databases for
     * reference/seeded data — §12 of the import brief); a custom scale is
     * matched/created by ulid, same as any other org-owned row.
     *
     * @return array{ulid: string|null, name: string, is_system: bool}|null
     */
    private function validScaleRef(mixed $value): ?array
    {
        if (! is_array($value) || ! is_string($value['name'] ?? null) || $value['name'] === '' || ! is_bool($value['is_system'] ?? null)) {
            return null;
        }

        return ['ulid' => $this->nullableUlid($value['ulid'] ?? null), 'name' => $value['name'], 'is_system' => $value['is_system']];
    }

    /**
     * A reference to a ScaleLevel — {scale: ScaleRef, code} — resolved
     * together with its parent scale, since a level has no identity of its
     * own outside it.
     *
     * @return array{scale: array{ulid: string|null, name: string, is_system: bool}, code: string}|null
     */
    private function validScaleLevelRef(mixed $value): ?array
    {
        if (! is_array($value) || ! is_string($value['code'] ?? null) || $value['code'] === '') {
            return null;
        }

        $scale = $this->validScaleRef($value['scale'] ?? null);

        return $scale === null ? null : ['scale' => $scale, 'code' => $value['code']];
    }

    /**
     * A reference to an InstrumentType — {ulid, code, is_system} — same
     * system-vs-custom matching rule as a scale reference.
     *
     * @return array{ulid: string|null, code: string, is_system: bool}|null
     */
    private function validInstrumentTypeRef(mixed $value): ?array
    {
        if (! is_array($value) || ! is_string($value['code'] ?? null) || $value['code'] === '' || ! is_bool($value['is_system'] ?? null)) {
            return null;
        }

        return ['ulid' => $this->nullableUlid($value['ulid'] ?? null), 'code' => $value['code'], 'is_system' => $value['is_system']];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validClassRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;

        if (! $this->isUlid($ulid) || ! is_string($row['label'] ?? null) || $row['label'] === ''
            || ClassStatus::tryFrom((string) ($row['status'] ?? '')) === null
            || ! is_string($row['academic_year'] ?? null) || $row['academic_year'] === ''
        ) {
            $rowIssues[] = ['domain' => 'classes', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        return [
            'ulid' => $ulid,
            'created_batch_ulid' => $this->nullableUlid($row['created_batch_ulid'] ?? null),
            'label' => $row['label'],
            // Ausente num backup anterior à v8 — e aí a turma era, por
            // definição, uma turma normal. Qualquer valor que não seja o
            // booleano true também o é.
            'is_support_class' => ($row['is_support_class'] ?? false) === true,
            // Schema v62 — o ano de escolaridade (≤16, como no formulário da turma); ausente ou inválido ⇒ sem ano.
            'grade_level' => is_string($row['grade_level'] ?? null) && trim($row['grade_level']) !== '' && mb_strlen($row['grade_level']) <= 16 ? $row['grade_level'] : null,
            'status' => $row['status'],
            // Schema v62 — a data de arquivo; ausente ou inválida ⇒ não arquivada, como antes.
            'archived_at' => $this->pastInstant($row['archived_at'] ?? null),
            // Schema v62 — a cor da turma; ausente ou desconhecida ⇒ escolhe-se uma, como antes.
            'identity_tone' => is_string($row['identity_tone'] ?? null) && ClassIdentityTone::tryFrom($row['identity_tone']) !== null ? $row['identity_tone'] : null,
            'academic_year' => $row['academic_year'],
            // Schema v56 — a referência estável do ano; ausente num ficheiro ≤55 (resolve-se pela designação).
            'academic_year_ulid' => $this->nullableUlid($row['academic_year_ulid'] ?? null),
            'subject' => $this->nullableString($row['subject'] ?? null),
            // Schema v62 — a referência estável da disciplina; ausente ⇒ resolve-se pelo nome (SubjectReference).
            'subject_ulid' => $this->nullableUlid($row['subject_ulid'] ?? null),
            'assessment_profile_version_ulid' => $this->nullableUlid($row['assessment_profile_version_ulid'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validStudentRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;

        if (! $this->isUlid($ulid) || ! is_string($row['pseudonym_code'] ?? null) || $row['pseudonym_code'] === '') {
            $rowIssues[] = ['domain' => 'students', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        $student = [
            'ulid' => $ulid,
            'pseudonym_code' => $row['pseudonym_code'],
            'display_name' => $this->nullableString($row['display_name'] ?? null),
        ];

        // Schema v56 — o número de processo, só de estudantes do superior. Ausente (escola, ≤55) ⇒ sem chave.
        if (array_key_exists('school_number', $row) && $row['school_number'] !== null) {
            $number = $row['school_number'];
            $normalizer = new StudentListNormalizer;

            if (! is_string($number) || $normalizer->trim($number) === '' || mb_strlen($number) > self::MAX_SCHOOL_NUMBER || $normalizer->isEmail($number)) {
                $rowIssues[] = ['domain' => 'students', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => $this->t('Número de estudante inválido (vazio, com mais de :max caracteres ou com aspeto de correio eletrónico).', ['max' => (string) self::MAX_SCHOOL_NUMBER])];

                return null;
            }

            $student['school_number'] = $number;
        }

        // Schema v62 — the date of birth. Absent (≤61) ⇒ no key, so an older file plans exactly as before. A value
        // that is not a real date in the past is read as «not recorded», never a refused student.
        if (array_key_exists('birth_date', $row) && $row['birth_date'] !== null) {
            $student['birth_date'] = $this->pastBirthDate($row['birth_date']);
        }

        return $student;
    }

    /**
     * A date of birth as the restore accepts it: a real date, from 1900 to today. Anything else is «not
     * recorded» — never a refused student.
     */
    private function pastBirthDate(mixed $raw): ?string
    {
        $birthDate = $this->nullableDate($raw);

        return $birthDate !== null && checkdate((int) substr($birthDate, 5, 2), (int) substr($birthDate, 8, 2), (int) substr($birthDate, 0, 4))
            && $birthDate >= '1900-01-01' && $birthDate <= now()->toDateString() ? $birthDate : null;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validEnrollmentRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;
        $classUlid = $row['class_ulid'] ?? null;
        $studentUlid = $row['student_ulid'] ?? null;

        if (! $this->isUlid($ulid) || ! $this->isUlid($classUlid) || ! $this->isUlid($studentUlid)
            || EnrollmentStatus::tryFrom((string) ($row['status'] ?? '')) === null
            // Schema v58. Ausente ou null numa cópia anterior; um valor desconhecido recusa a linha.
            || (($row['status_reason'] ?? null) !== null && (! is_string($row['status_reason']) || EnrollmentStatusReason::tryFrom($row['status_reason']) === null))
        ) {
            $rowIssues[] = ['domain' => 'enrollments', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        return [
            'ulid' => $ulid,
            'class_ulid' => $classUlid,
            'student_ulid' => $studentUlid,
            'status' => $row['status'],
            'status_reason' => $row['status_reason'] ?? null,
            'enrolled_on' => $this->nullableDate($row['enrolled_on'] ?? null),
            'left_on' => $this->nullableDate($row['left_on'] ?? null),
            'class_number' => $this->nullableInt($row['class_number'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validAcademicPeriodRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;

        if (! $this->isUlid($ulid) || ! is_string($row['academic_year'] ?? null) || $row['academic_year'] === ''
            || ! is_string($row['label'] ?? null) || $row['label'] === ''
            || AcademicPeriodKind::tryFrom((string) ($row['kind'] ?? '')) === null
            || ! is_int($row['sequence'] ?? null)
            || $this->nullableDate($row['starts_on'] ?? null) === null
            || $this->nullableDate($row['ends_on'] ?? null) === null
            || AcademicPeriodStatus::tryFrom((string) ($row['status'] ?? '')) === null
        ) {
            $rowIssues[] = ['domain' => 'academic_periods', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        return [
            'ulid' => $ulid,
            'academic_year' => $row['academic_year'],
            'academic_year_ulid' => $this->nullableUlid($row['academic_year_ulid'] ?? null),
            'label' => $row['label'],
            'kind' => $row['kind'],
            'sequence' => $row['sequence'],
            'starts_on' => $row['starts_on'],
            'ends_on' => $row['ends_on'],
            'status' => $row['status'],
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validAcademicYearRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;
        $startsOn = $this->nullableDate($row['starts_on'] ?? null);
        $endsOn = $this->nullableDate($row['ends_on'] ?? null);

        if (! $this->isUlid($ulid) || ! is_string($row['label'] ?? null) || $row['label'] === '' || mb_strlen($row['label']) > 32
            || $startsOn === null || $endsOn === null || $endsOn <= $startsOn
            || AcademicYearStatus::tryFrom((string) ($row['status'] ?? '')) === null
            || ! is_string($row['country_code'] ?? null) || mb_strlen($row['country_code']) !== 2
            || ! (is_string($row['region_code'] ?? null) || ($row['region_code'] ?? null) === null)
            || (is_string($row['region_code'] ?? null) && mb_strlen($row['region_code']) > 8)
            // Schema v55 — absent in a backup ≤54 (a school year); present, it is a known level
            // and an institution name that fits the column.
            || (array_key_exists('education_level', $row) && ($row['education_level'] === null || EducationLevel::tryFrom((string) $row['education_level']) === null))
            || ! (($row['institution_name'] ?? null) === null || (is_string($row['institution_name']) && mb_strlen($row['institution_name']) <= 160))
            || ! (($row['institution_key'] ?? null) === null || (is_string($row['institution_key']) && mb_strlen($row['institution_key']) <= 160))
            // Schema v56 — a chave é derivada do nome: uma que não bata certo com ele foi adulterada.
            || (is_string($row['institution_key'] ?? null)
                && $row['institution_key'] !== InstitutionKey::forYear(EducationLevel::tryFrom((string) ($row['education_level'] ?? 'school')) ?? EducationLevel::School, is_string($row['institution_name'] ?? null) ? $row['institution_name'] : null))
        ) {
            $rowIssues[] = ['domain' => 'academic_years', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        return [
            'ulid' => $ulid, 'label' => $row['label'], 'starts_on' => $row['starts_on'], 'ends_on' => $row['ends_on'],
            'status' => $row['status'], 'country_code' => $row['country_code'], 'region_code' => $row['region_code'] ?? null,
            // Schema v55 — `null` when the file does not say (a backup ≤54): it restores as a school year.
            'education_level' => $row['education_level'] ?? null,
            'institution_name' => is_string($row['institution_name'] ?? null) && $row['institution_name'] !== '' ? $row['institution_name'] : null,
            // Schema v56 — só informativa: a chave recalcula-se sempre do nome ao restaurar (`InstitutionKey`).
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validSubjectRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;

        if (! $this->isUlid($ulid) || ! is_string($row['name'] ?? null) || $row['name'] === '' || mb_strlen($row['name']) > 120
            || ! is_string($row['code'] ?? null) || $row['code'] === '' || mb_strlen($row['code']) > 32) {
            $rowIssues[] = ['domain' => 'subjects', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        return ['ulid' => $ulid, 'name' => $row['name'], 'code' => $row['code']];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validScaleRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;
        $allowedKinds = ['numeric', 'level', 'percentage', 'qualitative', 'custom'];

        if (! $this->isUlid($ulid) || ! is_string($row['name'] ?? null) || $row['name'] === ''
            || ! in_array($row['kind'] ?? null, $allowedKinds, true)
            || ! is_bool($row['is_system'] ?? null)
        ) {
            $rowIssues[] = ['domain' => 'scales', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        $levelsIn = $row['levels'] ?? [];
        $levels = is_array($levelsIn) ? array_values(array_filter(array_map(
            fn (mixed $level): ?array => $this->validScaleLevelInline($level),
            array_filter($levelsIn, 'is_array'),
        ))) : [];

        return [
            'ulid' => $ulid,
            'name' => $row['name'],
            'kind' => $row['kind'],
            'is_system' => $row['is_system'],
            'min_value' => $this->nullableNumeric($row['min_value'] ?? null),
            'max_value' => $this->nullableNumeric($row['max_value'] ?? null),
            'levels' => $levels,
        ];
    }

    /**
     * A level nested directly under its scale — no ulid, no row-issue entry
     * of its own; a malformed level is simply dropped from its scale
     * (mirrors how a malformed item is dropped from its instrument).
     *
     * @param  array<string, mixed>  $level
     * @return array<string, mixed>|null
     */
    private function validScaleLevelInline(array $level): ?array
    {
        if (! is_string($level['code'] ?? null) || $level['code'] === ''
            || ! is_string($level['label'] ?? null) || $level['label'] === ''
            || ! is_int($level['sequence'] ?? null)
            || ! is_bool($level['is_negative'] ?? null)
        ) {
            return null;
        }

        return [
            'code' => $level['code'],
            'label' => $level['label'],
            'inovar_code' => $this->inovarCode($level['inovar_code'] ?? null),
            'sequence' => $level['sequence'],
            'numeric_value' => $this->nullableNumeric($level['numeric_value'] ?? null),
            'normalized_value' => $this->nullableNumeric($level['normalized_value'] ?? null),
            'band_min_normalized' => $this->nullableNumeric($level['band_min_normalized'] ?? null),
            'band_max_normalized' => $this->nullableNumeric($level['band_max_normalized'] ?? null),
            'is_negative' => $level['is_negative'],
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validInstrumentTypeRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;

        if (! $this->isUlid($ulid) || ! is_string($row['name'] ?? null) || $row['name'] === ''
            || ! is_string($row['code'] ?? null) || $row['code'] === ''
            || ! is_bool($row['is_system'] ?? null) || ! is_bool($row['is_active'] ?? null)
        ) {
            $rowIssues[] = ['domain' => 'instrument_types', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        return [
            'ulid' => $ulid,
            'name' => $row['name'],
            'code' => $row['code'],
            'is_system' => $row['is_system'],
            'default_purpose' => $this->nullableString($row['default_purpose'] ?? null),
            'is_active' => $row['is_active'],
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validDomainRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;

        if (! $this->isUlid($ulid) || ! is_string($row['name'] ?? null) || $row['name'] === ''
            || ! is_string($row['code'] ?? null) || $row['code'] === ''
            || ! is_int($row['sequence'] ?? null) || ! is_bool($row['is_active'] ?? null)
        ) {
            $rowIssues[] = ['domain' => 'domains', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        return [
            'ulid' => $ulid,
            'name' => $row['name'],
            'code' => $row['code'],
            'subject' => $this->nullableString($row['subject'] ?? null),
            // Schema v62 — a referência estável da disciplina; ausente ⇒ resolve-se pelo nome (SubjectReference).
            'subject_ulid' => $this->nullableUlid($row['subject_ulid'] ?? null),
            'parent_domain_ulid' => $this->nullableUlid($row['parent_domain_ulid'] ?? null),
            'sequence' => $row['sequence'],
            'is_active' => $row['is_active'],
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validProfileRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;

        if (! $this->isUlid($ulid) || ! is_string($row['name'] ?? null) || $row['name'] === ''
            || ! is_bool($row['is_institutional_template'] ?? null)
            // `archived_at` (schema v30) é opcional: ausente ou nulo = não arquivado.
            || (($row['archived_at'] ?? null) !== null && (! is_string($row['archived_at']) || strtotime($row['archived_at']) === false))
        ) {
            $rowIssues[] = ['domain' => 'assessment_profiles', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        return [
            'ulid' => $ulid,
            'name' => $row['name'],
            'description' => $this->nullableString($row['description'] ?? null),
            'academic_year' => $this->nullableString($row['academic_year'] ?? null),
            'academic_year_ulid' => $this->nullableUlid($row['academic_year_ulid'] ?? null),
            'subject' => $this->nullableString($row['subject'] ?? null),
            // Schema v62 — a referência estável da disciplina; ausente ⇒ resolve-se pelo nome (SubjectReference).
            'subject_ulid' => $this->nullableUlid($row['subject_ulid'] ?? null),
            // Kept for backups written before schema_version 6 (see
            // BackupSchemaCompatibility): they carry only the old singular
            // field. grade_levels is the new, possibly-plural field; a backup
            // that lacks it entirely (nullable) falls back to grade_level
            // downstream (BuildAssessmentStructurePlan/WriteAssessmentStructure).
            'grade_level' => $this->nullableString($row['grade_level'] ?? null),
            'grade_levels' => $this->nullableStringList($row['grade_levels'] ?? null),
            'is_institutional_template' => $row['is_institutional_template'],
            'archived_at' => $this->nullableString($row['archived_at'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validProfileVersionRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;
        $profileUlid = $row['profile_ulid'] ?? null;

        if (! $this->isUlid($ulid) || ! $this->isUlid($profileUlid)
            || ! is_int($row['version_number'] ?? null)
            || ProfileVersionStatus::tryFrom((string) ($row['status'] ?? '')) === null
            || ! is_bool($row['is_current'] ?? null)
            || ! is_string($row['domain_weight_mode'] ?? null) || $row['domain_weight_mode'] === ''
            || ! is_string($row['period_result_mode'] ?? null) || $row['period_result_mode'] === ''
            || ! is_int($row['rounding_scale'] ?? null)
            || ! is_string($row['rounding_stage'] ?? null) || $row['rounding_stage'] === ''
        ) {
            $rowIssues[] = ['domain' => 'assessment_profile_versions', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        // UMA VERSÃO IMPORTADA NÃO PASSA PELA ATIVAÇÃO: o ficheiro traz o
        // `status` já escrito, por isso a guarda do ActivateProfileVersion não
        // a vê. Sem esta rejeição, um backup de outra instalação traria um
        // perfil ativo com uma regra que este motor não cumpre — e as notas
        // sairiam calculadas por outra regra, em silêncio.
        $unsupported = SupportedCalculationRules::firstUnsupported($row);

        if ($unsupported !== null) {
            $rowIssues[] = [
                'domain' => 'assessment_profile_versions',
                'ulid' => is_string($ulid) ? $ulid : null,
                'reason' => $this->t('A regra «:field = :value» não está implementada no cálculo desta versão da aplicação (só «:supported»), por isso esta versão de perfil não pode ser importada.', [
                    'field' => $unsupported['field'],
                    'value' => $unsupported['value'],
                    'supported' => $unsupported['supported'],
                ]),
            ];

            return null;
        }

        $minimumRules = $row['minimum_rules'] ?? null;

        return [
            'ulid' => $ulid,
            'profile_ulid' => $profileUlid,
            'version_number' => $row['version_number'],
            'status' => $row['status'],
            'is_current' => $row['is_current'],
            'scale' => $this->validScaleRef($row['scale'] ?? null),
            'domain_weight_mode' => $row['domain_weight_mode'],
            'period_result_mode' => $row['period_result_mode'],
            'accumulated_mode' => $this->nullableString($row['accumulated_mode'] ?? null),
            'absence_mode' => $this->nullableString($row['absence_mode'] ?? null),
            'rounding_mode' => $this->nullableString($row['rounding_mode'] ?? null),
            'rounding_scale' => $row['rounding_scale'],
            'rounding_stage' => $row['rounding_stage'],
            'minimum_rules' => is_array($minimumRules) ? $minimumRules : null,
            'activated_at' => $this->nullableDateTime($row['activated_at'] ?? null),
            'frozen_at' => $this->nullableDateTime($row['frozen_at'] ?? null),
            'superseded_at' => $this->nullableDateTime($row['superseded_at'] ?? null),
            'change_note' => $this->nullableString($row['change_note'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validProfileVersionDomainRow(array $row, array &$rowIssues): ?array
    {
        $versionUlid = $row['version_ulid'] ?? null;
        $domainUlid = $row['domain_ulid'] ?? null;

        if (! $this->isUlid($versionUlid) || ! $this->isUlid($domainUlid) || $this->nullableNumeric($row['weight_percent'] ?? null) === null
            || ! is_int($row['sequence'] ?? null)
        ) {
            $rowIssues[] = ['domain' => 'profile_version_domains', 'ulid' => null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        return [
            'version_ulid' => $versionUlid,
            'domain_ulid' => $domainUlid,
            'weight_percent' => $this->nullableNumeric($row['weight_percent'] ?? null),
            'sequence' => $row['sequence'],
            'expected_element_count' => $this->nullableInt($row['expected_element_count'] ?? null),
            'minimum_element_count' => $this->nullableInt($row['minimum_element_count'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validProfileVersionPeriodRow(array $row, array &$rowIssues): ?array
    {
        $versionUlid = $row['version_ulid'] ?? null;
        $periodUlid = $row['academic_period_ulid'] ?? null;

        if (! $this->isUlid($versionUlid) || ! $this->isUlid($periodUlid)
            || ! is_bool($row['is_cumulative'] ?? null) || ! is_bool($row['contributes_to_accumulated'] ?? null)
        ) {
            $rowIssues[] = ['domain' => 'profile_version_periods', 'ulid' => null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        return [
            'version_ulid' => $versionUlid,
            'academic_period_ulid' => $periodUlid,
            'is_cumulative' => $row['is_cumulative'],
            'period_weight_percent' => $this->nullableNumeric($row['period_weight_percent'] ?? null),
            'contributes_to_accumulated' => $row['contributes_to_accumulated'],
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validInstrumentRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;
        $classUlid = $row['class_ulid'] ?? null;

        if (! $this->isUlid($ulid) || ! $this->isUlid($classUlid)
            || ! is_string($row['title'] ?? null) || $row['title'] === ''
            || InstrumentStatus::tryFrom((string) ($row['status'] ?? '')) === null
            || $this->nullableDate($row['applied_on'] ?? null) === null
        ) {
            $rowIssues[] = ['domain' => 'instruments', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        return [
            'ulid' => $ulid,
            'class_ulid' => $classUlid,
            'title' => $row['title'],
            'status' => $row['status'],
            'applied_on' => $row['applied_on'],
            'academic_period_ulid' => $this->nullableUlid($row['academic_period_ulid'] ?? null),
            'instrument_type' => $this->validInstrumentTypeRef($row['instrument_type'] ?? null),
            'purpose' => $this->nullableString($row['purpose'] ?? null),
            'counts_toward_classification' => $this->nullableBool($row['counts_toward_classification'] ?? null) ?? true,
            'total_points' => $this->nullableNumeric($row['total_points'] ?? null),
            'scale' => $this->validScaleRef($row['scale'] ?? null),
            'weight' => $this->nullableNumeric($row['weight'] ?? null),
            'allow_bonus' => $this->nullableBool($row['allow_bonus'] ?? null) ?? false,
            // Schema v62 — ausentes num ficheiro anterior; um valor inválido lê-se como «sem valor», nunca recusa o elemento.
            'internal_notes' => is_string($row['internal_notes'] ?? null) && $row['internal_notes'] !== '' && mb_strlen($row['internal_notes']) <= 20000 ? $row['internal_notes'] : null,
            'cancellation_reason' => is_string($row['cancellation_reason'] ?? null) && trim($row['cancellation_reason']) !== '' && mb_strlen($row['cancellation_reason']) <= 255 ? $row['cancellation_reason'] : null,
            'cancelled_at' => $this->pastInstant($row['cancelled_at'] ?? null),
            'status_before_cancellation' => is_string($row['status_before_cancellation'] ?? null)
                && ! in_array(InstrumentStatus::tryFrom($row['status_before_cancellation']), [null, InstrumentStatus::Cancelled], true) ? $row['status_before_cancellation'] : null,
            'completed_at' => $this->pastInstant($row['completed_at'] ?? null),
        ];
    }

    /**
     * An instant (ISO 8601) that is a real moment from 02/01/1970 (the columns are TIMESTAMP in MySQL) up to now;
     * anything else is «none».
     */
    private function pastInstant(mixed $value): ?string
    {
        $timestamp = is_string($value) && $value !== '' ? strtotime($value) : false;

        // Um dia depois da época: o TIMESTAMP do MySQL começa em 1970-01-01 00:00:01 UTC, e um fuso não o faz cair antes.
        return $timestamp !== false && $timestamp >= 86400 && $timestamp <= now()->getTimestamp() ? $value : null;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validInstrumentGroupRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;
        $instrumentUlid = $row['instrument_ulid'] ?? null;

        if (! $this->isUlid($ulid) || ! $this->isUlid($instrumentUlid) || ! is_int($row['sequence'] ?? null)) {
            $rowIssues[] = ['domain' => 'instrument_groups', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        return [
            'ulid' => $ulid,
            'instrument_ulid' => $instrumentUlid,
            'label' => $this->nullableString($row['label'] ?? null),
            'sequence' => $row['sequence'],
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validInstrumentItemRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;
        $instrumentUlid = $row['instrument_ulid'] ?? null;

        if (! $this->isUlid($ulid) || ! $this->isUlid($instrumentUlid)
            || ! is_string($row['code'] ?? null) || $row['code'] === ''
            || ! is_int($row['sequence'] ?? null)
            || $this->nullableNumeric($row['points_possible'] ?? null) === null
            || ! is_string($row['scoring_mode'] ?? null) || $row['scoring_mode'] === ''
        ) {
            $rowIssues[] = ['domain' => 'instrument_items', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        return [
            'ulid' => $ulid,
            'instrument_ulid' => $instrumentUlid,
            'group_ulid' => $this->nullableUlid($row['group_ulid'] ?? null),
            'code' => $row['code'],
            'label' => $this->nullableString($row['label'] ?? null),
            'sequence' => $row['sequence'],
            'points_possible' => $this->nullableNumeric($row['points_possible'] ?? null),
            'scoring_mode' => $row['scoring_mode'],
            'scale' => $this->validScaleRef($row['scale'] ?? null),
            'is_bonus' => $this->nullableBool($row['is_bonus'] ?? null) ?? false,
            'source_group_label' => $this->nullableString($row['source_group_label'] ?? null),
            'criterion_note' => $this->criterionNote($row['criterion_note'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validItemDomainAllocationRow(array $row, array &$rowIssues): ?array
    {
        $itemUlid = $row['item_ulid'] ?? null;
        $domainUlid = $row['domain_ulid'] ?? null;

        if (! $this->isUlid($itemUlid) || ! $this->isUlid($domainUlid) || $this->nullableNumeric($row['allocation_percent'] ?? null) === null) {
            $rowIssues[] = ['domain' => 'item_domain_allocations', 'ulid' => null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        return [
            'item_ulid' => $itemUlid,
            'domain_ulid' => $domainUlid,
            'allocation_percent' => $this->nullableNumeric($row['allocation_percent'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validStudentItemScoreRow(array $row, array &$rowIssues): ?array
    {
        $itemUlid = $row['item_ulid'] ?? null;
        $enrollmentUlid = $row['enrollment_ulid'] ?? null;

        if (! $this->isUlid($itemUlid) || ! $this->isUlid($enrollmentUlid)
            || ResultState::tryFrom((string) ($row['result_state'] ?? '')) === null
        ) {
            $rowIssues[] = ['domain' => 'student_item_scores', 'ulid' => null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        return [
            'item_ulid' => $itemUlid,
            'enrollment_ulid' => $enrollmentUlid,
            'result_state' => $row['result_state'],
            'points_earned' => $this->nullableNumeric($row['points_earned'] ?? null),
            'scale_level' => $this->validScaleLevelRef($row['scale_level'] ?? null),
            'state_reason' => $this->nullableString($row['state_reason'] ?? null),
            'assessed_at' => $this->nullableDateTime($row['assessed_at'] ?? null),
            'assessed_by_email' => $this->nullableString($row['assessed_by_email'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validClassificationRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;
        $enrollmentUlid = $row['enrollment_ulid'] ?? null;

        if (! $this->isUlid($ulid) || ! $this->isUlid($enrollmentUlid)
            || ClassificationScope::tryFrom((string) ($row['scope'] ?? '')) === null
            || ClassificationStatus::tryFrom((string) ($row['status'] ?? '')) === null
        ) {
            $rowIssues[] = ['domain' => 'classifications', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        // Schema v20 — the three facts that say «this decision rectifies that
        // one» (the pointer, the reason, the date) come together or not at all,
        // as the table demands. The author is NOT one of them: a chain already
        // restored without an identifiable author exports with an empty one, and
        // must restore the same way. Absent in a backup ≤19: no rectification.
        $reasonIn = $row['rectification_reason'] ?? null;
        $reason = is_string($reasonIn) ? RectificationReason::tryFrom($reasonIn) : null;
        $note = $this->nullableString($row['rectification_note'] ?? null);
        $rectifies = $this->nullableUlid($row['rectifies_ulid'] ?? null);
        $rectifiedBy = $this->nullableString($row['rectified_by_email'] ?? null);
        $rectifiedAt = $this->nullableDateTime($row['rectified_at'] ?? null);
        $issue = function (string $reason) use ($ulid, &$rowIssues): null {
            $rowIssues[] = ['domain' => 'classifications', 'ulid' => $ulid, 'reason' => $this->t($reason)];

            return null;
        };

        if ($reasonIn !== null && $reason === null) {
            return $issue('O motivo da retificação não é um dos motivos conhecidos.');
        }

        $facts = [$rectifies !== null, $reason !== null, $rectifiedAt !== null];

        if (count(array_unique($facts)) > 1 || (($note !== null || $rectifiedBy !== null) && ! $facts[0])) {
            return $issue('Os dados da retificação (classificação retificada, motivo e data) têm de vir todos ou nenhum.');
        }

        if ($note !== null && mb_strlen($note) > 1000) {
            return $issue('A nota da retificação excede os 1000 caracteres.');
        }

        return [
            'ulid' => $ulid,
            'enrollment_ulid' => $enrollmentUlid,
            'academic_period_ulid' => $this->nullableUlid($row['academic_period_ulid'] ?? null),
            'assessment_profile_version_ulid' => $this->nullableUlid($row['assessment_profile_version_ulid'] ?? null),
            'scope' => $row['scope'],
            'status' => $row['status'],
            'proposed_normalized_value' => $this->nullableNumeric($row['proposed_normalized_value'] ?? null),
            'proposed_value' => $this->nullableNumeric($row['proposed_value'] ?? null),
            'proposed_scale_level' => $this->validScaleLevelRef($row['proposed_scale_level'] ?? null),
            'final_value' => $this->nullableNumeric($row['final_value'] ?? null),
            'final_scale_level' => $this->validScaleLevelRef($row['final_scale_level'] ?? null),
            'override_reason' => $this->nullableString($row['override_reason'] ?? null),
            'overridden_by_email' => $this->nullableString($row['overridden_by_email'] ?? null),
            'overridden_at' => $this->nullableDateTime($row['overridden_at'] ?? null),
            'confirmed_by_email' => $this->nullableString($row['confirmed_by_email'] ?? null),
            'confirmed_at' => $this->nullableDateTime($row['confirmed_at'] ?? null),
            'published_at' => $this->nullableDateTime($row['published_at'] ?? null),
            'superseded_by_ulid' => $this->nullableUlid($row['superseded_by_ulid'] ?? null),
            'rectifies_ulid' => $rectifies,
            'rectification_reason' => $reason?->value,
            'rectification_note' => $note,
            'rectified_by_email' => $rectifiedBy,
            'rectified_at' => $rectifiedAt,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validSelfAssessmentTemplateRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;

        if (! $this->isUlid($ulid) || ! is_string($row['name'] ?? null) || $row['name'] === '' || ! is_bool($row['is_active'] ?? null)) {
            $rowIssues[] = ['domain' => 'self_assessment_templates', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        return [
            'ulid' => $ulid,
            'name' => $row['name'],
            'is_active' => $row['is_active'],
            'assessment_profile_version_ulid' => $this->nullableUlid($row['assessment_profile_version_ulid'] ?? null),
            'class_ulid' => $this->nullableUlid($row['class_ulid'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validSelfAssessmentQuestionRow(array $row, array &$rowIssues): ?array
    {
        $templateUlid = $row['template_ulid'] ?? null;
        $allowedAnswerKinds = ['scale', 'text', 'boolean'];

        if (! $this->isUlid($templateUlid) || ! is_string($row['prompt'] ?? null) || $row['prompt'] === ''
            || ! in_array($row['answer_kind'] ?? null, $allowedAnswerKinds, true)
            || ! is_int($row['sequence'] ?? null)
        ) {
            $rowIssues[] = ['domain' => 'self_assessment_questions', 'ulid' => null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        return [
            'template_ulid' => $templateUlid,
            'role' => $this->nullableString($row['role'] ?? null),
            'prompt' => $row['prompt'],
            'answer_kind' => $row['answer_kind'],
            'domain_ulid' => $this->nullableUlid($row['domain_ulid'] ?? null),
            'scale' => $this->validScaleRef($row['scale'] ?? null),
            'sequence' => $row['sequence'],
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validSelfAssessmentRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;
        $enrollmentUlid = $row['enrollment_ulid'] ?? null;
        $periodUlid = $row['academic_period_ulid'] ?? null;
        $templateUlid = $row['template_ulid'] ?? null;

        if (! $this->isUlid($ulid) || ! $this->isUlid($enrollmentUlid) || ! $this->isUlid($periodUlid) || ! $this->isUlid($templateUlid)
            || SelfAssessmentStatus::tryFrom((string) ($row['status'] ?? '')) === null
            || SelfAssessmentFilledBy::tryFrom((string) ($row['filled_by'] ?? '')) === null
        ) {
            $rowIssues[] = ['domain' => 'self_assessments', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        return [
            'ulid' => $ulid,
            'enrollment_ulid' => $enrollmentUlid,
            'academic_period_ulid' => $periodUlid,
            'template_ulid' => $templateUlid,
            'status' => $row['status'],
            'filled_by' => $row['filled_by'],
            'reflection' => $this->nullableString($row['reflection'] ?? null),
            'submitted_at' => $this->nullableDateTime($row['submitted_at'] ?? null),
            'reviewed_at' => $this->nullableDateTime($row['reviewed_at'] ?? null),
            'reviewed_by_email' => $this->nullableString($row['reviewed_by_email'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validSelfAssessmentResponseRow(array $row, array &$rowIssues): ?array
    {
        $selfAssessmentUlid = $row['self_assessment_ulid'] ?? null;

        if (! $this->isUlid($selfAssessmentUlid)) {
            $rowIssues[] = ['domain' => 'self_assessment_responses', 'ulid' => null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        // A number answer is a decimal string that fits the column (DECIMAL(6,3)):
        // absent or null is a level or a text answer — and every backup before
        // version 16. Anything else is a row that cannot be restored, said so
        // instead of being stored as something it is not.
        $numericValue = $row['numeric_value'] ?? null;

        if ($numericValue !== null && ! $this->isSelfAssessmentNumber($numericValue)) {
            $rowIssues[] = ['domain' => 'self_assessment_responses', 'ulid' => null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        $booleanValue = $row['boolean_value'] ?? null;

        return [
            'self_assessment_ulid' => $selfAssessmentUlid,
            'question_role' => $this->nullableString($row['question_role'] ?? null),
            'question_sequence' => $this->nullableInt($row['question_sequence'] ?? null),
            'scale_level' => $this->validScaleLevelRef($row['scale_level'] ?? null),
            'numeric_value' => $numericValue === null ? null : (string) $numericValue,
            'text_value' => $this->nullableString($row['text_value'] ?? null),
            'boolean_value' => is_bool($booleanValue) ? $booleanValue : null,
        ];
    }

    private function isSelfAssessmentNumber(mixed $value): bool
    {
        return (is_string($value) || is_int($value) || is_float($value))
            && preg_match('/^-?\d{1,3}(\.\d{1,3})?$/', (string) $value) === 1;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validInterimAssessmentRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;
        $classUlid = $row['class_ulid'] ?? null;
        $periodUlid = $row['academic_period_ulid'] ?? null;
        $snapshot = $row['snapshot'] ?? null;

        if (! $this->isUlid($ulid) || ! $this->isUlid($classUlid) || ! $this->isUlid($periodUlid)
            || ! is_string($row['name'] ?? null) || $row['name'] === ''
            || $this->nullableDate($row['reference_date'] ?? null) === null
            || ! is_int($row['snapshot_version'] ?? null)
            || ! is_array($snapshot)
            || ! is_string($row['snapshot_hash'] ?? null) || ! preg_match('/^[0-9a-f]{64}$/', (string) $row['snapshot_hash'])
        ) {
            $rowIssues[] = ['domain' => 'interim_assessments', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        return [
            'ulid' => $ulid,
            'class_ulid' => $classUlid,
            'academic_period_ulid' => $periodUlid,
            'name' => $row['name'],
            'reference_date' => $row['reference_date'],
            'note' => $this->nullableString($row['note'] ?? null),
            'snapshot_version' => $row['snapshot_version'],
            'snapshot' => $snapshot,
            'snapshot_hash' => $row['snapshot_hash'],
            'created_by_email' => $this->nullableString($row['created_by_email'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validEvidenceRecordRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;
        $classUlid = $row['class_ulid'] ?? null;
        $kind = EvidenceKind::tryFrom((string) ($row['kind'] ?? ''));

        // An empty description is valid exactly where the form allows it
        // (EvidenceKind::allowsEmptyDescription()): every TPC saved from the
        // homework grid has one, and refusing it lost those records — and
        // left every TPC follow-up declaration incomplete — on restore.
        if (! $this->isUlid($ulid) || ! $this->isUlid($classUlid)
            || $this->nullableDateTime($row['occurred_at'] ?? null) === null
            || $kind === null
            || ! is_string($row['description'] ?? null) || ($row['description'] === '' && ! $kind->allowsEmptyDescription()) || strlen((string) $row['description']) > 1000
        ) {
            $rowIssues[] = ['domain' => 'evidence_records', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        $homeworkStatus = $row['homework_status'] ?? null;
        $participationLevel = $row['participation_level'] ?? null;
        $activityEvaluation = $row['activity_evaluation'] ?? null;
        $disciplinarySeverity = $row['disciplinary_severity'] ?? null;

        return [
            'ulid' => $ulid,
            'class_ulid' => $classUlid,
            'enrollment_ulid' => $this->nullableUlid($row['enrollment_ulid'] ?? null),
            'academic_period_ulid' => $this->nullableUlid($row['academic_period_ulid'] ?? null),
            'domain_ulid' => $this->nullableUlid($row['domain_ulid'] ?? null),
            'quick_rating_scale_level' => $this->validScaleLevelRef($row['quick_rating_scale_level'] ?? null),
            'occurred_at' => $row['occurred_at'],
            'kind' => $row['kind'],
            'description' => $row['description'],
            // Q9: numa atividade sem escolha, o omisso é INCLUIR; nos outros tipos o campo não existe.
            'activity_include_in_report' => $kind === EvidenceKind::Activity
                ? ($this->nullableBool($row['activity_include_in_report'] ?? null) ?? true)
                : null,
            'homework_status' => HomeworkStatus::tryFrom((string) $homeworkStatus)?->value,
            'participation_level' => ParticipationLevel::tryFrom((string) $participationLevel)?->value,
            'activity_evaluation' => ActivityEvaluation::tryFrom((string) $activityEvaluation)?->value,
            'disciplinary_severity' => DisciplinarySeverity::tryFrom((string) $disciplinarySeverity)?->value,
            'created_by_email' => $this->nullableString($row['created_by_email'] ?? null),
            // v57 — absent in a backup ≤56: null and no materials, exactly as before.
            ...app(ValidateRecordPhaseOneRows::class)->evidenceFields($row, $kind),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validInterventionRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;
        $classUlid = $row['class_ulid'] ?? null;

        if (! $this->isUlid($ulid) || ! $this->isUlid($classUlid)
            || InterventionTargetType::tryFrom((string) ($row['target_type'] ?? '')) === null
            || ! is_string($row['title'] ?? null) || $row['title'] === ''
            || InterventionStatus::tryFrom((string) ($row['status'] ?? '')) === null
            || $this->nullableDate($row['started_on'] ?? null) === null
        ) {
            $rowIssues[] = ['domain' => 'interventions', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        // THE LEGAL FRAMING MUST BE ONE THIS VERSION CAN HOLD. A code the
        // application does not know — a measure introduced by a later wording
        // of the law, from a newer file — would otherwise be written as a
        // string, tripping the database CHECK on MySQL and, on SQLite, being
        // stored and then failing on every read of the record. The row is
        // reported, with its reason, and left out; it is never dropped
        // silently and never stored half-understood.
        if (! $this->legalFramingIsKnown($row)) {
            $rowIssues[] = ['domain' => 'interventions', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => $this->t('Medida de suporte ou adaptação com um código que esta versão do Lapispro não conhece.')];

            return null;
        }

        $participantsIn = $row['participant_enrollment_ulids'] ?? [];
        $participants = is_array($participantsIn) ? array_values(array_filter($participantsIn, fn (mixed $v): bool => $this->isUlid($v))) : [];

        return [
            'ulid' => $ulid,
            'class_ulid' => $classUlid,
            'enrollment_ulid' => $this->nullableUlid($row['enrollment_ulid'] ?? null),
            'participant_enrollment_ulids' => $participants,
            'academic_period_ulid' => $this->nullableUlid($row['academic_period_ulid'] ?? null),
            'domain_ulid' => $this->nullableUlid($row['domain_ulid'] ?? null),
            'target_type' => $row['target_type'],
            'intervention_type' => $this->nullableString($row['intervention_type'] ?? null),
            'motive_code' => $this->nullableString($row['motive_code'] ?? null),
            'motive_label' => $this->nullableString($row['motive_label'] ?? null),
            'strategy_code' => $this->nullableString($row['strategy_code'] ?? null),
            'strategy_label' => $this->nullableString($row['strategy_label'] ?? null),
            'objective' => $this->nullableString($row['objective'] ?? null),
            'domain_relation' => $this->nullableString($row['domain_relation'] ?? null),
            'title' => $row['title'],
            'description' => $this->nullableString($row['description'] ?? null),
            'description_source' => $this->nullableString($row['description_source'] ?? null),
            'status' => $row['status'],
            'started_on' => $row['started_on'],
            'expected_end_on' => $this->nullableDate($row['expected_end_on'] ?? null),
            'concluded_on' => $this->nullableDate($row['concluded_on'] ?? null),
            'review_on' => $this->nullableDate($row['review_on'] ?? null),
            'available_for_reports' => $this->nullableBool($row['available_for_reports'] ?? null) ?? true,
            // Schema v62 — ausente num ficheiro anterior ⇒ como esse código o restaurava (não destacada).
            'include_in_report' => $this->nullableBool($row['include_in_report'] ?? null) ?? false,
            // Schema v62 — os campos do formulário da estratégia; inválidos ou ausentes ⇒ sem valor (nunca recusam a linha).
            'intervention_type_label' => is_string($row['intervention_type_label'] ?? null) && $row['intervention_type_label'] !== '' && mb_strlen($row['intervention_type_label']) <= 255 ? $row['intervention_type_label'] : null,
            'purpose' => is_string($row['purpose'] ?? null) && InterventionPurpose::tryFrom($row['purpose']) !== null ? $row['purpose'] : null,
            'frequency' => is_string($row['frequency'] ?? null) && $row['frequency'] !== '' && mb_strlen($row['frequency']) <= 200 ? $row['frequency'] : null,
            'tracking_indicator' => is_string($row['tracking_indicator'] ?? null) && $row['tracking_indicator'] !== '' && mb_strlen($row['tracking_indicator']) <= 300 ? $row['tracking_indicator'] : null,
            'origin' => is_string($row['origin'] ?? null) && InterventionOrigin::tryFrom($row['origin']) !== null ? $row['origin'] : null,
            'support_measure_level' => $this->nullableString($row['support_measure_level'] ?? null),
            'support_measure_code' => $this->nullableString($row['support_measure_code'] ?? null),
            'evaluation_adaptation_code' => $this->nullableString($row['evaluation_adaptation_code'] ?? null),
            'legal_mapping_source' => $this->nullableString($row['legal_mapping_source'] ?? null),
            // Absent in every backup written before the stamp existed. Null is
            // the honest answer for those: it means "never stamped", and
            // reading falls back to the date exactly as it always did.
            'legal_framework_code' => $this->nullableString($row['legal_framework_code'] ?? null),
            'support_measures' => is_array($row['support_measures'] ?? null) ? array_values($row['support_measures']) : [],
            // v50 (EE06). Absent in a backup ≤49 ⇒ null.
            'curricular_changes' => $this->curricularText($row['curricular_changes'] ?? null),
            'curricular_expectations' => $this->curricularText($row['curricular_expectations'] ?? null),
            'curricular_assessment' => $this->curricularText($row['curricular_assessment'] ?? null),
            'created_by_email' => $this->nullableString($row['created_by_email'] ?? null),
        ];
    }

    /**
     * Whether every measure level, measure code and adaptation code an
     * intervention row carries is one this version knows. Absent (null) is
     * fine — most interventions have no legal framing at all.
     *
     * @param  array<string, mixed>  $row
     */
    private function legalFramingIsKnown(array $row): bool
    {
        $known = static fn (string $enum, mixed $value): bool => $value === null || $value === ''
            || (is_string($value) && $enum::tryFrom($value) !== null);

        if (! $known(SupportMeasureLevel::class, $row['support_measure_level'] ?? null)
            || ! $known(SupportMeasureCode::class, $row['support_measure_code'] ?? null)
            || ! $known(EvaluationAdaptationCode::class, $row['evaluation_adaptation_code'] ?? null)) {
            return false;
        }

        $measures = $row['support_measures'] ?? [];

        if (! is_array($measures)) {
            return true;
        }

        foreach ($measures as $measure) {
            if (! is_array($measure)
                || ! is_string($measure['code'] ?? null) || SupportMeasureCode::tryFrom($measure['code']) === null
                || ! is_string($measure['level'] ?? null) || SupportMeasureLevel::tryFrom($measure['level']) === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validInterventionReviewRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;
        $interventionUlid = $row['intervention_ulid'] ?? null;

        if (! $this->isUlid($ulid) || ! $this->isUlid($interventionUlid) || $this->nullableDate($row['reviewed_on'] ?? null) === null) {
            $rowIssues[] = ['domain' => 'intervention_reviews', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        $effectiveness = $row['effectiveness'] ?? null;

        return [
            'ulid' => $ulid,
            'intervention_ulid' => $interventionUlid,
            'reviewed_on' => $row['reviewed_on'],
            'effectiveness' => InterventionEffectiveness::tryFrom((string) $effectiveness)?->value,
            // v31. Absent in an older backup => null («não avaliada»); a value
            // outside the closed list is dropped to null, never guessed.
            'implementation' => InterventionImplementation::tryFrom((string) ($row['implementation'] ?? ''))?->value,
            'adequacy' => InterventionAdequacy::tryFrom((string) ($row['adequacy'] ?? ''))?->value,
            'decision' => InterventionDecision::tryFrom((string) ($row['decision'] ?? ''))?->value,
            'notes' => $this->nullableString($row['notes'] ?? null),
            'reviewed_by_email' => $this->nullableString($row['reviewed_by_email'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validReportRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;
        $document = $row['document'] ?? null;

        if (! $this->isUlid($ulid)
            || ReportType::tryFrom((string) ($row['type'] ?? '')) === null
            // A síntese de avaliação nunca viaja nos relatórios da turma: tem a sua
            // própria coleção (`accompaniment_syntheses`, schema v38).
            || ReportType::tryFrom((string) ($row['type'] ?? '')) === ReportType::AccompanimentSynthesis
            || ! is_string($row['title'] ?? null) || $row['title'] === ''
            || ReportTone::tryFrom((string) ($row['tone'] ?? '')) === null
            || ReportScopeKind::tryFrom((string) ($row['scope_kind'] ?? '')) === null
            || ! is_array($document)
            || ! is_string($row['document_hash'] ?? null) || ! preg_match('/^[0-9a-f]{64}$/', (string) $row['document_hash'])
        ) {
            $rowIssues[] = ['domain' => 'reports', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        // A síntese de passagem de testemunho (E15-6) é um documento DA TURMA: precisa da
        // turma, nunca tem inscrição (a CHECK do âmbito recusá-la-ia no restauro), e o
        // documento tem de ser o que o hash diz — copia-se tal como está ou não se copia.
        if (ReportType::tryFrom((string) $row['type']) === ReportType::ClassHandover
            && (! $this->isUlid($row['class_ulid'] ?? null)
                || ($row['enrollment_ulid'] ?? null) !== null
                || Report::hashFor($document) !== $row['document_hash'])
        ) {
            $rowIssues[] = ['domain' => 'reports', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => $this->t('A síntese de passagem de testemunho não tem a turma, traz uma inscrição ou o documento não corresponde ao seu selo.')];

            return null;
        }

        $templateSnapshot = $row['template_snapshot'] ?? null;

        return [
            'ulid' => $ulid,
            'type' => $row['type'],

            'title' => $row['title'],
            'tone' => $row['tone'],
            'scope_kind' => $row['scope_kind'],
            'scope_label' => $this->nullableString($row['scope_label'] ?? null),
            'starts_on' => $this->nullableDate($row['starts_on'] ?? null),
            'ends_on' => $this->nullableDate($row['ends_on'] ?? null),
            'class_ulid' => $this->nullableUlid($row['class_ulid'] ?? null),
            'enrollment_ulid' => $this->nullableUlid($row['enrollment_ulid'] ?? null),
            'academic_year' => $this->nullableString($row['academic_year'] ?? null),
            'academic_year_ulid' => $this->nullableUlid($row['academic_year_ulid'] ?? null),
            'academic_period_ulid' => $this->nullableUlid($row['academic_period_ulid'] ?? null),
            'interim_assessment_ulid' => $this->nullableUlid($row['interim_assessment_ulid'] ?? null),
            // Schema v52 (M5): a historical report's moment; absent in a backup ≤51.
            'assessment_moment_ulid' => $this->nullableUlid($row['assessment_moment_ulid'] ?? null),
            'document' => $document,
            'document_version' => $this->nullableInt($row['document_version'] ?? null),
            'document_hash' => $row['document_hash'],
            'finalized_at' => $this->nullableDateTime($row['finalized_at'] ?? null),
            'finalized_by_email' => $this->nullableString($row['finalized_by_email'] ?? null),
            'created_by_email' => $this->nullableString($row['created_by_email'] ?? null),
            'based_on_report_ulid' => $this->nullableUlid($row['based_on_report_ulid'] ?? null),
            'template_key' => $this->nullableString($row['template_key'] ?? null),
            'template_snapshot' => is_array($templateSnapshot) ? $templateSnapshot : null,
        ];
    }

    /**
     * A time-of-day string as `RecurringLessonSlot.starts_at`/`ends_at`
     * actually store it — a plain `time` column with no date of its own,
     * never cast on the model (see that class's docblock). Accepts the
     * optional seconds MySQL's `TIME` type can carry.
     */
    private function nullableTime(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $value) === 1 ? $value : null;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validClassGroupRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;
        $classUlid = $row['class_ulid'] ?? null;

        if (! $this->isUlid($ulid) || ! $this->isUlid($classUlid)
            || ! is_string($row['label'] ?? null) || $row['label'] === '' || mb_strlen($row['label']) > 40
            || ! is_int($row['position'] ?? null)
        ) {
            $rowIssues[] = ['domain' => 'class_groups', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        return [
            'ulid' => $ulid,
            'class_ulid' => $classUlid,
            'label' => $row['label'],
            'position' => $row['position'],
            'archived_at' => $this->nullableDateTime($row['archived_at'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validClassGroupMembershipRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;
        $groupUlid = $row['class_group_ulid'] ?? null;
        $enrollmentUlid = $row['enrollment_ulid'] ?? null;

        if (! $this->isUlid($ulid) || ! $this->isUlid($groupUlid) || ! $this->isUlid($enrollmentUlid)
            || $this->nullableDate($row['effective_from'] ?? null) === null
        ) {
            $rowIssues[] = ['domain' => 'class_group_memberships', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        return [
            'ulid' => $ulid,
            'class_group_ulid' => $groupUlid,
            'enrollment_ulid' => $enrollmentUlid,
            'effective_from' => $row['effective_from'],
            'effective_until' => $this->nullableDate($row['effective_until'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validRecurringLessonSlotRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;
        $classUlid = $row['class_ulid'] ?? null;
        $startsAt = $this->nullableTime($row['starts_at'] ?? null);
        $endsAt = $this->nullableTime($row['ends_at'] ?? null);

        $groupUlid = $this->optionalUlidOrInvalidate($row['class_group_ulid'] ?? null);
        // v10: opaque key linking T1/T2 slots that are the same lesson.
        // Absent ⇒ null; present but malformed ⇒ the row is dropped (never
        // silently unlinked).
        $splitLessonKey = $this->optionalUlidOrInvalidate($row['split_lesson_key'] ?? null);

        if (! $this->isUlid($ulid) || ! $this->isUlid($classUlid)
            || ! is_int($row['day_of_week'] ?? null) || ($row['day_of_week'] < 1 || $row['day_of_week'] > 7)
            || $startsAt === null || $endsAt === null || ! $groupUlid['ok'] || ! $splitLessonKey['ok']
        ) {
            $rowIssues[] = ['domain' => 'recurring_lesson_slots', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        return [
            'ulid' => $ulid,
            'class_ulid' => $classUlid,
            'class_group_ulid' => $groupUlid['value'],
            'day_of_week' => $row['day_of_week'],
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'starts_on' => $this->nullableDate($row['starts_on'] ?? null),
            'ends_on' => $this->nullableDate($row['ends_on'] ?? null),
            'split_lesson_key' => $splitLessonKey['value'],
        ];
    }

    /**
     * No ulid of its own (§ backup-schema.md — a child with a natural key,
     * same shape as `profile_version_domains`).
     *
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validCancelledLessonOccurrenceRow(array $row, array &$rowIssues): ?array
    {
        $classUlid = $row['class_ulid'] ?? null;
        $slotUlid = $row['recurring_lesson_slot_ulid'] ?? null;
        $groupUlid = $this->optionalUlidOrInvalidate($row['class_group_ulid'] ?? null);

        if (! $this->isUlid($classUlid) || ! $this->isUlid($slotUlid)
            || $this->nullableDateTime($row['occurs_at'] ?? null) === null || ! $groupUlid['ok']
        ) {
            $rowIssues[] = ['domain' => 'cancelled_lesson_occurrences', 'ulid' => null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        return [
            'class_ulid' => $classUlid,
            'class_group_ulid' => $groupUlid['value'],
            'recurring_lesson_slot_ulid' => $slotUlid,
            'occurs_at' => $row['occurs_at'],
            'cancelled_by_email' => $this->nullableString($row['cancelled_by_email'] ?? null),
        ];
    }

    /**
     * Dois intervalos MANUAIS da mesma turma não se sobrepõem (v18). Agrupa as
     * aulas por turma e unidade de lição (a chave, nas aulas de grupo; senão a
     * própria aula): os membros da mesma unidade partilham o intervalo. Se o
     * intervalo de uma unidade manual toca o de outra já aceite, as linhas da
     * unidade POSTERIOR (por `starts_at`) ficam inválidas — nunca se escolhe em
     * silêncio qual das duas lições mantém o número.
     *
     * @param  list<array<string, mixed>>  $lessons
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return list<array<string, mixed>>
     */
    private function rejectOverlappingManualLessons(array $lessons, array &$rowIssues): array
    {
        $units = [];

        foreach ($lessons as $index => $row) {
            if ($row['lesson_number_manual'] !== true || $row['lesson_number'] === null) {
                continue;
            }

            $key = $row['class_ulid'].'|'.($row['class_group_ulid'] !== null && $row['lesson_unit_key'] !== null ? 'unit:'.$row['lesson_unit_key'] : 'lesson:'.$row['ulid']);
            $units[$key]['rows'][] = $index;
            $units[$key]['class'] = $row['class_ulid'];
        }

        foreach ($units as &$unit) {
            usort($unit['rows'], fn (int $a, int $b): int => strtotime((string) $lessons[$a]['starts_at']) <=> strtotime((string) $lessons[$b]['starts_at']));
            $unit['at'] = strtotime((string) $lessons[$unit['rows'][0]]['starts_at']);
        }

        unset($unit);
        uasort($units, fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        $accepted = [];
        $rejected = [];

        foreach ($units as $unit) {
            $first = $lessons[$unit['rows'][0]];
            $from = (int) $first['lesson_number'];
            $to = (int) ($first['lesson_number_end'] ?? $from);

            foreach ($accepted[$unit['class']] ?? [] as [$otherFrom, $otherTo]) {
                if ($from <= $otherTo && $to >= $otherFrom) {
                    foreach ($unit['rows'] as $index) {
                        $rejected[$index] = true;
                        $rowIssues[] = ['domain' => 'lessons', 'ulid' => is_string($lessons[$index]['ulid']) ? $lessons[$index]['ulid'] : null, 'reason' => $this->t('O número da lição indicado sobrepõe-se ao de outra aula manual da mesma turma.')];
                    }

                    continue 2;
                }
            }

            $accepted[$unit['class']][] = [$from, $to];
        }

        return array_values(array_diff_key($lessons, $rejected));
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validLessonRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;
        $classUlid = $row['class_ulid'] ?? null;
        $groupUlid = $this->optionalUlidOrInvalidate($row['class_group_ulid'] ?? null);
        $slotUlid = $this->optionalUlidOrInvalidate($row['recurring_lesson_slot_ulid'] ?? null);
        // v10: opaque key linking lessons that are the same lesson unit.
        $lessonUnitKey = $this->optionalUlidOrInvalidate($row['lesson_unit_key'] ?? null);

        // v11: o resultado real. Ausente num backup anterior ⇒ lido do estado
        // (`taught` fecha como `taught`, o resto fica em aberto) — o mesmo
        // backfill que a migração faz. Um motivo só numa ausência do
        // professor, e só como categoria; uma nota só numa atividade da
        // turma; e nunca assiduidade consolidada numa ocorrência onde ela
        // não se aplica.
        $status = LessonStatus::tryFrom((string) ($row['status'] ?? ''));
        $outcomeRaw = $row['outcome'] ?? null;
        $outcome = $outcomeRaw === null
            ? ($status === LessonStatus::Taught ? LessonOutcome::Taught : null)
            : LessonOutcome::tryFrom((string) $outcomeRaw);
        $reasonRaw = $row['outcome_reason'] ?? null;
        $reason = $reasonRaw === null ? null : TeacherAbsenceReason::tryFrom((string) $reasonRaw);
        $note = $row['outcome_note'] ?? null;
        // v21: a causa de uma aula não realizada. Ausente num backup ≤20 ⇒ tudo nulo.
        $causeRaw = $row['outcome_cause'] ?? null;
        $cause = $causeRaw === null ? null : LessonNotHeldCause::tryFrom((string) $causeRaw);
        $situationRaw = $row['outcome_teacher_situation'] ?? null;
        $situation = $situationRaw === null ? null : TeacherStrikeSituation::tryFrom((string) $situationRaw);
        $causeNoteRaw = $row['outcome_cause_note'] ?? null;
        $causeNote = is_string($causeNoteRaw) ? trim($causeNoteRaw) : null;
        $causeValid = ($causeRaw === null || ($cause !== null && $outcome === LessonOutcome::NotHeld))
            && ($outcome !== LessonOutcome::NotHeld || $cause !== null)
            && ($situationRaw === null || ($situation !== null && $cause === LessonNotHeldCause::Strike))
            && ($causeNoteRaw === null || (is_string($causeNoteRaw) && $causeNote !== '' && mb_strlen($causeNote) <= 160 && $cause === LessonNotHeldCause::Other))
            && ($cause !== LessonNotHeldCause::Other || $causeNote !== null)
            && ($outcome !== LessonOutcome::NotHeld || $reasonRaw === null);
        $outcomeValid = ($outcomeRaw === null || $outcome !== null)
            && ($reasonRaw === null || ($reason !== null && $outcome === LessonOutcome::TeacherAbsent))
            && ($outcome !== LessonOutcome::TeacherAbsent || $reason !== null)
            && ($note === null || (is_string($note) && mb_strlen($note) <= 160 && $outcome === LessonOutcome::ClassExternalActivity))
            && ($outcome === null || $outcome->takesAttendance() || ($row['attendance_recorded_at'] ?? null) === null)
            && ($outcome === null || $outcome === LessonOutcome::Taught || $status !== LessonStatus::Taught)
            && $causeValid;

        // v18 (0.169.0): o número indicado pelo professor. Ausente num backup
        // anterior ⇒ sem fim e não manual (nada muda). Um fim tem de ser um
        // inteiro posterior ao início, e só existe com início; a marca é um
        // booleano. Copiados tal como estão, nunca recalculados.
        $numberEndRaw = $row['lesson_number_end'] ?? null;
        $numberManualRaw = $row['lesson_number_manual'] ?? false;
        $numberStart = $this->nullableInt($row['lesson_number'] ?? null);
        // Os MESMOS limites do formulário: início de 1 a 9999 (quando manual) e,
        // no máximo, 10 lições por aula.
        $numberValid = ($numberEndRaw === null || (is_int($numberEndRaw) && $numberStart !== null && $numberEndRaw > $numberStart && $numberEndRaw <= $numberStart + 9))
            && is_bool($numberManualRaw)
            && ($numberManualRaw !== true || $numberStart === null || ($numberStart >= 1 && $numberStart <= 9999));

        if (! $this->isUlid($ulid) || ! $this->isUlid($classUlid)
            || $this->nullableDateTime($row['starts_at'] ?? null) === null
            || $status === null
            || ! $outcomeValid
            || ! $numberValid
            || ! $groupUlid['ok'] || ! $slotUlid['ok'] || ! $lessonUnitKey['ok']
        ) {
            $rowIssues[] = ['domain' => 'lessons', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        // Uma ausência do professor ou uma aula não realizada não numera nem
        // pertence a uma lição — a mesma invariante que RecordLessonOutcome grava.
        $unnumbered = $outcome !== null && ! $outcome->isNumbered();

        return [
            'ulid' => $ulid,
            'class_ulid' => $classUlid,
            'class_group_ulid' => $groupUlid['value'],
            'recurring_lesson_slot_ulid' => $slotUlid['value'],
            'starts_at' => $row['starts_at'],
            'ends_at' => $this->nullableDateTime($row['ends_at'] ?? null),
            // Uma ausência do professor não numera nem pertence a uma lição —
            // a mesma invariante que RecordLessonOutcome grava.
            'lesson_number' => $unnumbered ? null : $numberStart,
            'lesson_number_end' => $unnumbered ? null : $numberEndRaw,
            'lesson_number_manual' => ! $unnumbered && $numberStart !== null && $numberManualRaw === true,
            'lesson_unit_key' => $unnumbered ? null : $lessonUnitKey['value'],
            'status' => $row['status'],
            'outcome' => $outcome?->value,
            'outcome_reason' => $reason?->value,
            'outcome_note' => $this->nullableString($note),
            'outcome_cause' => $cause?->value,
            'outcome_teacher_situation' => $situation?->value,
            'outcome_cause_note' => $causeNote === '' ? null : $causeNote,
            'outcome_recorded_at' => $this->nullableDateTime($row['outcome_recorded_at'] ?? null),
            'outcome_recorded_by_email' => $this->nullableString($row['outcome_recorded_by_email'] ?? null),
            'attendance_recorded_at' => $this->nullableDateTime($row['attendance_recorded_at'] ?? null),
            'attendance_recorded_by_email' => $this->nullableString($row['attendance_recorded_by_email'] ?? null),
            'created_by_email' => $this->nullableString($row['created_by_email'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validLessonSummaryRow(array $row, array &$rowIssues, int $schemaVersion): ?array
    {
        $ulid = $row['ulid'] ?? null;
        $lessonUlid = $row['lesson_ulid'] ?? null;
        $content = $row['content'] ?? null;
        $privateNotes = $row['private_notes'] ?? null;

        // Até à 0.203.0, gravar só a nota privada criava um sumário de
        // conteúdo vazio: os backups ≤v23 têm essas linhas. Aceitam-se (e só
        // nesses) quando trazem a nota — saem canónicas com `content` vazio e
        // `notes_only`, e o plano nunca as trata como sumário (issue #183).
        $notesOnly = $schemaVersion <= 23
            && ($content === null || $content === '')
            && is_string($privateNotes) && trim($privateNotes) !== '';

        if (! $this->isUlid($ulid) || ! $this->isUlid($lessonUlid)
            || (! $notesOnly && (! is_string($content) || $content === ''))
        ) {
            $rowIssues[] = ['domain' => 'lesson_summaries', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        $canonical = [
            'ulid' => $ulid,
            'lesson_ulid' => $lessonUlid,
            'content' => $notesOnly ? '' : $content,
            // Só um backup ≤v23 a traz (nunca é escrita na coluna morta): o
            // planeamento converte-a num lembrete de quem importa.
            'private_notes' => $this->nullableString($row['private_notes'] ?? null),
            'resources' => $this->nullableString($row['resources'] ?? null),
            'homework' => $this->nullableString($row['homework'] ?? null),
            'reviewed_at' => $this->nullableDateTime($row['reviewed_at'] ?? null),
            'reviewed_by_email' => $this->nullableString($row['reviewed_by_email'] ?? null),
        ];

        if ($notesOnly) {
            $canonical['notes_only'] = true;
        }

        return $canonical;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validLessonPlanRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;
        $lessonUlid = $row['lesson_ulid'] ?? null;

        if (! $this->isUlid($ulid) || ! $this->isUlid($lessonUlid)
            || ! is_string($row['planned_summary'] ?? null) || $row['planned_summary'] === ''
        ) {
            $rowIssues[] = ['domain' => 'lesson_plans', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        return [
            'ulid' => $ulid,
            'lesson_ulid' => $lessonUlid,
            'planned_summary' => $row['planned_summary'],
            'created_by_email' => $this->nullableString($row['created_by_email'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validLessonAttendanceRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;
        $lessonUlid = $row['lesson_ulid'] ?? null;
        $enrollmentUlid = $row['enrollment_ulid'] ?? null;

        if (! $this->isUlid($ulid) || ! $this->isUlid($lessonUlid) || ! $this->isUlid($enrollmentUlid)
            || AttendanceStatus::tryFrom((string) ($row['status'] ?? '')) === null
        ) {
            $rowIssues[] = ['domain' => 'lesson_attendances', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => $this->t('Campos obrigatórios em falta ou inválidos.')];

            return null;
        }

        return [
            'ulid' => $ulid,
            'lesson_ulid' => $lessonUlid,
            'enrollment_ulid' => $enrollmentUlid,
            'status' => $row['status'],
            'updated_by_email' => $this->nullableString($row['updated_by_email'] ?? null),
        ];
    }

    /**
     * Schema v13 — a teacher's own observations for an instrument's
     * Resultados tab (`ResultsAnalysisNote`, `context_kind = 'instrument'`
     * today, the only value this importer currently accepts). Never carries
     * `id`/`organization_id`/`instrument_id`(numeric)/`lock_version` — the
     * export never writes them (§ GenerateDataExport::resultsAnalysisNoteRow)
     * and this whitelist would drop them anyway.
     *
     * Duplicated within the SAME file — a second row with the same `ulid`,
     * or a second row for the same `(instrument_ulid, context_kind)` (the
     * unique index the destination table itself enforces) — is caught here,
     * not left for the plan/database to discover. The first row is kept and
     * every later one is reported and dropped — never one silently winning
     * at write time, and never a unique-index violation that would roll
     * back the whole import.
     *
     * @param  array<string, mixed>  $decoded
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return list<array<string, mixed>>
     */
    private function validResultsAnalysisNoteRows(array $decoded, array &$rowIssues): array
    {
        $rowsIn = $decoded['results_analysis_notes'] ?? [];

        if (! is_array($rowsIn)) {
            return [];
        }

        $allowedKeys = ['ulid', 'context_kind', 'instrument_ulid', 'body', 'created_at', 'updated_at', 'created_by_email', 'updated_by_email'];
        $seenUlids = [];
        $seenBusinessKeys = [];
        $validated = [];

        foreach ($rowsIn as $row) {
            if (! is_array($row)) {
                continue;
            }

            $whitelisted = array_intersect_key($row, array_flip($allowedKeys));
            $result = $this->validResultsAnalysisNoteRow($whitelisted, $rowIssues);

            if ($result === null) {
                continue;
            }

            $resultUlid = is_string($result['ulid']) ? $result['ulid'] : null;

            if ($resultUlid !== null && isset($seenUlids[$resultUlid])) {
                $rowIssues[] = ['domain' => 'results_analysis_notes', 'ulid' => $resultUlid, 'reason' => $this->t('Observação duplicada neste ficheiro.')];

                continue;
            }

            $businessKey = "{$result['instrument_ulid']}:{$result['context_kind']}";

            if (isset($seenBusinessKeys[$businessKey])) {
                $rowIssues[] = ['domain' => 'results_analysis_notes', 'ulid' => $resultUlid, 'reason' => $this->t('Observação duplicada neste ficheiro.')];

                continue;
            }

            $seenUlids[(string) $resultUlid] = true;
            $seenBusinessKeys[$businessKey] = true;
            $validated[] = $result;
        }

        return $validated;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validResultsAnalysisNoteRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;
        $instrumentUlid = $row['instrument_ulid'] ?? null;
        $body = $row['body'] ?? null;

        // Each refusal names its reason — the preview shows it to the teacher
        // (never the text itself: a reason is a fixed sentence, and the
        // issue carries only the ulid, never the body).
        $issue = function (string $reason) use ($ulid, &$rowIssues): null {
            $rowIssues[] = ['domain' => 'results_analysis_notes', 'ulid' => $this->isUlid($ulid) ? $ulid : null, 'reason' => $this->t($reason)];

            return null;
        };

        if (! $this->isUlid($ulid) || ! $this->isUlid($instrumentUlid) || ($row['context_kind'] ?? null) !== 'instrument') {
            return $issue('Observação com identificação, contexto ou elemento de avaliação em falta ou inválidos.');
        }

        if (! is_string($body) || trim($body) === '') {
            return $issue('Observação sem texto.');
        }

        // The same two limits the form enforces (characters AND bytes — the
        // column is TEXT). A body past either would fail the INSERT inside
        // the import transaction, losing the whole file.
        if (ResultsAnalysisNote::bodyLimitViolation($body) !== null) {
            return $issue('O texto desta observação ultrapassa o limite de 20 000 caracteres ou o espaço máximo de armazenamento.');
        }

        $createdAt = $this->optionalDateTimeOrInvalidate($row['created_at'] ?? null);
        $updatedAt = $this->optionalDateTimeOrInvalidate($row['updated_at'] ?? null);

        if (! $createdAt['ok'] || ! $updatedAt['ok']) {
            return $issue('Observação com data de criação ou de alteração inválida.');
        }

        return [
            'ulid' => $ulid,
            'context_kind' => 'instrument',
            'instrument_ulid' => $instrumentUlid,
            'body' => $body,
            'created_at' => $createdAt['value'],
            'updated_at' => $updatedAt['value'],
            'created_by_email' => $this->nullableString($row['created_by_email'] ?? null),
            'updated_by_email' => $this->nullableString($row['updated_by_email'] ?? null),
        ];
    }

    /**
     * Schema v24 — the exporter's personal reminders on a lesson (`LessonReminder`,
     * issue #76). Absent in a backup ≤23: `?? []`, zero reminders, never an error.
     * The whitelist is exactly the keys the export writes; `id`, `organization_id`,
     * `user_id` and the numeric ids are dropped even if a hand-edited file carries
     * them — the owner is decided at restore, never read from the file.
     *
     * Every reason is a fixed sentence and NEVER repeats the text: the issue lands
     * in the preview's "Pontos a rever" list, and a reminder is private writing.
     * A second row with the same `ulid` or for the same lesson in the same file is
     * reported and dropped: the first is kept (the destination's unique index is
     * per lesson and owner, and the owner is always the same one here).
     *
     * @param  array<string, mixed>  $decoded
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return list<array<string, mixed>>
     */
    private function validLessonReminderRows(array $decoded, array &$rowIssues): array
    {
        $rowsIn = $decoded['lesson_reminders'] ?? [];

        if (! is_array($rowsIn)) {
            return [];
        }

        $allowedKeys = ['ulid', 'lesson_ulid', 'body', 'owner_email', 'created_at', 'updated_at'];
        $seenUlids = [];
        $seenLessons = [];
        $validated = [];

        foreach ($rowsIn as $row) {
            if (! is_array($row)) {
                continue;
            }

            $result = $this->validLessonReminderRow(array_intersect_key($row, array_flip($allowedKeys)), $rowIssues);

            if ($result === null) {
                continue;
            }

            $resultUlid = (string) $result['ulid'];
            $resultLesson = (string) $result['lesson_ulid'];

            if (isset($seenUlids[$resultUlid]) || isset($seenLessons[$resultLesson])) {
                $rowIssues[] = ['domain' => 'lesson_reminders', 'ulid' => $resultUlid, 'reason' => $this->t('Lembrete duplicado neste ficheiro.')];

                continue;
            }

            $seenUlids[$resultUlid] = true;
            $seenLessons[$resultLesson] = true;
            $validated[] = $result;
        }

        return $validated;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validLessonReminderRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;
        $body = $row['body'] ?? null;

        $issue = function (string $reason) use ($ulid, &$rowIssues): null {
            $rowIssues[] = ['domain' => 'lesson_reminders', 'ulid' => $this->isUlid($ulid) ? $ulid : null, 'reason' => $this->t($reason)];

            return null;
        };

        if (! $this->isUlid($ulid) || ! $this->isUlid($row['lesson_ulid'] ?? null)) {
            return $issue('Lembrete com identificação ou aula em falta ou inválidas.');
        }

        if (! is_string($body) || trim($body) === '') {
            return $issue('Lembrete sem texto.');
        }

        // The same two limits as the form (characters AND bytes — the column is
        // TEXT): a body past either would fail the INSERT inside the import
        // transaction and lose the whole file.
        if (mb_strlen($body, 'UTF-8') > LessonReminder::BODY_MAX_LENGTH || strlen($body) > LessonReminder::BODY_MAX_BYTES) {
            return $issue('O texto deste lembrete ultrapassa o limite de 16 000 caracteres ou o espaço máximo de armazenamento.');
        }

        $createdAt = $this->optionalDateTimeOrInvalidate($row['created_at'] ?? null);
        $updatedAt = $this->optionalDateTimeOrInvalidate($row['updated_at'] ?? null);

        if (! $createdAt['ok'] || ! $updatedAt['ok']) {
            return $issue('Lembrete com data de criação ou de alteração inválida.');
        }

        return [
            'ulid' => $ulid,
            'lesson_ulid' => $row['lesson_ulid'],
            'body' => $body,
            'owner_email' => $this->nullableString($row['owner_email'] ?? null),
            'created_at' => $createdAt['value'],
            'updated_at' => $updatedAt['value'],
        ];
    }

    /**
     * Schema v23 — the teacher's private comments on a student in an element of
     * assessment (`InstrumentStudentComment`). Absent in a backup ≤22: `?? []`,
     * zero comments, never an error. The whitelist is exactly the keys the
     * export writes; `id`, `organization_id`, the numeric ids and `lock_version`
     * are dropped even if a hand-edited file carries them.
     *
     * Every reason is a fixed sentence and NEVER repeats the text: the issue
     * lands in the preview's "Pontos a rever" list, and this is writing about a
     * child. A second row with the same `ulid`, or for the same
     * `(instrument_ulid, enrollment_ulid)` (the destination's unique index), is
     * reported and dropped — the first is kept.
     *
     * @param  array<string, mixed>  $decoded
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return list<array<string, mixed>>
     */
    private function validInstrumentStudentCommentRows(array $decoded, array &$rowIssues): array
    {
        $rowsIn = $decoded['instrument_student_comments'] ?? [];

        if (! is_array($rowsIn)) {
            return [];
        }

        $allowedKeys = ['ulid', 'instrument_ulid', 'enrollment_ulid', 'body', 'created_at', 'updated_at', 'created_by_email', 'updated_by_email'];
        $seenUlids = [];
        $seenPairs = [];
        $validated = [];

        foreach ($rowsIn as $row) {
            if (! is_array($row)) {
                continue;
            }

            $result = $this->validInstrumentStudentCommentRow(array_intersect_key($row, array_flip($allowedKeys)), $rowIssues);

            if ($result === null) {
                continue;
            }

            $resultUlid = is_string($result['ulid']) ? $result['ulid'] : null;
            $pair = "{$result['instrument_ulid']}:{$result['enrollment_ulid']}";

            if (($resultUlid !== null && isset($seenUlids[$resultUlid])) || isset($seenPairs[$pair])) {
                $rowIssues[] = ['domain' => 'instrument_student_comments', 'ulid' => $resultUlid, 'reason' => $this->t('Comentário duplicado neste ficheiro.')];

                continue;
            }

            $seenUlids[(string) $resultUlid] = true;
            $seenPairs[$pair] = true;
            $validated[] = $result;
        }

        return $validated;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validInstrumentStudentCommentRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;
        $body = $row['body'] ?? null;

        $issue = function (string $reason) use ($ulid, &$rowIssues): null {
            $rowIssues[] = ['domain' => 'instrument_student_comments', 'ulid' => $this->isUlid($ulid) ? $ulid : null, 'reason' => $this->t($reason)];

            return null;
        };

        if (! $this->isUlid($ulid) || ! $this->isUlid($row['instrument_ulid'] ?? null) || ! $this->isUlid($row['enrollment_ulid'] ?? null)) {
            return $issue('Comentário com identificação, elemento de avaliação ou aluno em falta ou inválidos.');
        }

        if (! is_string($body) || trim($body) === '') {
            return $issue('Comentário sem texto.');
        }

        // The same limit the form enforces: a body past it would fail the
        // INSERT inside the import transaction and lose the whole file.
        if (InstrumentStudentComment::bodyLimitViolation($body) !== null) {
            return $issue('O texto deste comentário ultrapassa o limite de 10 000 caracteres (emojis e alguns símbolos ocupam mais espaço).');
        }

        $createdAt = $this->optionalDateTimeOrInvalidate($row['created_at'] ?? null);
        $updatedAt = $this->optionalDateTimeOrInvalidate($row['updated_at'] ?? null);

        if (! $createdAt['ok'] || ! $updatedAt['ok']) {
            return $issue('Comentário com data de criação ou de alteração inválida.');
        }

        return [
            'ulid' => $ulid,
            'instrument_ulid' => $row['instrument_ulid'],
            'enrollment_ulid' => $row['enrollment_ulid'],
            'body' => $body,
            'created_at' => $createdAt['value'],
            'updated_at' => $updatedAt['value'],
            'created_by_email' => $this->nullableString($row['created_by_email'] ?? null),
            'updated_by_email' => $this->nullableString($row['updated_by_email'] ?? null),
        ];
    }

    /**
     * Schema v14 — the exporter's own class notebook (`ClassNotebookEntry`).
     * Absent in a backup ≤13: `?? []`, zero entries, never an error.
     *
     * The whitelist is exactly the nine keys the export writes — `id`,
     * `organization_id`, `class_id`, `author_id`, `lock_version` and
     * `deleted_at` are dropped even if a hand-edited file carries them.
     *
     * EVERY reason here is a fixed sentence and NEVER repeats the title or the
     * text: the issue lands in the preview's "Pontos a rever" list, and a
     * notebook entry is private writing about a class.
     *
     * A second row with the same `ulid` in the SAME file is reported and
     * dropped; the first one is kept — never one silently winning at write
     * time.
     *
     * @param  array<string, mixed>  $decoded
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return list<array<string, mixed>>
     */
    private function validClassNotebookEntryRows(array $decoded, array &$rowIssues): array
    {
        $rowsIn = $decoded['class_notebook_entries'] ?? [];

        if (! is_array($rowsIn)) {
            return [];
        }

        $allowedKeys = ['ulid', 'class_ulid', 'author_email', 'title', 'body', 'is_pinned', 'created_at', 'updated_at', 'edited_at'];
        $seenUlids = [];
        $validated = [];

        foreach ($rowsIn as $row) {
            if (! is_array($row)) {
                continue;
            }

            $result = $this->validClassNotebookEntryRow(array_intersect_key($row, array_flip($allowedKeys)), $rowIssues);

            if ($result === null) {
                continue;
            }

            $resultUlid = is_string($result['ulid']) ? $result['ulid'] : null;

            if ($resultUlid !== null && isset($seenUlids[$resultUlid])) {
                $rowIssues[] = ['domain' => 'class_notebook_entries', 'ulid' => $resultUlid, 'reason' => $this->t('Registo do caderno duplicado neste ficheiro.')];

                continue;
            }

            $seenUlids[(string) $resultUlid] = true;
            $validated[] = $result;
        }

        return $validated;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validClassNotebookEntryRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;
        $classUlid = $row['class_ulid'] ?? null;
        $body = $row['body'] ?? null;
        $title = $row['title'] ?? null;
        $isPinned = $row['is_pinned'] ?? false;

        $issue = function (string $reason) use ($ulid, &$rowIssues): null {
            $rowIssues[] = ['domain' => 'class_notebook_entries', 'ulid' => $this->isUlid($ulid) ? $ulid : null, 'reason' => $this->t($reason)];

            return null;
        };

        if (! $this->isUlid($ulid) || ! $this->isUlid($classUlid)) {
            return $issue('Registo do caderno com identificação ou turma em falta ou inválidas.');
        }

        // The form's own rule: a text of only spaces — NBSP, zero-width space
        // and BOM included — is empty.
        if (! is_string($body) || ClassNotebookEntry::isBlankBody($body)) {
            return $issue('Registo do caderno sem texto.');
        }

        if (ClassNotebookEntry::bodyLimitViolation($body) !== null) {
            return $issue('O texto deste registo do caderno ultrapassa o limite de 20 000 caracteres ou o espaço máximo de armazenamento.');
        }

        if ($title !== null && ! is_string($title)) {
            return $issue('Registo do caderno com título inválido.');
        }

        $title = $title === null ? null : trim($title);

        if ($title !== null && mb_strlen($title, 'UTF-8') > ClassNotebookEntry::TITLE_MAX_LENGTH) {
            return $issue('O título deste registo do caderno ultrapassa o limite de 160 caracteres.');
        }

        if (! is_bool($isPinned)) {
            return $issue('Registo do caderno com o indicador de fixado inválido.');
        }

        $createdAt = $this->optionalDateTimeOrInvalidate($row['created_at'] ?? null);
        $updatedAt = $this->optionalDateTimeOrInvalidate($row['updated_at'] ?? null);
        $editedAt = $this->optionalDateTimeOrInvalidate($row['edited_at'] ?? null);

        if (! $createdAt['ok'] || ! $updatedAt['ok'] || ! $editedAt['ok']) {
            return $issue('Registo do caderno com data de criação, de alteração ou de edição inválida.');
        }

        return [
            'ulid' => $ulid,
            'class_ulid' => $classUlid,
            'author_email' => $this->nullableString($row['author_email'] ?? null),
            'title' => $title === '' ? null : $title,
            'body' => $body,
            'is_pinned' => $isPinned,
            'created_at' => $createdAt['value'],
            'updated_at' => $updatedAt['value'],
            'edited_at' => $editedAt['value'],
        ];
    }

    /**
     * Schema v17 — the exporter's own non-teaching activities
     * (`TimetableActivity`). The whitelist is exactly the twelve keys the export
     * writes (the two numbering keys arrived in schema v19 and read as off / 1
     * when absent); `id`, `organization_id`, `user_id` and `class_id` are dropped
     * even if a hand-edited file carries them. A second row with the same
     * `ulid` in the SAME file is reported and the first one kept.
     *
     * @param  array<string, mixed>  $decoded
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return list<array<string, mixed>>
     */
    private function validTimetableActivityRows(array $decoded, array &$rowIssues): array
    {
        $rowsIn = $decoded['timetable_activities'] ?? [];

        if (! is_array($rowsIn)) {
            return [];
        }

        $allowedKeys = ['ulid', 'author_email', 'kind', 'title', 'class_ulid', 'day_of_week', 'starts_at', 'ends_at', 'starts_on', 'ends_on', 'numbering_enabled', 'numbering_start', 'modality', 'location', 'participants'];
        $seenUlids = [];
        $validated = [];

        foreach ($rowsIn as $row) {
            if (! is_array($row)) {
                continue;
            }

            $result = $this->validTimetableActivityRow(array_intersect_key($row, array_flip($allowedKeys)), $rowIssues);

            if ($result === null) {
                continue;
            }

            $resultUlid = is_string($result['ulid']) ? $result['ulid'] : null;

            if ($resultUlid !== null && isset($seenUlids[$resultUlid])) {
                $rowIssues[] = ['domain' => 'timetable_activities', 'ulid' => $resultUlid, 'reason' => $this->t('Outra atividade duplicada neste ficheiro.')];

                continue;
            }

            $seenUlids[(string) $resultUlid] = true;
            $validated[] = $result;
        }

        return $validated;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validTimetableActivityRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;
        $kind = is_string($row['kind'] ?? null) ? TimetableActivityKind::tryFrom($row['kind']) : null;
        $title = is_string($row['title'] ?? null) ? trim($row['title']) : null;
        $classUlidResult = $this->optionalUlidOrInvalidate($row['class_ulid'] ?? null);
        $classUlid = $classUlidResult['ok'] ? $classUlidResult['value'] : null;
        $startsAt = $this->nullableTime($row['starts_at'] ?? null);
        $endsAt = $this->nullableTime($row['ends_at'] ?? null);
        $startsAt = $startsAt === null ? null : substr($startsAt, 0, 5);
        $endsAt = $endsAt === null ? null : substr($endsAt, 0, 5);
        $startsOn = $this->nullableDate($row['starts_on'] ?? null);
        $endsOn = $this->nullableDate($row['ends_on'] ?? null);

        // Schema v19: absent → numbering off, starting at 1. Present but
        // malformed is not «absent»: the row is refused rather than guessed.
        $numberingEnabled = $row['numbering_enabled'] ?? false;
        $numberingStart = $row['numbering_start'] ?? 1;
        $numberingOk = is_bool($numberingEnabled)
            && is_int($numberingStart) && $numberingStart >= 1 && $numberingStart <= 9999;

        // Schema v34 (E13, incremento D): a support's modality, place and participants.
        // Absent ⇒ none (a backup ≤33). Present but malformed is refused, never guessed.
        $modality = $row['modality'] ?? null;
        $location = $row['location'] ?? null;
        $participants = $this->validSupportParticipants($row['participants'] ?? [], sessionRows: false);
        $supportOk = ($modality === null || (is_string($modality) && SupportModality::tryFrom($modality) !== null))
            && ($location === null || (is_string($location) && mb_strlen($location, 'UTF-8') <= 80))
            && $participants !== null;

        // A date that is present but malformed is not «open»: it would widen
        // the validity window in silence.
        $datesOk = (($row['starts_on'] ?? null) === null || $startsOn !== null)
            && (($row['ends_on'] ?? null) === null || $endsOn !== null);

        $valid = $datesOk && $numberingOk && $supportOk && $this->isUlid($ulid)
            && $kind !== null
            && $title !== null && $title !== '' && mb_strlen($title, 'UTF-8') <= 60
            && $classUlidResult['ok']
            && is_int($row['day_of_week'] ?? null) && $row['day_of_week'] >= 1 && $row['day_of_week'] <= 7
            && $startsAt !== null && $endsAt !== null && $endsAt > $startsAt
            && ($startsOn === null || $endsOn === null || $endsOn >= $startsOn);

        if (! $valid) {
            // A fixed sentence — never the title.
            $rowIssues[] = ['domain' => 'timetable_activities', 'ulid' => is_string($ulid) && $this->isUlid($ulid) ? $ulid : null, 'reason' => $this->t('Outra atividade com campos em falta ou inválidos.')];

            return null;
        }

        return [
            'ulid' => $ulid,
            'author_email' => $this->nullableString($row['author_email'] ?? null),
            'kind' => $kind->value,
            'title' => $title,
            'class_ulid' => $classUlid,
            'day_of_week' => $row['day_of_week'],
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            'numbering_enabled' => $numberingEnabled,
            'numbering_start' => $numberingStart,
            'modality' => $modality,
            'location' => is_string($location) && trim($location) !== '' ? trim($location) : null,
            'participants' => $participants,
        ];
    }

    /**
     * Schema v34 — the participants of a support (`sessionRows: false`: student, entry
     * and exit dates) or of one session (`sessionRows: true`: student, presence, the
     * individual observation and whether it is shared with the class teachers). `null`
     * when ANY entry is malformed, or the same student appears twice in a session: the
     * line is refused as a whole, never half-restored.
     *
     * @return list<array<string, mixed>>|null
     */
    private function validSupportParticipants(mixed $entries, bool $sessionRows): ?array
    {
        if ($entries === null || $entries === []) {
            return [];
        }

        if (! is_array($entries) || ! array_is_list($entries) || count($entries) > 60) {
            return null;
        }

        $valid = [];
        $seen = [];

        foreach ($entries as $entry) {
            $student = is_array($entry) && is_array($entry['student'] ?? null) ? $entry['student'] : null;
            $code = $student['pseudonym_code'] ?? null;
            $name = $student['display_name'] ?? null;

            if ($student === null
                || ! $this->isUlid($student['ulid'] ?? null)
                || ! is_string($code) || $code === '' || mb_strlen($code) > 32
                || ($name !== null && (! is_string($name) || mb_strlen($name) > 120))) {
                return null;
            }

            $block = ['ulid' => $student['ulid'], 'pseudonym_code' => $code, 'display_name' => $name === '' ? null : $name];

            // Schema v62 — the date of birth of a student identified in the file (absent ⇒ none).
            if (($student['birth_date'] ?? null) !== null && $block['display_name'] !== null) {
                $block['birth_date'] = $this->pastBirthDate($student['birth_date']);
            }

            if ($sessionRows) {
                $presence = is_string($entry['presence'] ?? null) ? SessionPresence::tryFrom($entry['presence']) : null;
                $observation = $entry['observation'] ?? null;
                $share = $entry['share'] ?? false;
                // Schema v37 — the qualitative appraisal (absent ⇒ none).
                $appraisalRaw = $entry['appraisal'] ?? null;
                $appraisal = is_string($appraisalRaw) ? SessionAppraisal::tryFrom($appraisalRaw) : null;

                if ($presence === null || isset($seen[$student['ulid']])
                    || ($observation !== null && (! is_string($observation) || mb_strlen($observation) > 2000))
                    || ! is_bool($share)
                    || ($appraisalRaw !== null && $appraisal === null)) {
                    return null;
                }

                $seen[$student['ulid']] = true;
                $valid[] = [
                    'student' => $block,
                    'presence' => $presence->value,
                    'observation' => is_string($observation) && trim($observation) !== '' ? $observation : null,
                    'share' => $share,
                    'appraisal' => $presence === SessionPresence::Absent ? null : $appraisal?->value,
                ];

                continue;
            }

            $startsOn = $this->calendarDate($entry['starts_on'] ?? null);
            $endsOn = $this->calendarDate($entry['ends_on'] ?? null);

            if ($startsOn === null
                || (($entry['ends_on'] ?? null) !== null && $endsOn === null)
                || ($endsOn !== null && $endsOn < $startsOn)) {
                return null;
            }

            $valid[] = ['student' => $block, 'starts_on' => $startsOn, 'ends_on' => $endsOn];
        }

        return $valid;
    }

    /**
     * Schema v31 (E13) — the exporter's own accompaniments. The whitelist is exactly
     * the keys the export writes; `id`, `organization_id`, `user_id`, `student_id`,
     * `assigned_by` and `ended_by` are dropped even if a hand-edited file carries
     * them. A second row with the same `ulid` is reported and the first kept. A
     * reason is a FIXED SENTENCE: it never carries the purpose, the shared note or
     * the student's identification.
     *
     * @param  array<string, mixed>  $decoded
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return list<array<string, mixed>>
     */
    private function validAccompanimentRows(array $decoded, array &$rowIssues): array
    {
        $rowsIn = $decoded['accompaniments'] ?? [];

        if (! is_array($rowsIn)) {
            return [];
        }

        $allowedKeys = ['ulid', 'professional_email', 'student', 'responsibility', 'responsibilities', 'starts_on', 'ends_on', 'ended_at', 'purpose', 'shared_note', 'measures'];
        $seen = [];
        $validated = [];

        foreach ($rowsIn as $row) {
            if (! is_array($row)) {
                continue;
            }

            $result = $this->validAccompanimentRow(array_intersect_key($row, array_flip($allowedKeys)), $rowIssues);

            if ($result === null) {
                continue;
            }

            if (isset($seen[$result['ulid']])) {
                $rowIssues[] = ['domain' => 'accompaniments', 'ulid' => (string) $result['ulid'], 'reason' => $this->t('Acompanhamento duplicado neste ficheiro.')];

                continue;
            }

            $seen[$result['ulid']] = true;
            $validated[] = $result;
        }

        return $validated;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validAccompanimentRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;
        $student = is_array($row['student'] ?? null) ? $row['student'] : [];
        $responsibility = is_string($row['responsibility'] ?? null) ? AccompanimentResponsibility::tryFrom($row['responsibility']) : null;
        // Schema v45 — the LIST of responsibilities. Absent in a backup ≤44 ⇒ the list is the
        // single `responsibility`. Present: a non-empty list of distinct known codes that
        // contains `responsibility` (the principal one, still written for older readers).
        $responsibilities = $this->accompanimentResponsibilities($row, $responsibility);
        $startsOn = $this->calendarDate($row['starts_on'] ?? null);
        $endsOn = $this->calendarDate($row['ends_on'] ?? null);
        $endedAt = $this->nullableDateTime($row['ended_at'] ?? null);
        $code = $student['pseudonym_code'] ?? null;
        $name = $student['display_name'] ?? null;
        $purpose = $row['purpose'] ?? null;
        $note = $row['shared_note'] ?? null;

        $valid = $this->isUlid($ulid)
            && $this->isUlid($student['ulid'] ?? null)
            && is_string($code) && $code !== '' && mb_strlen($code) <= 32
            && ($name === null || (is_string($name) && mb_strlen($name) <= 120))
            && $responsibility !== null
            && $responsibilities !== null
            && $startsOn !== null
            // A present-but-malformed date is not «open»: it would widen the validity.
            && (($row['ends_on'] ?? null) === null || $endsOn !== null)
            && ($endsOn === null || $endsOn >= $startsOn)
            && (($row['ended_at'] ?? null) === null || ($endedAt !== null && strtotime($endedAt) !== false))
            && ($purpose === null || (is_string($purpose) && mb_strlen($purpose) <= 1000))
            && ($note === null || (is_string($note) && mb_strlen($note) <= 2000));

        if (! $valid) {
            // A fixed sentence — never the text, never the name.
            $rowIssues[] = ['domain' => 'accompaniments', 'ulid' => is_string($ulid) && $this->isUlid($ulid) ? $ulid : null, 'reason' => $this->t('Acompanhamento com campos em falta ou inválidos.')];

            return null;
        }

        return [
            'ulid' => $ulid,
            'professional_email' => $this->nullableString($row['professional_email'] ?? null),
            'student' => [
                'ulid' => $student['ulid'],
                'pseudonym_code' => $code,
                'display_name' => $name === '' ? null : $name,
                // Schema v62 — the date of birth of a student identified in the file (absent ⇒ none).
                'birth_date' => $name === null || $name === '' ? null : $this->pastBirthDate($student['birth_date'] ?? null),
            ],
            'responsibility' => $responsibility->value,
            'responsibilities' => $responsibilities,
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            'ended_at' => $endedAt,
            'purpose' => $purpose === '' ? null : $purpose,
            'shared_note' => $note === '' ? null : $note,
            // Schema v35 (E13, incremento F). Absent in a backup ≤34 ⇒ none.
            'measures' => $this->validAnchoredMeasureRows($row['measures'] ?? [], $rowIssues),
        ];
    }

    /**
     * Schema v45 — the responsibilities of an accompaniment, in the vocabulary's order.
     * `null` when the row is not acceptable.
     *
     * @param  array<string, mixed>  $row
     * @return list<string>|null
     */
    private function accompanimentResponsibilities(array $row, ?AccompanimentResponsibility $principal): ?array
    {
        if ($principal === null) {
            return null;
        }

        if (! array_key_exists('responsibilities', $row)) {
            return [$principal->value];
        }

        $given = $row['responsibilities'];

        if (! is_array($given) || $given === [] || ! array_is_list($given)) {
            return null;
        }

        foreach ($given as $value) {
            if (! is_string($value) || AccompanimentResponsibility::tryFrom($value) === null) {
                return null;
            }
        }

        if (count(array_unique($given)) !== count($given) || ! in_array($principal->value, $given, true)) {
            return null;
        }

        return Accompaniment::normaliseResponsibilities($given);
    }

    /**
     * Schema v35 (E13, incremento F) — the measures anchored on the student in one
     * accompaniment. Whitelisted key by key; a measure that is not whole is reported
     * with a FIXED sentence (never its text) and left out, and its accompaniment still
     * restores. A code this version does not know refuses the measure, never the file.
     *
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return list<array<string, mixed>>
     */
    private function validAnchoredMeasureRows(mixed $measuresIn, array &$rowIssues): array
    {
        if (! is_array($measuresIn)) {
            return [];
        }

        $valid = [];
        $seen = [];

        foreach ($measuresIn as $measure) {
            if (! is_array($measure)) {
                continue;
            }

            $ulid = $measure['ulid'] ?? null;
            $text = static fn (mixed $value, int $max): bool => $value === null || (is_string($value) && mb_strlen($value) <= $max);
            $whole = $this->isUlid($ulid)
                && is_string($measure['title'] ?? null) && $measure['title'] !== '' && mb_strlen($measure['title']) <= 255
                && InterventionStatus::tryFrom((string) ($measure['status'] ?? '')) !== null
                && $this->calendarDate($measure['started_on'] ?? null) !== null
                && (($measure['intervention_type'] ?? null) === null || InterventionType::tryFrom((string) $measure['intervention_type']) !== null)
                && (($measure['purpose'] ?? null) === null || InterventionPurpose::tryFrom((string) $measure['purpose']) !== null)
                && (($measure['legal_mapping_source'] ?? null) === null || LegalMappingSource::tryFrom((string) $measure['legal_mapping_source']) !== null)
                && $text($measure['intervention_type_label'] ?? null, 255)
                && $text($measure['motive_code'] ?? null, 64) && $text($measure['motive_label'] ?? null, 300)
                && $text($measure['strategy_code'] ?? null, 64) && $text($measure['strategy_label'] ?? null, 300)
                && $text($measure['objective'] ?? null, 1000) && $text($measure['frequency'] ?? null, 200)
                && $text($measure['tracking_indicator'] ?? null, 300) && $text($measure['application_context'] ?? null, 200) && $text($measure['class_guidance'] ?? null, 300)
                && $text($measure['description'] ?? null, 5000) && $text($measure['legal_framework_code'] ?? null, 64)
                // A present-but-malformed date is not «none».
                && (($measure['expected_end_on'] ?? null) === null || $this->calendarDate($measure['expected_end_on']) !== null)
                && (($measure['review_on'] ?? null) === null || $this->calendarDate($measure['review_on']) !== null)
                && (($measure['concluded_on'] ?? null) === null || $this->calendarDate($measure['concluded_on']) !== null);

            if (! $whole) {
                $rowIssues[] = ['domain' => 'accompaniment_measures', 'ulid' => $this->isUlid($ulid) ? (string) $ulid : null, 'reason' => $this->t('Medida do acompanhamento com campos em falta ou inválidos.')];

                continue;
            }

            if (! $this->legalFramingIsKnown($measure)) {
                $rowIssues[] = ['domain' => 'accompaniment_measures', 'ulid' => (string) $ulid, 'reason' => $this->t('Medida de suporte ou adaptação com um código que esta versão do Lapispro não conhece.')];

                continue;
            }

            if (isset($seen[$ulid])) {
                $rowIssues[] = ['domain' => 'accompaniment_measures', 'ulid' => (string) $ulid, 'reason' => $this->t('Medida do acompanhamento duplicada neste ficheiro.')];

                continue;
            }

            $seen[$ulid] = true;
            $pairs = [];

            foreach (is_array($measure['support_measures'] ?? null) ? $measure['support_measures'] : [] as $pair) {
                $pairs[] = [
                    'level' => $pair['level'],
                    'code' => $pair['code'],
                    'legal_mapping_source' => LegalMappingSource::tryFrom((string) ($pair['legal_mapping_source'] ?? ''))?->value,
                    'legal_framework_code' => is_string($pair['legal_framework_code'] ?? null) && mb_strlen($pair['legal_framework_code']) <= 64 ? $pair['legal_framework_code'] : null,
                ];
            }

            $reviews = [];

            foreach (is_array($measure['reviews'] ?? null) ? $measure['reviews'] : [] as $review) {
                if (! is_array($review) || ! $this->isUlid($review['ulid'] ?? null) || $this->calendarDate($review['reviewed_on'] ?? null) === null
                    || ! (($review['notes'] ?? null) === null || (is_string($review['notes']) && mb_strlen($review['notes']) <= 2000))) {
                    $rowIssues[] = ['domain' => 'accompaniment_measures', 'ulid' => (string) $ulid, 'reason' => $this->t('Revisão de uma medida do acompanhamento com campos em falta ou inválidos.')];

                    continue;
                }

                $reviews[] = [
                    'ulid' => $review['ulid'],
                    'reviewed_on' => $this->calendarDate($review['reviewed_on']),
                    'effectiveness' => InterventionEffectiveness::tryFrom((string) ($review['effectiveness'] ?? ''))?->value,
                    'implementation' => InterventionImplementation::tryFrom((string) ($review['implementation'] ?? ''))?->value,
                    'adequacy' => InterventionAdequacy::tryFrom((string) ($review['adequacy'] ?? ''))?->value,
                    'decision' => InterventionDecision::tryFrom((string) ($review['decision'] ?? ''))?->value,
                    'notes' => $this->nullableString($review['notes'] ?? null),
                ];
            }

            $subjects = is_array($measure['subject_ulids'] ?? null)
                ? array_values(array_unique(array_filter($measure['subject_ulids'], fn (mixed $value): bool => $this->isUlid($value))))
                : [];

            $valid[] = [
                'ulid' => $ulid,
                'intervention_type' => $this->nullableString($measure['intervention_type'] ?? null),
                'intervention_type_label' => $this->nullableString($measure['intervention_type_label'] ?? null),
                'purpose' => $this->nullableString($measure['purpose'] ?? null),
                'motive_code' => $this->nullableString($measure['motive_code'] ?? null),
                'motive_label' => $this->nullableString($measure['motive_label'] ?? null),
                'strategy_code' => $this->nullableString($measure['strategy_code'] ?? null),
                'strategy_label' => $this->nullableString($measure['strategy_label'] ?? null),
                'objective' => $this->nullableString($measure['objective'] ?? null),
                'frequency' => $this->nullableString($measure['frequency'] ?? null),
                'tracking_indicator' => $this->nullableString($measure['tracking_indicator'] ?? null),
                'application_context' => $this->nullableString($measure['application_context'] ?? null),
                'class_guidance' => $this->nullableString($measure['class_guidance'] ?? null),
                // v50 (EE06). Absent in a backup ≤49 ⇒ null.
                'curricular_changes' => $this->curricularText($measure['curricular_changes'] ?? null),
                'curricular_expectations' => $this->curricularText($measure['curricular_expectations'] ?? null),
                'curricular_assessment' => $this->curricularText($measure['curricular_assessment'] ?? null),
                'title' => $measure['title'],
                'description' => $this->nullableString($measure['description'] ?? null),
                'status' => $measure['status'],
                'started_on' => $this->calendarDate($measure['started_on']),
                'expected_end_on' => $this->calendarDate($measure['expected_end_on'] ?? null),
                'review_on' => $this->calendarDate($measure['review_on'] ?? null),
                'concluded_on' => $this->calendarDate($measure['concluded_on'] ?? null),
                'support_measure_level' => $this->nullableString($measure['support_measure_level'] ?? null),
                'support_measure_code' => $this->nullableString($measure['support_measure_code'] ?? null),
                'evaluation_adaptation_code' => $this->nullableString($measure['evaluation_adaptation_code'] ?? null),
                'legal_mapping_source' => $this->nullableString($measure['legal_mapping_source'] ?? null),
                'legal_framework_code' => $this->nullableString($measure['legal_framework_code'] ?? null),
                'support_measures' => $pairs,
                'subject_ulids' => $subjects,
                'reviews' => $reviews,
            ];
        }

        return $valid;
    }

    /**
     * One element of a curricular adaptation (v50): optional, so a malformed or oversized one
     * is dropped on its own and never takes the measure with it.
     */
    private function curricularText(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' && mb_strlen($value) <= CurricularAdaptationContent::MAX_LENGTH ? $value : null;
    }

    /**
     * A date that EXISTS in the calendar («2026-13-45» has the right shape and is
     * not one): `nullableDate()` only checks the shape, and a restore that reached
     * Carbon with it would fail half-way instead of refusing the row.
     */
    private function calendarDate(mixed $value): ?string
    {
        $date = $this->nullableDate($value);

        if ($date === null) {
            return null;
        }

        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return $parsed !== false && $parsed->format('Y-m-d') === $date ? $date : null;
    }

    /**
     * Schema v19 — the exporter's own per-session records of their «outras
     * atividades» (`TimetableActivitySession`). The whitelist is exactly the
     * twelve keys the export writes; `id`, `organization_id`, `user_id`,
     * `timetable_activity_id`, `class_id` and `academic_year_id` are dropped
     * even if a hand-edited file carries them. A second row with the same
     * `ulid`, or for the same (`activity_ulid`, `occurs_on`), in the SAME file
     * is reported and the first one kept. A reason is a fixed sentence: it
     * never carries the text of a summary.
     *
     * @param  array<string, mixed>  $decoded
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return list<array<string, mixed>>
     */
    private function validTimetableActivitySessionRows(array $decoded, array &$rowIssues): array
    {
        $rowsIn = $decoded['timetable_activity_occurrences'] ?? [];

        if (! is_array($rowsIn)) {
            return [];
        }

        $allowedKeys = ['ulid', 'author_email', 'activity_ulid', 'activity_kind', 'activity_title', 'class_ulid', 'occurs_on', 'starts_at', 'ends_at', 'summary', 'status', 'sequence_number', 'duration_minutes', 'next_steps', 'share_next_steps', 'not_held_reason', 'rescheduled_from_ulid', 'intervention_ulids', 'participants', 'system_tag_codes', 'tag_ulids'];
        $seenUlids = [];
        $seenNaturalKeys = [];
        $validated = [];

        foreach ($rowsIn as $row) {
            if (! is_array($row)) {
                continue;
            }

            $result = $this->validTimetableActivitySessionRow(array_intersect_key($row, array_flip($allowedKeys)), $rowIssues);

            if ($result === null) {
                continue;
            }

            $resultUlid = is_string($result['ulid']) ? $result['ulid'] : '';
            $naturalKey = is_string($result['activity_ulid']) ? $result['activity_ulid'].'|'.$result['occurs_on'] : null;

            if (isset($seenUlids[$resultUlid]) || ($naturalKey !== null && isset($seenNaturalKeys[$naturalKey]))) {
                $rowIssues[] = ['domain' => 'timetable_activity_occurrences', 'ulid' => $resultUlid, 'reason' => $this->t('Sessão duplicada neste ficheiro.')];

                continue;
            }

            $seenUlids[$resultUlid] = true;

            if ($naturalKey !== null) {
                $seenNaturalKeys[$naturalKey] = true;
            }

            $validated[] = $result;
        }

        return $validated;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function validTimetableActivitySessionRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;
        $kind = is_string($row['activity_kind'] ?? null) ? TimetableActivityKind::tryFrom($row['activity_kind']) : null;
        $title = is_string($row['activity_title'] ?? null) ? trim($row['activity_title']) : null;
        $status = is_string($row['status'] ?? null) ? TimetableActivitySessionStatus::tryFrom($row['status']) : null;
        $activityUlidResult = $this->optionalUlidOrInvalidate($row['activity_ulid'] ?? null);
        $activityUlid = $activityUlidResult['ok'] ? $activityUlidResult['value'] : null;
        $classUlidResult = $this->optionalUlidOrInvalidate($row['class_ulid'] ?? null);
        $classUlid = $classUlidResult['ok'] ? $classUlidResult['value'] : null;
        $occursOn = $this->nullableDate($row['occurs_on'] ?? null);
        $startsAt = $this->nullableTime($row['starts_at'] ?? null);
        $endsAt = $this->nullableTime($row['ends_at'] ?? null);
        $startsAt = $startsAt === null ? null : substr($startsAt, 0, 5);
        $endsAt = $endsAt === null ? null : substr($endsAt, 0, 5);
        $summary = $row['summary'] ?? null;
        $number = $row['sequence_number'] ?? null;

        // Schema v34 (E13, incremento D): the intervention diary. All optional; a
        // backup ≤33 carries none of it.
        $duration = $row['duration_minutes'] ?? null;
        $nextSteps = $row['next_steps'] ?? null;
        $shareNextSteps = $row['share_next_steps'] ?? false;
        $reasonRaw = $row['not_held_reason'] ?? null;
        $reason = is_string($reasonRaw) ? SessionNotHeldReason::tryFrom($reasonRaw) : null;
        $rescheduledFromResult = $this->optionalUlidOrInvalidate($row['rescheduled_from_ulid'] ?? null);
        $rescheduledFrom = $rescheduledFromResult['ok'] ? $rescheduledFromResult['value'] : null;
        $interventionUlids = $row['intervention_ulids'] ?? [];
        $participants = $this->validSupportParticipants($row['participants'] ?? [], sessionRows: true);
        // Schema v37 — the session's diary tags: system ones by code, the exporter's by ulid.
        $systemTagCodes = $row['system_tag_codes'] ?? [];
        $tagUlids = $row['tag_ulids'] ?? [];
        $tagsOk = is_array($systemTagCodes) && array_is_list($systemTagCodes) && count($systemTagCodes) <= 20
            && collect($systemTagCodes)->every(fn (mixed $value): bool => is_string($value) && preg_match('/^[a-z_]{1,60}$/', $value) === 1)
            && is_array($tagUlids) && array_is_list($tagUlids) && count($tagUlids) <= 20
            && collect($tagUlids)->every(fn (mixed $value): bool => $this->isUlid($value));
        $diaryOk = $tagsOk && ($duration === null || (is_int($duration) && $duration >= 1 && $duration <= 1440))
            && ($nextSteps === null || (is_string($nextSteps) && mb_strlen($nextSteps, 'UTF-8') <= 4000))
            && is_bool($shareNextSteps)
            && ($reasonRaw === null || $reason !== null)
            && $rescheduledFromResult['ok']
            && is_array($interventionUlids) && count($interventionUlids) <= 20
            && collect($interventionUlids)->every(fn (mixed $value): bool => $this->isUlid($value))
            && $participants !== null;

        $realDate = $occursOn !== null
            && checkdate((int) substr($occursOn, 5, 2), (int) substr($occursOn, 8, 2), (int) substr($occursOn, 0, 4));

        $valid = $this->isUlid($ulid) && $diaryOk
            && $kind !== null && $status !== null
            && $title !== null && $title !== '' && mb_strlen($title, 'UTF-8') <= 60
            && $activityUlidResult['ok'] && $classUlidResult['ok']
            && $realDate
            && $startsAt !== null && $endsAt !== null && $endsAt > $startsAt
            && ($summary === null || (is_string($summary) && mb_strlen($summary, 'UTF-8') <= TimetableActivitySession::SUMMARY_MAX))
            && ($number === null || (is_int($number) && $number >= 1));

        if (! $valid) {
            // A fixed sentence — never the title, never the summary.
            $rowIssues[] = ['domain' => 'timetable_activity_occurrences', 'ulid' => is_string($ulid) && $this->isUlid($ulid) ? $ulid : null, 'reason' => $this->t('Sessão de outra atividade com campos em falta ou inválidos.')];

            return null;
        }

        $summary = is_string($summary) && trim($summary) !== '' ? $summary : null;

        return [
            'ulid' => $ulid,
            'author_email' => $this->nullableString($row['author_email'] ?? null),
            'activity_ulid' => $activityUlid,
            'activity_kind' => $kind->value,
            'activity_title' => $title,
            'class_ulid' => $classUlid,
            'occurs_on' => $occursOn,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'summary' => $summary,
            'status' => $status->value,
            // A number only means something on a session done: anywhere else it
            // is dropped, exactly as leaving «realizada» clears it.
            'sequence_number' => $status->wasHeld() ? $number : null,
            'duration_minutes' => $duration,
            'next_steps' => is_string($nextSteps) && trim($nextSteps) !== '' ? $nextSteps : null,
            'share_next_steps' => $shareNextSteps,
            // A reason only means something on a session that was not held.
            'not_held_reason' => $status === TimetableActivitySessionStatus::NotHeld ? $reason?->value : null,
            'rescheduled_from_ulid' => $rescheduledFrom,
            'intervention_ulids' => array_values(array_unique(array_map('strval', $interventionUlids))),
            'participants' => $participants,
            'system_tag_codes' => array_values(array_unique(array_map('strval', $systemTagCodes))),
            'tag_ulids' => array_values(array_unique(array_map('strval', $tagUlids))),
        ];
    }

    /**
     * The same discipline as `optionalUlidOrInvalidate()`, for a datetime
     * field: absent or explicit `null` is a real absence (`value: null`);
     * present but not a parseable datetime string is unsafe and invalidates
     * the whole row, never silently coerced to null.
     *
     * Stricter than `nullableDateTime()` on purpose: that helper only checks
     * for a non-empty string, and a value like "ontem" would then reach the
     * writer and throw inside the import transaction — losing the whole file
     * over one note. The accepted value is normalised to the application's
     * timezone, so the writer stores the same instant the export described,
     * whatever offset the file carried.
     *
     * @return array{ok: true, value: string|null}|array{ok: false}
     */
    private function optionalDateTimeOrInvalidate(mixed $value): array
    {
        if ($value === null) {
            return ['ok' => true, 'value' => null];
        }

        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?$/', $value) !== 1) {
            return ['ok' => false];
        }

        try {
            $parsed = Carbon::parse($value);
        } catch (Throwable) {
            return ['ok' => false];
        }

        return ['ok' => true, 'value' => $parsed->setTimezone((string) config('app.timezone'))->toIso8601String()];
    }
}
