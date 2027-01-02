<?php

namespace Tests\Feature\Backup;

use App\Actions\Entitlements\GrantCapabilitiesDirectly;
use App\Actions\HigherEducation\AcceptHigherEducationConditions;
use App\Models\AcademicCalendarException;
use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\AssessmentMomentOrigin;
use App\Models\AssessmentProfileVersion;
use App\Models\CalendarEvent;
use App\Models\ClassCharacterisation;
use App\Models\ClassGroup;
use App\Models\ClassGroupMembership;
use App\Models\Classification;
use App\Models\ClassificationScope;
use App\Models\ClassificationStatus;
use App\Models\ClassNotebookEntry;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\Domain;
use App\Models\DomainAppreciationDecision;
use App\Models\EducationLevel;
use App\Models\Enrollment;
use App\Models\EnrollmentCharacterisation;
use App\Models\EnrollmentCharacterisationSourceMeasure;
use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\ExternalSubjectResult;
use App\Models\HigherEducationExamAttempt;
use App\Models\Instrument;
use App\Models\InstrumentStudentComment;
use App\Models\InstrumentType;
use App\Models\Intervention;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionEffectiveness;
use App\Models\InterventionReview;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\LearningLink;
use App\Models\LessonSequence;
use App\Models\LessonSequenceItem;
use App\Models\LibraryEntryAlias;
use App\Models\Organization;
use App\Models\ProfileVersionPeriod;
use App\Models\RectificationReason;
use App\Models\Report;
use App\Models\ReportLibraryEntry;
use App\Models\ResultsAnalysisNote;
use App\Models\ResultState;
use App\Models\Scale;
use App\Models\SchoolClass;
use App\Models\SelfAssessment;
use App\Models\SelfAssessmentFilledBy;
use App\Models\SelfAssessmentQuestion;
use App\Models\SelfAssessmentQuestionRole;
use App\Models\SelfAssessmentResponse;
use App\Models\SelfAssessmentStatus;
use App\Models\SelfAssessmentTemplate;
use App\Models\SheetMomentKind;
use App\Models\Student;
use App\Models\StudentDistinction;
use App\Models\StudentIdentity;
use App\Models\StudentNotebookEntry;
use App\Models\StudentPedagogicalProfile;
use App\Models\Subject;
use App\Models\SubjectParticipation;
use App\Models\TimetableActivity;
use App\Models\User;
use App\Services\Assessment\ActivateProfileVersion;
use App\Services\Assessment\BuildClassStatistics;
use App\Services\Assessment\BuildEvaluationSheet;
use App\Services\Assessment\BuildResultsProgression;
use App\Services\Assessment\CaptureInterimAssessment;
use App\Services\Assessment\ClassResultsCalculator;
use App\Services\Assessment\InstrumentBuilder;
use App\Services\Assessment\Moments\ConsolidateAssessmentMoment;
use App\Services\Assessment\ProfileBuilder;
use App\Services\Assessment\RecordScores;
use App\Services\HigherEducation\HigherEducationUnitView;
use App\Services\Import\Backup\BuildImportPlan;
use App\Services\StudentEnrollmentService;
use App\Support\Entitlements\Entitlements;
use App\Support\HigherEducation\Conditions;
use BackedEnum;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ComparesOrganizationsTableByTable;
use Tests\Feature\Accompaniment\Concerns\BuildsSynthesisFixtures;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationGrids;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationUnits;
use Tests\TestCase;
use UnitEnum;
use ZipArchive;

/**
 * RECUPERAÇÃO INTEGRAL do trabalho de uma professora a partir da sua cópia de segurança pessoal.
 *
 * Uma professora fictícia com um ano inteiro de trabalho — estrutura e perfil com duas versões,
 * turma com inscrição tardia, «não aplicável», faltas e uma aluna que não frequenta a disciplina,
 * instrumentos de vários tipos, classificações retificadas, decisões por domínio, autoavaliações,
 * intercalar, momento consolidado e Pauta guardada, relatórios finalizados e em rascunho,
 * caracterizações, descritores pessoais, Educação Especial (acompanhamento, medidas, adaptação,
 * apoio com diário, objetivos), Ensino Superior (regime, componentes, grelha, melhorias e o seu
 * fecho, épocas de exame e decisão), calendário, sequências de aulas e resultados externos.
 *
 * A conta perde-se (é anonimizada) e a professora volta a registar-se com o mesmo email: uma conta
 * e uma organização VAZIAS. Restaura a cópia pelo mesmo percurso HTTP que usaria e compara-se:
 *
 *  - TODAS as tabelas da organização, campo a campo, pela regra de `ComparesOrganizationsTableByTable`
 *    (só ficam de fora ids, ULID, organization_id e os carimbos de criação/alteração da linha);
 *  - os VALORES CALCULADOS: o motor por período e acumulado, a Pauta com a base da proposta, a
 *    estatística da turma, a progressão e os resultados da unidade do Ensino Superior.
 *
 * O que a cópia não leva está em NOT_RECOVERED, cada tabela com o motivo; uma tabela com dados na
 * origem que não seja comparada nem esteja nessa lista faz o teste falhar.
 *
 * Só dados fictícios.
 */
class FullTeacherRecoveryTest extends TestCase
{
    use BuildsHigherEducationGrids;
    use BuildsHigherEducationUnits;
    use BuildsSynthesisFixtures;
    use ComparesOrganizationsTableByTable;
    use RefreshDatabase;

    /**
     * Tabelas que a origem tem e que o restauro, de propósito, não repõe tal como estavam — com o motivo.
     * Os motivos são os de `BackupTableCoverageTest::EXCLUDED` e de `docs/backup-schema.md`, «O que nunca é
     * importado» (que lista também `class_teaching_periods`, uma tabela sem `organization_id`).
     */
    private const array NOT_RECOVERED = [
        'audit_events' => 'Auditoria: a de cada conta é a dela; o restauro escreve o seu próprio evento.',
        'class_teaching_periods' => 'Registo da organização sobre quem leciona desde quando; o restauro abre um período novo («restored»).',
        'data_exports' => 'Operação: a exportação que produziu a cópia.',
        'data_imports' => 'Operação: o próprio restauro.',
        'higher_education_condition_acceptances' => 'Aceitação das condições do Ensino Superior: prova de uma conta; a conta nova aceita-as de novo.',
        'legal_acceptances' => 'Aceitação das condições de utilização: prova do contrato de uma conta.',
        'organization_module_overrides' => 'Comercial: concessões de módulos da organização.',
        'organization_subscriptions' => 'Comercial: subscrição.',
        'organization_memberships' => 'Membros: a conta nova é membro da sua organização desde que se registou.',
        'capability_grants' => 'Comercial: concessão direta de capacidades.',
        'capability_grant_module' => 'Comercial: módulos de uma concessão.',
        'usage_events' => 'Utilização.',
        'usage_daily_rollups' => 'Utilização.',
        'usage_user_states' => 'Utilização.',
        'calculation_snapshots' => 'Resultados calculados nunca viajam: recalculam-se.',
        'class_profile_migrations' => 'Auditoria da turma.',
        'self_assessment_accesses' => 'Credenciais dos cartões de autoavaliação.',
    ];

    /**
     * Campos que o restauro não repõe tal como estavam e que, de propósito ou por limitação conhecida, não se
     * comparam — cada um com o motivo. Nenhum entra no cálculo (os valores calculados comparam-se à parte).
     */
    private const array KNOWN_DIFFERENCES = [
        '*' => [
            'lock_version' => 'Contador técnico da edição concorrente (bloqueio otimista): a linha restaurada é uma linha nova e o contador recomeça. Não é um facto pedagógico.',
        ],
        'assessment_profile_versions' => [
            'activated_by' => 'Quem ativou a versão não viaja (só a data da ativação). Metadado de histórico.',
            'created_from_version_id' => 'A ligação «criada a partir da versão anterior» não viaja; as versões viajam todas, completas.',
            'superseded_by_version_id' => 'A ligação «substituída pela versão seguinte» não viaja (o histórico do perfil deixa de a mostrar); o estado «substituída» e a data viajam.',
        ],
        'student_distinctions' => [
            'created_by' => 'A cópia leva só o par de alunos; quem os marcou como diferentes não viaja.',
        ],
        'instruments' => [
            'cancelled_by' => 'Quem anulou não viaja (o motivo, a data e o estado anterior viajam).',
            'completed_by' => 'Quem concluiu a correção não viaja (a data viaja).',
        ],
        'report_library_entries' => [
            'shared_at' => 'Por desenho (P8.2): os descritores restauram-se privados; a partilha é uma relação com os colegas de uma organização.',
            'archived_at' => 'A cópia leva só «arquivado»; a data do arquivo passa a ser a do restauro.',
            'restored_from_ulid' => 'Técnico: a aprendizagem recriada com um ulid novo guarda o do ficheiro, para um segundo restauro a reconhecer.',
        ],
    ];

    /**
     * Linhas inteiras que, por desenho documentado, existem só de um dos lados.
     *
     * @var array<string, array{side: string, field: string, value: string, count: int, reason: string}>
     */
    private const array KNOWN_ROWS = [
        'reports' => ['side' => 'origem', 'field' => 'status', 'value' => 'draft', 'count' => 1, 'reason' => 'Só os relatórios finalizados viajam (docs/backup-schema.md, «Documentos»): o rascunho regenera-se a partir dos dados. O texto que o professor escreveu no rascunho perde-se.'],
        'assessment_moments' => ['side' => 'destino', 'field' => 'origin', 'value' => 'legacy_conversion', 'count' => 1, 'reason' => 'Depois do restauro a aplicação integra as intercalares e as Pautas soltas num momento «Histórico anterior à consolidação» (docs/backup-schema.md, schema v29).'],
    ];

    /** Os domínios que o pedido de verificação enumera, pela tabela onde vivem: todos têm de ter dados na origem. */
    private const array COVERED = [
        // Estrutura, critérios e ponderações (com duas versões do perfil).
        'academic_years', 'academic_periods', 'subjects', 'domains', 'assessment_profiles', 'assessment_profile_versions', 'profile_version_domains', 'profile_version_periods',
        // Turmas, alunos e inscrições (tardia incluída).
        'classes', 'class_teachers', 'students', 'student_identities', 'enrollments',
        // Instrumentos, pontuações, classificações e retificações.
        'instruments', 'instrument_items', 'item_domain_allocations', 'student_item_scores', 'classifications',
        // Autoavaliações, intercalares, momentos e Pautas.
        'self_assessment_templates', 'self_assessment_questions', 'self_assessments', 'self_assessment_responses', 'interim_assessments', 'assessment_moments', 'evaluation_sheet_exports',
        // Relatórios, caracterizações, descritores e aprendizagens (com as outras designações e as associações).
        'reports', 'enrollment_characterisations', 'enrollment_characterisation_source_measures', 'class_characterisations', 'report_library_entries',
        'library_entry_aliases', 'learning_links',
        // Registos, estratégias, observações, caderno, grupos, caderneta e perfil pedagógico.
        'evidence_records', 'interventions', 'intervention_reviews', 'results_analysis_notes', 'instrument_student_comments', 'class_notebook_entries',
        'class_groups', 'class_group_memberships', 'student_notebook_entries', 'student_pedagogical_profiles', 'scales', 'scale_levels',
        // Educação Especial: acompanhamento, medidas, objetivos, apoios e diário.
        'accompaniments', 'accompaniment_responsibilities', 'student_goals', 'student_goal_observations', 'student_goal_reviews',
        'timetable_activities', 'timetable_activity_participants', 'timetable_activity_sessions', 'timetable_activity_session_participants',
        // Ensino Superior: regime, componentes, classificações, grelha, melhorias, épocas e decisões.
        'higher_education_regimes', 'higher_education_components', 'higher_education_component_scores', 'higher_education_grids', 'higher_education_grid_items',
        'higher_education_grid_cells', 'higher_education_grid_students', 'higher_education_improvements', 'higher_education_exam_attempts', 'higher_education_score_events',
        // Calendário, sequências, decisões por domínio, participações e resultados externos.
        'calendar_events', 'calendar_event_school_class', 'academic_calendar_exceptions', 'lesson_sequences', 'lesson_sequence_items',
        'domain_appreciation_decisions', 'subject_participations', 'external_subject_results', 'student_distinctions',
    ];

    private const string TEACHER_EMAIL = 'docente.ficticia@exemplo.test';

    private string $teacherEmail;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        // Um dia fixo, depois de tudo o que o cenário regista (o relógio real faria o teste mudar sozinho).
        $this->travelTo(Carbon::parse('2027-03-15 10:00:00'));
    }

    #[Test]
    public function a_teacher_recovers_all_her_work_from_her_own_backup_into_an_empty_account(): void
    {
        $this->buildTeacherWork();
        $teacher = $this->heTeacher;
        $source = $this->heOrganization;
        $this->teacherEmail = (string) $teacher->email;

        $sourceTables = $this->organizationSnapshot($source);
        $sourceEngine = $this->engineReadings($source);

        // O que o ensaio cobre de facto: cada um destes domínios tem dados na origem.
        $this->assertSame([], array_values(array_diff(self::COVERED, array_keys($sourceTables))), 'O cenário não tem dados nestas tabelas.');
        $this->assertNotNull(collect($sourceEngine['7.º A · progressão']['students'])->firstWhere('name', 'Ana Fictícia')['periods'][0]['weighted_average'] ?? null, 'O motor tem valores a comparar.');
        $file = $this->exportBackup($teacher, $source);

        // A conta perde-se: é anonimizada (o email deixa de ser o dela). A professora regista-se de
        // novo com o mesmo email — uma conta e uma organização pessoal vazias — e restaura a cópia.
        $teacher->forceFill(['email' => 'anonimizada-'.Str::lower(Str::random(8)).'@exemplo.invalid'])->save();
        $sourceBeforeRestore = $this->organizationSnapshot($source);
        [$newAccount, $destination] = $this->emptyAccountWithTheSameEmail();
        $this->assertSame([], array_diff_key($this->organizationSnapshot($destination), self::NOT_RECOVERED), 'A conta nova começa sem nenhum dado pedagógico.');

        $import = $this->upload($file, $newAccount, $destination);
        $this->assertSame([], $import->canonical_snapshot['validation_issues'] ?? [], 'A cópia genuína não tem linhas recusadas.');
        $this->confirmRestore($import, $newAccount, $destination);

        // 1. Tabela a tabela, campo a campo.
        $destinationTables = $this->organizationSnapshot($destination);
        $unclassified = array_values(array_diff(array_keys($sourceTables), array_keys($destinationTables), array_keys(self::NOT_RECOVERED)));
        $this->assertSame([], $unclassified, 'Tabelas com dados na origem que o restauro deixou vazias sem motivo escrito.');
        // 2. Os valores calculados.
        $destinationEngine = $this->engineReadings($destination);
        $this->assertSame(array_keys($sourceEngine), array_keys($destinationEngine));

        $changed = array_keys(array_filter($sourceEngine, fn (mixed $value, string $reading): bool => $value !== $destinationEngine[$reading], ARRAY_FILTER_USE_BOTH));

        foreach ($changed as $reading) {
            $this->assertSame($sourceEngine[$reading], $destinationEngine[$reading], 'Valores calculados que mudaram no restauro: '.implode(' | ', $changed));
        }

        $differences = $this->snapshotDifferences($this->withoutKnownRows($sourceTables, 'origem'), $this->withoutKnownRows($destinationTables, 'destino'), array_keys(self::NOT_RECOVERED));
        $this->assertSame([], $differences, 'O restauro não repôs exatamente o que a origem tinha:'.PHP_EOL.$this->describe($differences));

        // As correções desta verificação, ditas uma a uma (a comparação acima já as cobre).
        $this->inTenant($destination, function (): void {
            $class = SchoolClass::query()->where('label', '7.º A')->sole();
            $this->assertSame('7.º', $class->grade_level, 'O ano de escolaridade da turma volta.');
            $this->assertTrue((bool) Enrollment::query()->where('class_id', $class->id)->where('class_number', 6)->sole()->is_late_entry, 'A entrada tardia volta a estar marcada.');
            $this->assertTrue((bool) Intervention::query()->get()->firstWhere('title', 'Treino orientado')?->include_in_report, 'A estratégia volta a ser destacada nos relatórios.');
            $this->assertSame(3, DB::table('higher_education_grid_students')->where('organization_id', $class->organization_id)->whereNotNull('transferred_event_id')->count(), 'A grelha volta a saber o que transferiu.');
            $this->assertSame('2013-05-02', StudentIdentity::query()->get()->firstWhere('display_name', 'Gonçalo Fictício')?->birth_date?->toDateString(), 'A data de nascimento de um aluno sem turma volta.');
            $this->assertNotNull(SchoolClass::query()->where('label', '7.º B (projeto)')->sole()->archived_at, 'A turma arquivada volta arquivada.');
            $strategy = Intervention::query()->get()->firstWhere('title', 'Treino orientado');
            $this->assertSame(['Duas vezes por semana', 'Problemas resolvidos sem ajuda'], [$strategy?->frequency, $strategy?->tracking_indicator], 'Os campos da estratégia voltam.');
        });

        // 3. Uma segunda restauração do mesmo ficheiro não tem nada de novo e não mexe em nada.
        $again = $this->upload($file, $newAccount, $destination);
        $plan = $this->inTenant($destination, fn (): array => app(BuildImportPlan::class)->build($again->canonical_snapshot ?? [], $destination, $newAccount, []));
        $this->assertFalse($plan['can_confirm'], 'Uma segunda restauração não tem nada de novo.');
        $this->assertSame(array_diff_key($destinationTables, self::NOT_RECOVERED), array_diff_key($this->organizationSnapshot($destination), self::NOT_RECOVERED));

        // A organização de origem ficou exatamente como estava: o restauro só escreveu no destino.
        $this->assertSame($sourceBeforeRestore, $this->organizationSnapshot($source), 'O restauro mexeu na organização de origem.');

        // 4. Um elemento anulado restaurado volta a poder ser reativado: volta ao estado que tinha.
        $cancelled = $this->inTenant($destination, fn (): Instrument => Instrument::query()->where('status', 'cancelled')->sole());
        $this->assertSame('Enunciado com uma gralha.', $cancelled->cancellation_reason);
        $this->actAs($newAccount, $destination)->post("/instruments/{$cancelled->ulid}/revert-cancellation")->assertSessionHasNoErrors();
        $this->assertSame('completed', $this->inTenant($destination, fn (): string => $cancelled->fresh()->status->value));

        $this->recordEvidence($sourceTables, $destinationTables, $sourceEngine);
    }

    #[Test]
    public function what_a_file_does_not_say_never_becomes_an_identified_date_of_birth_or_a_cancelled_element_without_a_way_back(): void
    {
        $this->buildTeacherWork();
        $teacher = $this->heTeacher;
        $source = $this->heOrganization;
        $this->teacherEmail = (string) $teacher->email;

        // Um aluno só do apoio, que a professora não acompanha nem tem numa turma: viaja só pelo pseudónimo.
        $hidden = $this->unenrolled($source, 'Rui Fictício', ['birth_date' => '2012-02-03']);
        $support = $this->inTenant($source, fn (): TimetableActivity => TimetableActivity::query()->sole());
        $this->join($source, $support, $hidden);

        $file = $this->exportBackup($teacher, $source);
        $json = $this->zipJson($file);
        $blocks = collect($json['timetable_activities'])->flatMap(fn (array $activity): array => $activity['participants'])->pluck('student')->keyBy('ulid');
        $this->assertSame([null, null], [$blocks[$hidden->ulid]['display_name'], $blocks[$hidden->ulid]['birth_date']], 'Sem o nome, a data de nascimento também não viaja.');
        $this->assertNotNull($blocks->first(fn (array $block): bool => $block['display_name'] === 'Gonçalo Fictício')['birth_date'] ?? null);

        // Um ficheiro adulterado (a data sem o nome) e um elemento anulado como uma versão anterior o escrevia (sem o estado anterior).
        foreach ($json['timetable_activities'] as $index => $activity) {
            foreach ($activity['participants'] as $position => $participant) {
                if ($participant['student']['ulid'] === $hidden->ulid) {
                    $json['timetable_activities'][$index]['participants'][$position]['student']['birth_date'] = '2012-02-03';
                }
            }
        }
        foreach ($json['instruments'] as $index => $instrument) {
            if ($instrument['status'] === 'cancelled') {
                unset($json['instruments'][$index]['status_before_cancellation'], $json['instruments'][$index]['cancelled_at'], $json['instruments'][$index]['cancellation_reason']);
            }
        }

        $teacher->forceFill(['email' => 'anonimizada-'.Str::lower(Str::random(8)).'@exemplo.invalid'])->save();
        [$newAccount, $destination] = $this->emptyAccountWithTheSameEmail();
        $import = $this->upload($this->withJson($file, $json), $newAccount, $destination);
        $this->confirmRestore($import, $newAccount, $destination);

        $this->inTenant($destination, function () use ($hidden): void {
            $this->assertNull(Student::query()->where('pseudonym_code', $hidden->pseudonym_code)->sole()->identity, 'O aluno volta só com o pseudónimo.');
            $this->assertFalse(StudentIdentity::query()->get()->contains(fn (StudentIdentity $identity): bool => $identity->birth_date?->toDateString() === '2012-02-03'));
            $this->assertSame('in_correction', Instrument::query()->where('status', 'cancelled')->sole()->status_before_cancellation, 'Sem o estado anterior, a reversão leva a «em correção».');
        });
    }

    #[Test]
    public function a_personal_backup_restored_into_an_institution_never_adds_its_unused_subjects_to_the_school_catalogue(): void
    {
        [$teacher, $personal] = $this->personalAccount('Professora Fictícia da Escola');
        $this->subscribeOrganizationTo($personal, 'pro');
        $this->inTenant($personal, function () use ($teacher, $personal): void {
            $year = AcademicYear::create(['label' => '2026/2027', 'starts_on' => '2026-09-14', 'ends_on' => '2027-06-30', 'status' => 'active', 'country_code' => 'PT']);
            $used = Subject::create(['name' => 'Ciências Naturais', 'code' => 'CN']);
            Subject::create(['name' => 'Oficina de Escrita', 'code' => 'OE']);
            $history = Subject::create(['name' => 'História', 'code' => 'HIS']);
            $class = SchoolClass::create(['academic_year_id' => $year->id, 'subject_id' => $used->id, 'label' => '6.º A', 'grade_level' => '6.º', 'status' => 'active']);
            $class->teachers()->attach($teacher, ['role' => 'owner']);
            // Uma sequência noutra disciplina: a referência estável das sequências não pode fazer a disciplina da
            // turma passar por «sem uso» num ficheiro em que a turma só a traz pelo nome.
            (new LessonSequence)->forceFill(['organization_id' => $personal->id, 'user_id' => $teacher->id, 'subject_id' => $history->id, 'academic_year_id' => $year->id, 'grade_level' => '6', 'name' => 'Os Descobrimentos'])->save();
        });

        $file = $this->exportBackup($teacher, $personal);
        $json = $this->zipJson($file);
        $this->assertSame(['Ciências Naturais', 'História', 'Oficina de Escrita'], collect($json['subjects'])->pluck('name')->sort()->values()->all(), 'A cópia pessoal leva todas as disciplinas.');
        $school = $this->institution($teacher);
        $plan = function (array $json) use ($file, $teacher, $school): array {
            $import = $this->upload($this->withJson($file, $json), $teacher, $school);

            return $this->inTenant($school, fn (): array => app(BuildImportPlan::class)->build($import->canonical_snapshot ?? [], $school, $teacher, []));
        };
        $classification = fn (array $plan, string $domain, string $key, string $value): ?string => collect($plan['rows'][$domain])->firstWhere($key, $value)['classification'] ?? null;

        // 1. A cópia tal como sai: a disciplina sem uso não entra no catálogo da escola; as usadas, sim.
        $current = $plan($json);
        $this->assertSame('new', $classification($current, 'subjects', 'name', 'Ciências Naturais'));
        $this->assertSame('new', $classification($current, 'subjects', 'name', 'História'));
        $this->assertSame('unsupported', $classification($current, 'subjects', 'name', 'Oficina de Escrita'), 'A disciplina sem uso não entra no catálogo da escola.');
        $this->assertSame('new', $classification($current, 'classes', 'label', '6.º A'));

        // 2. Como a escreviam as cópias v62 anteriores a esta correção: as turmas sem `subject_ulid` (as sequências
        // com ela) e só as disciplinas usadas. A turma e a sua disciplina continuam a entrar.
        $older = $json;
        foreach ($older['classes'] as $index => $row) {
            unset($older['classes'][$index]['subject_ulid']);
        }
        $older['subjects'] = array_values(array_filter($older['subjects'], fn (array $row): bool => $row['name'] !== 'Oficina de Escrita'));
        $previous = $plan($older);
        $this->assertSame('new', $classification($previous, 'subjects', 'name', 'Ciências Naturais'));
        $this->assertSame('new', $classification($previous, 'classes', 'label', '6.º A'));

        // 3. Uma referência estável que o ficheiro não leva nunca se resolve pelo nome. Numa conta pessoal, onde
        // «Ciências Naturais» entra de qualquer forma, o recurso ao nome daria uma turma nova: tem de ficar recusada.
        $forged = $json;
        $forged['classes'][0]['subject_ulid'] = (string) Str::ulid();
        $otherTeacher = User::factory()->create();
        $personalDestination = $otherTeacher->personalOrganization();
        $this->subscribeOrganizationTo($personalDestination, 'pro');
        $forgedImport = $this->upload($this->withJson($file, $forged), $otherTeacher, $personalDestination);
        $personalPlan = $this->inTenant($personalDestination, fn (): array => app(BuildImportPlan::class)->build($forgedImport->canonical_snapshot ?? [], $personalDestination, $otherTeacher, []));
        $this->assertSame('new', $classification($personalPlan, 'subjects', 'name', 'Ciências Naturais'));
        $this->assertSame('invalid', $classification($personalPlan, 'classes', 'label', '6.º A'));
    }

    /** @return array<string, mixed> */
    private function zipJson(UploadedFile $file): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file->getPathname()));
        $json = json_decode((string) $zip->getFromName('backup-lapis.json'), true);
        $zip->close();

        return is_array($json) ? $json : [];
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function withJson(UploadedFile $file, array $json): UploadedFile
    {
        $copy = tempnam(sys_get_temp_dir(), 'lapis-recuperacao-').'.zip';
        copy($file->getPathname(), $copy);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copy));
        $zip->addFromString('backup-lapis.json', (string) json_encode($json));
        $zip->close();

        return new UploadedFile($copy, 'backup.zip', 'application/zip', null, true);
    }

    // ------------------------------------------------------------------ o trabalho de um ano

    private function buildTeacherWork(): void
    {
        // Ensino Superior: conta pessoal com a área concedida e as condições aceites (o mesmo percurso
        // HTTP da docente), unidade com três estudantes e o regime-modelo.
        $this->higherUnit(3);
        $this->heTeacher->forceFill(['email' => self::TEACHER_EMAIL, 'name' => 'Docente Fictícia'])->save();
        $this->subscribeOrganizationTo($this->heOrganization, 'pro');
        app(Entitlements::class)->flush();

        $this->higherEducationWork();
        $school = $this->schoolWork();
        $this->specialEducationWork($school);
    }

    private function higherEducationWork(): void
    {
        // Grelha de correção na primeira prova, com os valores lançados e confirmados.
        $grid = $this->grid(0, ['6.00', '8.00', '6.00']);
        $this->cells($grid, [0 => ['5.50', '7.00', '4.00'], 1 => ['2.00', 'blank', '3.00'], 2 => ['6.00', '8.00', 'na']])->assertSessionHasNoErrors();
        $this->confirm($grid)->assertSessionHasNoErrors();

        // A segunda prova, uma falta e a reposição, e a melhoria com justificação (corrigida).
        $this->secondExam('14.00', null, 0)->assertSessionHasNoErrors();
        $this->secondExam('7.00', null, 1)->assertSessionHasNoErrors();
        $this->secondExam(null, null, 2, 'absent')->assertSessionHasNoErrors();
        $this->secondExam('12.00', null, 2)->assertSessionHasNoErrors();
        $this->secondExam('14.00', ['value' => '0.50', 'justification' => 'Trabalho adicional fictício.'], 0)->assertSessionHasNoErrors();
        $this->secondExam('14.00', ['value' => '0.30', 'justification' => 'Justificação fictícia corrigida.'], 0)->assertSessionHasNoErrors();

        // Fecho coletivo das melhorias.
        $closing = $this->unitProps()['improvementClosing'];
        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/melhorias/concluir", [
            'operation' => (string) Str::ulid(), 'pending' => $closing['pending'], 'fingerprint' => $closing['fingerprint'],
        ])->assertSessionHasNoErrors();

        // Épocas de exame: normal e recurso, e a decisão da docente sobre qual conta.
        foreach ([['normal', '2027-01-20', '12.00'], ['appeal', '2027-02-05', '15.00']] as [$season, $date, $score]) {
            $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/exames", ['enrollment' => $this->heEnrollments[1]->ulid, 'season' => $season, 'taken_on' => $date, 'score' => $score, 'status' => 'recorded'])->assertSessionHasNoErrors();
        }

        $appeal = $this->inTenant($this->heOrganization, fn (): HigherEducationExamAttempt => HigherEducationExamAttempt::query()->where('season', 'appeal')->sole());
        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/exames/decisao", [
            'enrollment' => $this->heEnrollments[1]->ulid, 'attempt' => $appeal->ulid, 'reason' => 'Conta a época de recurso.',
            'revision' => DB::table('higher_education_score_events')->where('subject', 'exam_decision')->where('enrollment_id', $this->heEnrollments[1]->id)->max('id'),
        ])->assertSessionHasNoErrors();
    }

    /**
     * Só a segunda prova (a primeira veio da grelha) e, se indicada, a melhoria.
     *
     * @param  array{value: string|null, justification: string|null}|null  $improvement
     */
    private function secondExam(?string $score, ?array $improvement, int $student, string $status = 'recorded'): TestResponse
    {
        $enrollment = $this->heEnrollments[$student]->ulid;

        return $this->heAct()->put("/superior/unidades/{$this->heClass->ulid}/classificacoes", [
            'scores' => [[
                'enrollment' => $enrollment, 'component' => $this->heComponents[1]->ulid, 'score' => $score, 'status' => $status,
                'portfolio_points' => null, 'revision' => $this->heRevision($student, 'component_id', $this->heComponents[1]->id),
            ]],
            'improvements' => $improvement === null ? [] : [['enrollment' => $enrollment, 'revision' => $this->heRevision($student, 'subject', 'improvement'), ...$improvement]],
        ]);
    }

    /**
     * A escola: o ano 2026/2027 com três períodos, o perfil de Matemática com duas versões, o 7.º A
     * com seis alunos e tudo o que a professora regista ao longo do ano.
     */
    private function schoolWork(): SchoolClass
    {
        $teacher = $this->heTeacher;
        $organization = $this->heOrganization;

        return $this->inTenant($organization, function () use ($teacher, $organization): SchoolClass {
            $year = AcademicYear::create(['label' => '2026/2027', 'starts_on' => '2026-09-14', 'ends_on' => '2027-06-30', 'status' => 'active', 'country_code' => 'PT']);
            $periods = collect([
                ['1.º Período', 1, '2026-09-14', '2026-12-18', 'open'],
                ['2.º Período', 2, '2027-01-04', '2027-03-26', 'open'],
                ['3.º Período', 3, '2027-04-12', '2027-06-30', 'draft'],
            ])->map(fn (array $row): AcademicPeriod => $year->periods()->create(['label' => $row[0], 'kind' => 'trimester', 'sequence' => $row[1], 'starts_on' => $row[2], 'ends_on' => $row[3], 'status' => $row[4]]));
            $subject = Subject::create(['name' => 'Matemática', 'code' => 'MAT7']);
            // Uma disciplina criada para o ano seguinte, ainda sem turma nem perfil, e uma antiga com o MESMO nome da
            // que está em uso (o nome não é único): o restauro não pode passar o trabalho para a que está vazia.
            Subject::create(['name' => 'Estudo Acompanhado', 'code' => 'EA']);
            Subject::create(['name' => 'Matemática', 'code' => 'MAT-ANTIGA']);
            $scale = Scale::where('name', 'Escala 1 a 5')->firstOrFail();

            // Perfil: a versão 1 ativa-se; a professora muda as ponderações (versão 2) e ativa-a.
            $profile = app(ProfileBuilder::class)->create(
                ['academic_year_id' => $year->id, 'subject_id' => $subject->id, 'name' => 'Matemática – 7.º ano', 'description' => 'Critérios de avaliação fictícios.'],
                $scale->id,
                [['name' => 'Conhecimentos', 'weight' => 50], ['name' => 'Raciocínio', 'weight' => 30], ['name' => 'Comunicação', 'weight' => 20]],
                ['7.º'],
            );
            app(ActivateProfileVersion::class)->activate($profile->draftVersion(), $teacher);
            $profile = app(ProfileBuilder::class)->update(
                $profile->refresh(),
                ['academic_year_id' => $year->id, 'subject_id' => $subject->id, 'name' => 'Matemática – 7.º ano', 'description' => 'Critérios de avaliação fictícios.'],
                $scale->id,
                [['name' => 'Conhecimentos', 'weight' => 45], ['name' => 'Raciocínio', 'weight' => 35], ['name' => 'Comunicação', 'weight' => 20]],
                ['7.º'],
                'Ponderações aprovadas em departamento.',
            );
            $draft = $profile->draftVersion();
            foreach ($periods as $period) {
                $draft->periods()->create(['academic_period_id' => $period->id, 'contributes_to_accumulated' => true]);
            }
            $version = app(ActivateProfileVersion::class)->activate($draft, $teacher);
            $domains = Domain::query()->whereIn('name', ['Conhecimentos', 'Raciocínio', 'Comunicação'])->get()->keyBy('name');

            $class = SchoolClass::create(['academic_year_id' => $year->id, 'subject_id' => $subject->id, 'label' => '7.º A', 'grade_level' => '7.º', 'status' => 'active', 'assessment_profile_version_id' => $version->id]);
            $class->teachers()->attach($teacher, ['role' => 'owner']);

            $roster = [
                ['name' => 'Ana Fictícia', 'class_number' => 1, 'enrolled_on' => '2026-09-14', 'birth_date' => '2014-03-14'],
                ['name' => 'Bruno Fictício', 'class_number' => 2, 'enrolled_on' => '2026-09-14'],
                ['name' => 'Carla Fictícia', 'class_number' => 3, 'enrolled_on' => '2026-09-14'],
                ['name' => 'Diogo Fictício', 'class_number' => 4, 'enrolled_on' => '2026-09-14'],
                ['name' => 'Eva Fictícia', 'class_number' => 5, 'enrolled_on' => '2026-09-14'],
                // Entra depois do primeiro teste (§11.4): os elementos anteriores não lhe contam como zero.
                ['name' => 'Filipe Fictício', 'class_number' => 6, 'enrolled_on' => '2026-11-03'],
            ];
            $enrollments = collect($roster)->mapWithKeys(fn (array $row): array => [explode(' ', $row['name'])[0] => app(StudentEnrollmentService::class)->enrollNew($class, $row)]);

            $test = InstrumentType::where('code', 'TEST')->firstOrFail();
            $work = InstrumentType::where('code', 'WRITTEN_WORK')->firstOrFail();
            $oral = InstrumentType::where('code', 'ORAL')->firstOrFail();
            $worksheet = InstrumentType::where('code', 'WORKSHEET')->firstOrFail();

            // 1.º período: um teste com três questões (uma repartida por dois domínios) e um trabalho escrito.
            $firstTest = app(InstrumentBuilder::class)->create($class, [
                'academic_period_id' => $periods[0]->id, 'instrument_type_id' => $test->id, 'title' => 'Teste de números racionais',
                'applied_on' => '2026-10-20', 'status' => 'in_correction', 'counts_toward_classification' => true, 'purpose' => 'summative', 'total_points' => 100,
            ], [
                ['code' => 'Q1', 'label' => 'Operações com frações', 'points_possible' => 40, 'domains' => [['domain_id' => $domains['Conhecimentos']->id, 'allocation_percent' => 100]]],
                ['code' => 'Q2', 'label' => 'Problema', 'points_possible' => 40, 'domains' => [['domain_id' => $domains['Conhecimentos']->id, 'allocation_percent' => 50], ['domain_id' => $domains['Raciocínio']->id, 'allocation_percent' => 50]]],
                ['code' => 'Q3', 'label' => 'Justificação', 'points_possible' => 20, 'domains' => [['domain_id' => $domains['Comunicação']->id, 'allocation_percent' => 100]]],
            ]);
            $this->score($firstTest, $enrollments, $teacher, [
                'Ana' => ['Q1' => 34, 'Q2' => 31.5, 'Q3' => 16],
                'Bruno' => ['Q1' => 22, 'Q2' => 18, 'Q3' => 9],
                'Carla' => ['Q1' => 28, 'Q2' => 25, 'Q3' => 12],
                'Diogo' => ['Q1' => ResultState::Absent, 'Q2' => ResultState::Absent, 'Q3' => ResultState::Absent],
                // «Não aplicável» não entra no denominador (§13.3).
                'Eva' => ['Q1' => 30, 'Q2' => 27, 'Q3' => ResultState::NotApplicable],
            ]);

            $firstWork = app(InstrumentBuilder::class)->create($class, [
                'academic_period_id' => $periods[0]->id, 'instrument_type_id' => $work->id, 'title' => 'Trabalho de pesquisa',
                'applied_on' => '2026-11-25', 'status' => 'in_correction', 'counts_toward_classification' => true, 'purpose' => 'summative', 'total_points' => 20,
            ], [
                ['code' => 'T1', 'label' => 'Conteúdo', 'points_possible' => 12, 'domains' => [['domain_id' => $domains['Raciocínio']->id, 'allocation_percent' => 100]]],
                ['code' => 'T2', 'label' => 'Apresentação escrita', 'points_possible' => 8, 'domains' => [['domain_id' => $domains['Comunicação']->id, 'allocation_percent' => 100]]],
            ]);
            $this->score($firstWork, $enrollments, $teacher, [
                'Ana' => ['T1' => 11, 'T2' => 7], 'Bruno' => ['T1' => 7, 'T2' => 5], 'Carla' => ['T1' => 9, 'T2' => 6],
                'Diogo' => ['T1' => 8, 'T2' => 6], 'Eva' => ['T1' => 10, 'T2' => 7], 'Filipe' => ['T1' => 6, 'T2' => 5],
            ]);

            // Notas internas no teste e um mini-teste anulado (com o motivo).
            $firstTest->forceFill(['internal_notes' => 'Versão B para os alunos com adaptação.'])->save();
            $cancelled = app(InstrumentBuilder::class)->create($class, [
                'academic_period_id' => $periods[1]->id, 'instrument_type_id' => $worksheet->id, 'title' => 'Mini-teste anulado',
                'applied_on' => '2027-01-20', 'status' => 'completed', 'counts_toward_classification' => true, 'purpose' => 'summative', 'total_points' => 10,
            ], [
                ['code' => 'M1', 'label' => 'Cálculo', 'points_possible' => 10, 'domains' => [['domain_id' => $domains['Conhecimentos']->id, 'allocation_percent' => 100]]],
            ]);
            $cancelled->forceFill([
                'status_before_cancellation' => 'completed', 'status' => 'cancelled', 'cancelled_at' => '2027-01-21 09:00:00',
                'cancelled_by' => $teacher->id, 'cancellation_reason' => 'Enunciado com uma gralha.',
            ])->save();

            // Outra «Matemática», também em uso (8.º ano), com a sua turma: as duas homónimas em uso não se trocam.
            $otherMaths = Subject::create(['name' => 'Matemática', 'code' => 'MAT8']);
            $eighth = SchoolClass::create(['academic_year_id' => $year->id, 'subject_id' => $otherMaths->id, 'label' => '8.º C', 'grade_level' => '8.º', 'status' => 'active']);
            $eighth->teachers()->attach($teacher, ['role' => 'owner', 'identity_tone' => 'rose']);
            app(StudentEnrollmentService::class)->enrollNew($eighth, ['name' => 'Kevin Fictício', 'class_number' => 1, 'enrolled_on' => '2026-09-14']);

            // Uma turma do ano anterior já arquivada.
            $archived = SchoolClass::create(['academic_year_id' => $year->id, 'subject_id' => $subject->id, 'label' => '7.º B (projeto)', 'grade_level' => '7.º', 'status' => 'archived']);
            $archived->forceFill(['archived_at' => '2026-12-20 17:00:00'])->save();
            $archived->teachers()->attach($teacher, ['role' => 'owner']);
            app(StudentEnrollmentService::class)->enrollNew($archived, ['name' => 'Joana Fictícia', 'class_number' => 1, 'enrolled_on' => '2026-09-14']);

            // Uma ficha formativa que não conta para a classificação.
            $formative = app(InstrumentBuilder::class)->create($class, [
                'academic_period_id' => $periods[0]->id, 'instrument_type_id' => $worksheet->id, 'title' => 'Ficha formativa',
                'applied_on' => '2026-12-02', 'status' => 'in_correction', 'counts_toward_classification' => false, 'purpose' => 'formative', 'total_points' => 10,
            ], [
                ['code' => 'F1', 'label' => 'Exercícios', 'points_possible' => 10, 'domains' => [['domain_id' => $domains['Conhecimentos']->id, 'allocation_percent' => 100]]],
            ]);
            $this->score($formative, $enrollments, $teacher, ['Ana' => ['F1' => 9], 'Bruno' => ['F1' => 4], 'Filipe' => ['F1' => 6]]);

            // 2.º período: uma apresentação oral.
            $oralPresentation = app(InstrumentBuilder::class)->create($class, [
                'academic_period_id' => $periods[1]->id, 'instrument_type_id' => $oral->id, 'title' => 'Apresentação oral de um problema',
                'applied_on' => '2027-02-10', 'status' => 'in_correction', 'counts_toward_classification' => true, 'purpose' => 'summative', 'total_points' => 20,
            ], [
                ['code' => 'O1', 'label' => 'Resolução', 'points_possible' => 10, 'domains' => [['domain_id' => $domains['Raciocínio']->id, 'allocation_percent' => 100]]],
                ['code' => 'O2', 'label' => 'Comunicação oral', 'points_possible' => 10, 'domains' => [['domain_id' => $domains['Comunicação']->id, 'allocation_percent' => 100]]],
            ]);
            $this->score($oralPresentation, $enrollments, $teacher, [
                'Ana' => ['O1' => 9, 'O2' => 8.5], 'Bruno' => ['O1' => 6, 'O2' => 7], 'Diogo' => ['O1' => 7, 'O2' => 6],
                'Eva' => ['O1' => 8, 'O2' => 9], 'Filipe' => ['O1' => 5, 'O2' => 6],
            ]);

            // A Carla não frequenta Matemática desde 01/11 (PLNM) e tem um resultado externo.
            (new SubjectParticipation)->forceFill([
                'organization_id' => $organization->id, 'enrollment_id' => $enrollments['Carla']->id, 'state' => 'not_attending', 'reason' => 'alternative_subject',
                'reason_detail' => 'PLNM', 'note' => 'Frequenta PLNM no mesmo horário.', 'effective_from' => '2026-11-01', 'effective_until' => null,
            ])->save();
            (new ExternalSubjectResult)->forceFill([
                'organization_id' => $organization->id, 'enrollment_id' => $enrollments['Carla']->id,
                'period_id' => ProfileVersionPeriod::query()->where('assessment_profile_version_id', $version->id)->where('academic_period_id', $periods[0]->id)->value('id'),
                'origin' => 'PLNM', 'scale_level_id' => null, 'level_code' => 'A2', 'numeric_value' => '3.500', 'recorded_on' => '2026-12-15', 'note' => 'Informação da docente de PLNM.',
            ])->save();

            // O Bruno: a professora decide «Raciocínio» em 3 no 1.º período (a proposta seria outra).
            (new DomainAppreciationDecision)->forceFill([
                'organization_id' => $organization->id, 'enrollment_id' => $enrollments['Bruno']->id, 'academic_period_id' => $periods[0]->id,
                'scope' => ClassificationScope::Period->value, 'domain_id' => $domains['Raciocínio']->id,
                'scale_level_id' => $version->scale->levels()->where('code', '3')->value('id'), 'decided_by' => $teacher->id,
            ])->save();

            // Classificações do 1.º período: publicadas, a da Ana retificada duas vezes (3 → 4 → 5).
            $this->publishedChain($enrollments['Ana'], $periods[0], $version, $teacher, [
                ['level' => '3'],
                ['level' => '4', 'reason' => RectificationReason::EntryError, 'note' => null, 'at' => '2026-12-19 10:30:00'],
                ['level' => '5', 'reason' => RectificationReason::Other, 'note' => 'Reapreciação em conselho de turma.', 'at' => '2026-12-21 16:45:00'],
            ]);
            foreach (['Bruno' => '3', 'Diogo' => '3', 'Eva' => '4', 'Filipe' => '3'] as $name => $level) {
                $this->publishedChain($enrollments[$name], $periods[0], $version, $teacher, [['level' => $level]]);
            }

            // Intercalar de novembro, momento do final do período consolidado e uma Pauta antiga guardada.
            app(CaptureInterimAssessment::class)->capture($class->fresh(), $periods[0], Carbon::parse('2026-11-16'), $teacher, ['name' => 'Avaliação intercalar de novembro']);
            app(ConsolidateAssessmentMoment::class)->captureAndConsolidate(
                $class->fresh(), $periods[0], ClassificationScope::Period, '1.º Período — final', Carbon::parse('2026-12-18'),
                $teacher, SheetMomentKind::Final, AssessmentMomentOrigin::EvaluationSheet,
            );

            // Autoavaliação do 1.º período (modelo com uma questão global e uma por domínio).
            $level4 = $version->scale->levels()->where('code', '4')->firstOrFail();
            $template = SelfAssessmentTemplate::create(['assessment_profile_version_id' => $version->id, 'class_id' => $class->id, 'name' => 'Balanço do 1.º período', 'is_active' => true]);
            $global = SelfAssessmentQuestion::create(['self_assessment_template_id' => $template->id, 'role' => SelfAssessmentQuestionRole::Global, 'prompt' => 'Como avalias o teu trabalho?', 'answer_kind' => 'scale', 'scale_id' => $scale->id, 'sequence' => 1]);
            $byDomain = SelfAssessmentQuestion::create(['self_assessment_template_id' => $template->id, 'domain_id' => $domains['Raciocínio']->id, 'prompt' => 'E no raciocínio?', 'answer_kind' => 'scale', 'scale_id' => $scale->id, 'sequence' => 2]);
            foreach (['Ana' => SelfAssessmentFilledBy::Student, 'Eva' => SelfAssessmentFilledBy::TeacherInterview] as $name => $filledBy) {
                $selfAssessment = SelfAssessment::create([
                    'enrollment_id' => $enrollments[$name]->id, 'academic_period_id' => $periods[0]->id, 'self_assessment_template_id' => $template->id,
                    'status' => SelfAssessmentStatus::Submitted, 'filled_by' => $filledBy, 'reflection' => "Reflexão fictícia de {$name}.", 'submitted_at' => '2026-12-10 10:00:00',
                ]);
                foreach ([$global, $byDomain] as $question) {
                    SelfAssessmentResponse::create(['self_assessment_id' => $selfAssessment->id, 'self_assessment_question_id' => $question->id, 'scale_level_id' => $level4->id]);
                }
            }

            // Registos (um com a escala própria de observação rápida), uma estratégia com a sua revisão.
            $quickScale = Scale::factory()->create(['organization_id' => $organization->id, 'name' => 'Observação rápida', 'kind' => 'level', 'min_value' => 1, 'max_value' => 2]);
            $quickScale->levels()->create(['code' => 'A', 'label' => 'Ainda não', 'sequence' => 1, 'normalized_value' => 0, 'is_negative' => true]);
            $progressed = $quickScale->levels()->create(['code' => 'P', 'label' => 'Progrediu', 'sequence' => 2, 'normalized_value' => 100, 'is_negative' => false]);
            foreach (['Ana' => 'Resolve problemas com autonomia.', 'Bruno' => 'Precisa de apoio na interpretação dos enunciados.'] as $name => $description) {
                EvidenceRecord::create([
                    'class_id' => $class->id, 'enrollment_id' => $enrollments[$name]->id, 'academic_period_id' => $periods[0]->id, 'domain_id' => $domains['Raciocínio']->id,
                    'quick_rating_scale_level_id' => $name === 'Ana' ? $progressed->id : null,
                    'occurred_at' => '2026-10-21 09:00:00', 'kind' => EvidenceKind::Note, 'description' => $description, 'created_by' => $teacher->id,
                ]);
            }

            // Observações sobre um elemento: uma da turma e um comentário sobre um aluno.
            (new ResultsAnalysisNote)->forceFill(['organization_id' => $organization->id, 'context_kind' => 'instrument', 'instrument_id' => $firstTest->id, 'body' => 'A questão 2 foi a mais difícil para a turma.', 'created_by' => $teacher->id, 'updated_by' => $teacher->id])->save();
            (new InstrumentStudentComment)->forceFill(['organization_id' => $organization->id, 'instrument_id' => $firstTest->id, 'enrollment_id' => $enrollments['Bruno']->id, 'body' => 'Rever a interpretação do enunciado.', 'created_by' => $teacher->id, 'updated_by' => $teacher->id])->save();

            // Caderno da turma, grupos de trabalho, caderneta do aluno e perfil pedagógico.
            (new ClassNotebookEntry)->forceFill(['organization_id' => $organization->id, 'class_id' => $class->id, 'author_id' => $teacher->id, 'title' => 'Reunião com a diretora de turma', 'body' => 'Combinámos reforçar o trabalho de pares.', 'is_pinned' => true])->save();
            $group = (new ClassGroup)->forceFill(['organization_id' => $organization->id, 'class_id' => $class->id, 'label' => 'Grupo A', 'position' => 1]);
            $group->save();
            foreach (['Ana', 'Eva'] as $name) {
                (new ClassGroupMembership)->forceFill(['organization_id' => $organization->id, 'class_group_id' => $group->id, 'enrollment_id' => $enrollments[$name]->id, 'effective_from' => '2026-10-01'])->save();
            }
            (new StudentNotebookEntry)->forceFill([
                'organization_id' => $organization->id, 'student_id' => $enrollments['Diogo']->student_id, 'author_id' => $teacher->id, 'kind' => 'observed_progress',
                'body' => 'Mais confiante a apresentar oralmente.', 'occurred_on' => '2027-02-10', 'context' => 'class', 'class_id' => $class->id, 'scope' => 'private',
            ])->save();
            (new StudentPedagogicalProfile)->forceFill([
                'organization_id' => $organization->id, 'student_id' => $enrollments['Eva']->student_id, 'interests' => 'Astronomia.', 'interests_updated_by' => $teacher->id,
                'interests_updated_at' => '2026-10-03 10:00:00', 'strengths' => 'Organização do caderno.', 'strengths_updated_by' => $teacher->id, 'strengths_updated_at' => '2026-10-03 10:00:00', 'created_by' => $teacher->id,
            ])->save();
            $strategy = Intervention::create([
                'class_id' => $class->id, 'enrollment_id' => $enrollments['Bruno']->id, 'academic_period_id' => $periods[0]->id, 'domain_id' => $domains['Raciocínio']->id,
                'target_type' => InterventionTargetType::Student, 'domain_relation' => InterventionDomainRelation::Specific, 'title' => 'Treino orientado',
                'description' => 'Resolver dois problemas por semana com guião.', 'description_source' => InterventionDescriptionSource::Manual,
                'status' => InterventionStatus::InProgress, 'started_on' => '2026-10-22', 'include_in_report' => true, 'available_for_reports' => true, 'created_by' => $teacher->id,
                'intervention_type_label' => 'Tutoria entre pares', 'purpose' => 'recovery', 'frequency' => 'Duas vezes por semana',
                'tracking_indicator' => 'Problemas resolvidos sem ajuda', 'origin' => 'manual',
            ]);
            $strategy->participants()->attach($enrollments['Bruno']->id);
            InterventionReview::create(['intervention_id' => $strategy->id, 'reviewed_on' => '2026-11-30', 'effectiveness' => InterventionEffectiveness::Effective, 'notes' => 'Mais autonomia.', 'reviewed_by' => $teacher->id]);

            // Caracterizações (aluno, com uma medida de origem, e turma).
            $characterisation = (new EnrollmentCharacterisation)->forceFill([
                'organization_id' => $organization->id, 'enrollment_id' => $enrollments['Ana']->id,
                'summary' => 'Aluna atenta, gosta de desafios.', 'strengths' => 'Cálculo mental; persistência.', 'interests' => 'Xadrez e música.',
                'needs' => 'Mais tempo nas fichas longas.', 'barriers' => 'Ansiedade em testes.', 'participation' => 'Participa quando solicitada.',
                'updated_by' => $teacher->id, 'last_updated_at' => '2026-10-02 09:30:00',
            ]);
            $characterisation->save();
            (new EnrollmentCharacterisationSourceMeasure)->forceFill([
                'organization_id' => $organization->id, 'enrollment_characterisation_id' => $characterisation->id,
                'support_measure_level' => 'universal', 'support_measure_code' => 'pedagogical_differentiation',
                'raw_token' => 'DP', 'legal_framework_code' => 'pt-inclusive-education-2018', 'unresolved_annotations' => null, 'confirmed_by' => $teacher->id, 'confirmed_at' => '2026-10-02 09:31:00',
            ])->save();
            (new ClassCharacterisation)->forceFill([
                'organization_id' => $organization->id, 'class_id' => $class->id,
                'summary' => 'Turma participativa, com ritmos de trabalho diferentes.', 'updated_by' => $teacher->id, 'last_updated_at' => '2026-09-25 18:00:00',
            ])->save();

            // Relatórios: um finalizado (com o documento) e um individual em rascunho.
            Report::factory()->recycle($organization)->finalized()->create([
                'class_id' => $class->id, 'academic_year_id' => $year->id, 'academic_period_id' => $periods[0]->id,
                'title' => 'Relatório do 1.º período', 'scope_label' => $periods[0]->label, 'finalized_by' => $teacher->id, 'created_by' => $teacher->id,
            ]);
            Report::factory()->recycle($organization)->student()->create([
                'class_id' => $class->id, 'enrollment_id' => $enrollments['Bruno']->id, 'academic_year_id' => $year->id, 'academic_period_id' => $periods[1]->id,
                'title' => 'Relatório individual do Bruno', 'scope_label' => $periods[1]->label, 'created_by' => $teacher->id,
                'teacher_input' => ['notes' => 'Rascunho por terminar.'],
            ]);

            // Descritores pessoais (P8): um partilhável e um arquivado.
            foreach ([['descriptor_consolidated', 'Resolve problemas de proporcionalidade', true, false], ['descriptor_guidance', 'Rever as frações equivalentes', false, true]] as [$kind, $label, $shared, $archived]) {
                (new ReportLibraryEntry)->forceFill([
                    'organization_id' => $organization->id, 'user_id' => $teacher->id, 'created_by' => $teacher->id, 'kind' => $kind, 'label' => $label,
                    'active' => true, 'shared_at' => $shared ? '2026-10-05 10:00:00' : null, 'archived_at' => $archived ? '2026-11-05 10:00:00' : null,
                ])->save();
            }

            // Aprendizagens com identidade (esquema 63): uma com outra designação e tema, uma arquivada, e as
            // associações de uma questão (uma delas desassociada, para a história).
            $theme = (new ReportLibraryEntry)->forceFill([
                'organization_id' => $organization->id, 'user_id' => $teacher->id, 'created_by' => $teacher->id, 'kind' => 'learning_content',
                'label' => 'Números racionais', 'subject_id' => $subject->id, 'grade_level' => '7', 'active' => true,
            ]);
            $theme->save();
            $fractions = (new ReportLibraryEntry)->forceFill([
                'organization_id' => $organization->id, 'user_id' => $teacher->id, 'created_by' => $teacher->id, 'kind' => 'learning_content',
                'label' => 'Operações com frações', 'body' => 'Adiciona e subtrai frações.', 'subject_id' => $subject->id, 'grade_level' => '7',
                'parent_id' => $theme->id, 'active' => true,
            ]);
            $fractions->save();
            (new ReportLibraryEntry)->forceFill([
                'organization_id' => $organization->id, 'user_id' => $teacher->id, 'created_by' => $teacher->id, 'kind' => 'learning_competence',
                'label' => 'Comunicação matemática', 'active' => true, 'archived_at' => '2026-11-05 10:00:00',
            ])->save();
            (new LibraryEntryAlias)->forceFill(['organization_id' => $organization->id, 'entry_id' => $fractions->id, 'text' => 'frações', 'created_by' => $teacher->id])->save();
            $question = $firstTest->items()->where('code', 'Q1')->firstOrFail();
            foreach ([[$fractions, null], [$theme, '2026-10-25 10:00:00']] as [$learning, $removedAt]) {
                (new LearningLink)->forceFill([
                    'organization_id' => $organization->id, 'instrument_id' => $firstTest->id, 'instrument_item_id' => $question->id, 'entry_id' => $learning->id,
                    'entry_label_snapshot' => $learning->label, 'entry_revision' => 1, 'origin' => 'teacher', 'created_by' => $teacher->id,
                    'removed_at' => $removedAt, 'removed_by' => $removedAt === null ? null : $teacher->id,
                ])->save();
            }

            // Calendário, exceções do ano, sequência de aulas, marca «são alunos diferentes».
            $event = (new CalendarEvent)->forceFill([
                'organization_id' => $organization->id, 'user_id' => $teacher->id, 'type' => 'field_trip', 'title' => 'Visita ao museu de ciência',
                'starts_on' => '2026-11-12', 'ends_on' => '2026-11-12', 'starts_at' => '09:00', 'ends_at' => '16:30', 'description' => 'Levar autorização assinada.',
            ]);
            $event->save();
            $event->schoolClasses()->sync([$class->id]);
            foreach ([['holiday', 'Imaculada Conceição', '2026-12-08', '2026-12-08', null], ['school_break', 'Interrupção do Natal', '2026-12-19', '2027-01-03', 'Calendário escolar.']] as [$type, $title, $from, $to, $note]) {
                (new AcademicCalendarException)->forceFill([
                    'organization_id' => $organization->id, 'academic_year_id' => $year->id, 'type' => $type, 'title' => $title, 'starts_on' => $from, 'ends_on' => $to, 'note' => $note, 'source' => 'manual',
                ])->save();
            }
            $sequence = (new LessonSequence)->forceFill(['organization_id' => $organization->id, 'user_id' => $teacher->id, 'subject_id' => $subject->id, 'academic_year_id' => $year->id, 'grade_level' => '7', 'name' => 'Números racionais']);
            $sequence->save();
            foreach ([['Frações equivalentes.', 'Rever o 6.º ano.'], ['Operações com frações.', null]] as $index => [$summary, $notes]) {
                (new LessonSequenceItem)->forceFill([
                    'organization_id' => $organization->id, 'lesson_sequence_id' => $sequence->id, 'position' => $index + 1,
                    'summary' => $summary, 'private_notes' => $notes, 'resources' => 'Manual, p. '.(40 + $index), 'homework' => null,
                ])->save();
            }
            [$low, $high] = StudentDistinction::orderedPair((int) $enrollments['Ana']->student_id, (int) $enrollments['Eva']->student_id);
            (new StudentDistinction)->forceFill(['organization_id' => $organization->id, 'student_low_id' => $low, 'student_high_id' => $high, 'created_by' => $teacher->id])->save();

            return $class->fresh();
        });
    }

    /**
     * Educação Especial: a Ana é acompanhada pela professora (com uma medida ancorada e a sua revisão,
     * uma medida e uma adaptação na turma, um objetivo individual com observação e revisão) e frequenta
     * um apoio com um aluno sem turma; o diário tem uma sessão dada e uma não realizada e reagendada.
     */
    private function specialEducationWork(SchoolClass $class): void
    {
        $teacher = $this->heTeacher;
        $organization = $this->heOrganization;
        $ana = $this->inTenant($organization, fn (): Student => Enrollment::query()->where('class_id', $class->id)->where('class_number', 1)->firstOrFail()->student);
        $alone = $this->unenrolled($organization, 'Gonçalo Fictício', ['birth_date' => '2013-05-02']);

        $accompaniment = $this->accompany($organization, $ana, $teacher, $teacher, ['purpose' => 'Apoio à aprendizagem da matemática.', 'shared_note' => 'Nota partilhada fictícia.']);
        $this->accompany($organization, $alone, $teacher, $teacher);
        $anchored = $this->anchoredMeasure($organization, $accompaniment, ['title' => 'Tutoria semanal']);
        $this->measureReview($organization, $anchored, $teacher);
        $this->measureFor($organization, $class, $ana, $teacher, ['title' => 'Apoio tutorial na turma']);
        $this->adaptationFor($organization, $class, $ana, $teacher);

        $goal = $this->goalOn($organization, $accompaniment, $teacher, ['description' => 'Ler e interpretar enunciados com autonomia.']);
        $this->observationOn($organization, $goal, $teacher, ['note' => 'Já lê sozinha os enunciados curtos.']);
        $this->reviewOn($organization, $goal, $teacher);

        $support = $this->support($teacher, $organization, ['location' => 'Sala 12', 'title' => 'Apoio de matemática']);
        $this->join($organization, $support, $ana);
        $this->join($organization, $support, $alone, '2026-10-01', '2026-12-18');
        $this->saveSession($teacher, $organization, $support, '2026-10-13', 'done', [
            'summary' => 'Frações com material manipulável.', 'next_steps' => 'Passar para a reta numérica.', 'duration_minutes' => 45,
            'participants' => [
                ['student' => $ana->ulid, 'observation' => 'Concentrada e participativa.', 'share' => true],
                ['student' => $alone->ulid, 'presence' => 'partial'],
            ],
        ])->assertSessionHasNoErrors();
        $this->saveSession($teacher, $organization, $support, '2026-10-06', 'not_held', [
            'not_held_reason' => 'teacher_absent',
            'reschedule' => ['date' => '2026-10-07', 'starts_at' => '14:00', 'ends_at' => '14:45'],
        ])->assertSessionHasNoErrors();
    }

    /**
     * @param  Collection<string, Enrollment>  $enrollments
     * @param  array<string, array<string, int|float|ResultState>>  $marks
     */
    private function score(Instrument $instrument, Collection $enrollments, User $teacher, array $marks): void
    {
        $items = $instrument->items()->get()->keyBy('code');
        $cells = [];

        foreach ($marks as $name => $byItem) {
            foreach ($byItem as $code => $mark) {
                $cells[] = $mark instanceof ResultState
                    ? ['enrollment_id' => $enrollments[$name]->id, 'instrument_item_id' => $items[$code]->id, 'result_state' => $mark->value, 'state_reason' => $mark === ResultState::Absent ? 'Faltou.' : null]
                    : ['enrollment_id' => $enrollments[$name]->id, 'instrument_item_id' => $items[$code]->id, 'result_state' => ResultState::Assessed->value, 'points_earned' => $mark];
            }
        }

        app(RecordScores::class)->save($instrument, $cells, $teacher);
        // A correção fica concluída, como a professora a deixa.
        $instrument->forceFill(['status' => 'completed', 'completed_at' => '2026-12-17 18:00:00', 'completed_by' => $teacher->id])->save();
    }

    /**
     * Uma cadeia de decisões publicadas, pela ordem que `RectifyClassification` segue (a única que o MySQL aceita).
     *
     * @param  list<array{level: string, reason?: RectificationReason, note?: string|null, at?: string}>  $steps
     */
    private function publishedChain(Enrollment $enrollment, AcademicPeriod $period, AssessmentProfileVersion $version, User $author, array $steps): void
    {
        $previous = null;
        $proposed = $version->scale->levels()->where('code', '4')->firstOrFail();

        foreach ($steps as $step) {
            $level = $version->scale->levels()->where('code', $step['level'])->firstOrFail();
            $differs = $level->id !== $proposed->id;
            $at = $step['at'] ?? '2026-12-18 12:00:00';

            if ($previous !== null) {
                $previous->forceFill(['status' => ClassificationStatus::Superseded, 'superseded_by_id' => $previous->getKey(), 'lock_version' => $previous->lock_version + 1])->save();
            }

            $row = (new Classification)->forceFill([
                'enrollment_id' => $enrollment->id, 'academic_period_id' => $period->id, 'scope' => ClassificationScope::Period,
                'assessment_profile_version_id' => $version->id, 'status' => ClassificationStatus::Published,
                'proposed_normalized_value' => 70, 'proposed_value' => 4, 'proposed_scale_level_id' => $proposed->id,
                'final_value' => (int) $step['level'], 'final_scale_level_id' => $level->id,
                'override_reason' => $differs ? ($step['note'] ?? 'Decisão do professor.') : null,
                'overridden_by' => $differs ? $author->id : null, 'overridden_at' => $differs ? $at : null,
                'confirmed_by' => $author->id, 'confirmed_at' => $at, 'published_at' => $at,
                'rectifies_id' => $previous?->getKey(), 'rectification_reason' => $step['reason'] ?? null, 'rectification_note' => $step['note'] ?? null,
                'rectified_by' => $previous === null ? null : $author->id, 'rectified_at' => $previous === null ? null : $at,
            ]);
            $row->save();

            if ($previous !== null) {
                $previous->forceFill(['superseded_by_id' => $row->getKey()])->save();
            }

            $previous = $row;
        }
    }

    // ------------------------------------------------------------------ a conta nova e o restauro

    /** @return array{User, Organization} */
    private function emptyAccountWithTheSameEmail(): array
    {
        $account = User::factory()->create(['name' => 'Docente Fictícia', 'email' => $this->teacherEmail]);
        $organization = $account->personalOrganization();

        // O mesmo que a conta antiga tinha: o Pro, a Educação Especial e o Ensino Superior (com as condições aceites).
        $this->subscribeOrganizationTo($organization, 'pro');
        $this->grantAccompaniment($organization);
        $account->forceFill(['is_platform_admin' => true])->save();
        app(GrantCapabilitiesDirectly::class)->handle($organization, $account, ['higher_education'], 90, 'Piloto fictício');
        $account->forceFill(['is_platform_admin' => false])->save();
        app(Entitlements::class)->flush();
        app(AcceptHigherEducationConditions::class)->handle($organization, $account, Conditions::SYNTHETIC);

        return [$account->fresh(), $organization];
    }

    private function exportBackup(User $teacher, Organization $organization): UploadedFile
    {
        $this->actAs($teacher, $organization)->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $teacher->id)->latest('id')->firstOrFail();

        return new UploadedFile(Storage::disk('local')->path((string) $export->disk_path), 'backup.zip', 'application/zip', null, true);
    }

    private function upload(UploadedFile $file, User $actor, Organization $organization): DataImport
    {
        $this->actAs($actor, $organization)->post('/data-imports', ['file' => $file])->assertSessionHasNoErrors();

        return DataImport::withoutGlobalScope('organization')->where('organization_id', $organization->id)->where('requested_by', $actor->id)->latest('id')->firstOrFail();
    }

    private function confirmRestore(DataImport $import, User $actor, Organization $organization): void
    {
        $this->actAs($actor, $organization)->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();
    }

    // ------------------------------------------------------------------ os valores calculados

    /**
     * O que o motor diz da conta, sem identidade de base de dados: por turma escolar e por período, o
     * resultado do período e o acumulado (`ClassResultsCalculator`), a Pauta com a base da proposta e os
     * elementos (`BuildEvaluationSheet`), a estatística da turma (`BuildClassStatistics`) e a progressão
     * (`BuildResultsProgression`); por unidade do Ensino Superior, os resultados da página.
     *
     * @return array<string, mixed>
     */
    private function engineReadings(Organization $organization): array
    {
        return $this->inTenant($organization, function (): array {
            $readings = [];

            foreach (SchoolClass::query()->with('academicYear')->orderBy('label')->get() as $class) {
                if ($class->academicYear->education_level === EducationLevel::Higher) {
                    $readings["{$class->label} · resultados da unidade"] = $this->plain(app(HigherEducationUnitView::class)->propsFor($class)['results']);

                    continue;
                }

                if ($class->assessment_profile_version_id === null) {
                    continue;
                }

                $readings["{$class->label} · progressão"] = $this->plain(app(BuildResultsProgression::class)->for($class));

                foreach (AcademicPeriod::query()->where('academic_year_id', $class->academic_year_id)->orderBy('sequence')->get() as $period) {
                    $key = "{$class->label} · {$period->label}";
                    $readings["{$key} · motor (período)"] = $this->plain(app(ClassResultsCalculator::class)->forPeriod($class, $period));
                    $readings["{$key} · motor (acumulado)"] = $this->plain(app(ClassResultsCalculator::class)->forAccumulated($class, $period));
                    $readings["{$key} · Pauta (período)"] = $this->plain(app(BuildEvaluationSheet::class)->for($class, $period, ClassificationScope::Period, withProposalBasis: true, withElements: true));
                    $readings["{$key} · Pauta (acumulado)"] = $this->plain(app(BuildEvaluationSheet::class)->for($class, $period, ClassificationScope::Accumulated, withProposalBasis: true, withElements: true));
                    $readings["{$key} · estatística da turma"] = $this->plain(app(BuildClassStatistics::class)->for($class, $period));
                }
            }

            return $readings;
        });
    }

    /**
     * Um valor do motor reduzido ao que se lê: modelos pelo nome, enums pelo valor, datas em texto,
     * sem ids, ulids nem chaves que sejam ids. Os decimais ficam como o motor os dá (texto `DECIMAL`).
     */
    private function plain(mixed $value): mixed
    {
        if ($value instanceof Enrollment) {
            return 'inscrição:'.$value->student?->identity?->display_name;
        }

        if ($value instanceof Model) {
            return class_basename($value).':'.($value->getAttribute('name') ?? $value->getAttribute('label') ?? $value->getAttribute('code') ?? $value->getAttribute('title') ?? '?');
        }

        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof UnitEnum) {
            return $value->name;
        }

        if ($value instanceof CarbonInterface) {
            return $value->toDateTimeString();
        }

        if ($value instanceof Collection) {
            $value = $value->all();
        } elseif (is_object($value)) {
            $value = get_object_vars($value);
        }

        // Um ULID solto num valor (a tentativa de exame considerada…) lê-se pelo que identifica.
        if (is_string($value) && preg_match('/^[0-9a-hjkmnp-tv-z]{26}$/i', $value) === 1) {
            $attempt = HigherEducationExamAttempt::query()->where('ulid', $value)->first();

            return $attempt === null ? '(ulid)' : "tentativa:{$attempt->season}:{$attempt->taken_on?->toDateString()}:{$attempt->score}";
        }

        if (! is_array($value)) {
            return $value;
        }

        $plain = [];

        foreach ($value as $key => $item) {
            if (is_string($key) && $this->isIdentityKey($key)) {
                continue;
            }

            // Uma lista de domínios por id (`dropped_domains`…) lê-se pelos nomes.
            if (is_string($key) && str_ends_with($key, 'domains') && is_array($item) && $item !== [] && array_is_list($item) && array_filter($item, 'is_int') === $item) {
                $plain[$key] = Domain::query()->whereIn('id', $item)->orderBy('name')->pluck('name')->all();

                continue;
            }

            $plain[$key] = $this->plain($item);
        }

        // Um mapa indexado por ids (domínios, inscrições) passa a lista, pela ordem das chaves.
        if ($plain !== [] && ! array_is_list($plain) && array_filter(array_keys($plain), 'is_int') === array_keys($plain)) {
            ksort($plain);
            $plain = array_values($plain);
        }

        return $plain;
    }

    private function isIdentityKey(string $key): bool
    {
        return in_array($key, ['id', 'ulid', 'enrollment', 'revision'], true)
            || str_ends_with($key, '_id') || str_ends_with($key, '_ids') || str_ends_with($key, '_ulid') || str_ends_with($key, '_ulids')
            || preg_match('/[a-z](Id|Ids|Ulid)$/', $key) === 1;
    }

    /** @return array<string, array<string, string>> */
    protected function knownDifferences(): array
    {
        return self::KNOWN_DIFFERENCES;
    }

    /**
     * @param  array<string, list<string>>  $snapshot
     * @return array<string, list<string>>
     */
    private function withoutKnownRows(array $snapshot, string $side): array
    {
        foreach (self::KNOWN_ROWS as $table => $rule) {
            if ($rule['side'] !== $side || ! isset($snapshot[$table])) {
                continue;
            }

            $kept = array_values(array_filter($snapshot[$table], fn (string $row): bool => (json_decode($row, true)[$rule['field']] ?? null) !== $rule['value']));
            $this->assertSame($rule['count'], count($snapshot[$table]) - count($kept), "Linhas declaradas em KNOWN_ROWS para {$table} ({$side}).");
            $snapshot[$table] = $kept;
        }

        return $snapshot;
    }

    // ------------------------------------------------------------------ relatório

    /**
     * @param  array<string, array{only_before: list<string>, only_after: list<string>}>  $differences
     */
    private function describe(array $differences): string
    {
        $lines = [];

        foreach ($differences as $table => $sides) {
            $lines[] = "■ {$table}: ".count($sides['only_before']).' só na origem, '.count($sides['only_after']).' só no destino';
            foreach (array_slice($sides['only_before'], 0, 2) as $row) {
                $lines[] = '   origem : '.Str::limit($row, 1500);
            }
            foreach (array_slice($sides['only_after'], 0, 2) as $row) {
                $lines[] = '   destino: '.Str::limit($row, 1500);
            }
        }

        $path = getenv('RECOVERY_DIFF');

        if (is_string($path) && $path !== '') {
            file_put_contents($path, (string) json_encode($differences, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        return implode(PHP_EOL, $lines);
    }

    /**
     * Com `RECOVERY_EVIDENCE=<ficheiro>`, grava o que o ensaio comparou (para o relatório): as tabelas e o
     * número de linhas, e os valores calculados. Sem a variável não escreve nada.
     *
     * @param  array<string, list<string>>  $source
     * @param  array<string, list<string>>  $destination
     * @param  array<string, mixed>  $engine
     */
    private function recordEvidence(array $source, array $destination, array $engine): void
    {
        $path = getenv('RECOVERY_EVIDENCE');

        if (! is_string($path) || $path === '') {
            return;
        }

        file_put_contents($path, (string) json_encode([
            'tables' => collect(array_unique([...array_keys($source), ...array_keys($destination)]))->sort()->values()
                ->mapWithKeys(fn (string $table): array => [$table => ['origem' => count($source[$table] ?? []), 'destino' => count($destination[$table] ?? []), 'nao_recuperavel' => self::NOT_RECOVERED[$table] ?? null]])->all(),
            'engine' => $engine,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
