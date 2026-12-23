<?php

namespace Tests\Feature\HigherEducation;

use App\Actions\DataImports\AssertNoSchoolDataInHigherEducation;
use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\AssessmentProfile;
use App\Models\AssessmentProfileVersion;
use App\Models\Classification;
use App\Models\ClassificationScope;
use App\Models\ClassificationStatus;
use App\Models\ClassNotebookEntry;
use App\Models\DataImport;
use App\Models\Domain;
use App\Models\EducationLevel;
use App\Models\Enrollment;
use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\Intervention;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\ItemDomainAllocation;
use App\Models\Lesson;
use App\Models\LessonStatus;
use App\Models\Organization;
use App\Models\Report;
use App\Models\ResultState;
use App\Models\Scale;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentIdentity;
use App\Models\StudentItemScore;
use App\Models\StudentNotebookContext;
use App\Models\Subject;
use App\Models\User;
use App\Services\Assessment\ActivateProfileVersion;
use App\Services\Import\Backup\BuildImportPlan;
use App\Support\Import\Backup\UnresolvedRestoreReferenceException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationUnits;
use Tests\Feature\HigherEducation\Concerns\RestoresHigherEducationBackups;
use Tests\TestCase;

/**
 * O1 — o sentido inverso da separação entre regimes: dados de modelo ESCOLAR (registos, medidas, elementos
 * de avaliação, classificações, relatórios, aulas, caderno da turma) nunca são repostos numa unidade
 * curricular do Ensino Superior, venha a cópia forjada (esquema 56) ou antiga (≤55), seja a unidade nova
 * (vinda do ficheiro) ou já existente no destino. O que é do superior continua a restaurar. Só dados fictícios.
 */
class SchoolDataIntoHigherEducationUnitTest extends TestCase
{
    use BuildsHigherEducationUnits;
    use RefreshDatabase;
    use RestoresHigherEducationBackups;

    private const UNIT_REASON = 'Esta turma é uma unidade curricular do Ensino Superior: os dados escolares (registos, medidas, avaliação, classificações, relatórios, aulas) não são restaurados nela.';

    private const YEAR_REASON = 'Este ano letivo é do Ensino Superior: os dados escolares (períodos, perfis, relatórios) não são restaurados nele.';

    private const SCHOOL_CLASS_REASON = 'Esta turma é de um ano letivo da escola: o regime, as notas e o histórico do Ensino Superior não são restaurados nela.';

    /** Os domínios escolares de topo que o ficheiro forjado leva para a unidade. */
    private const SCHOOL_DOMAINS = ['evidence_records', 'interventions', 'instruments', 'classifications', 'reports', 'lessons', 'class_notebook_entries'];

    private SchoolClass $schoolClass;

    /** @var list<Enrollment> */
    private array $schoolEnrollments = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    #[Test]
    public function a_forged_56_file_never_restores_school_data_into_a_unit_that_comes_with_the_file(): void
    {
        $file = $this->sourceWithBothRegimes();

        [$actor, $destination] = $this->ownDestination('Docente Fictício Destino O1');
        $import = $this->uploadBackup($file, $actor, $destination, fn (array $json): array => $this->intoTheUnit($json));
        $plan = $this->planOf($import, $actor, $destination);

        $this->assertRefusedInThePreview($plan);
        $this->confirmImport($import, $actor, $destination);

        $this->assertNothingSchoolInTheUnit($destination);
        // O que é do superior continua a restaurar na unidade.
        $this->assertSame(1, DB::table('higher_education_regimes')->where('organization_id', $destination->id)->count());
        $this->assertGreaterThan(0, DB::table('higher_education_component_scores')->where('organization_id', $destination->id)->count());
    }

    #[Test]
    public function a_forged_56_file_never_restores_school_data_into_a_unit_that_already_exists(): void
    {
        $file = $this->sourceWithBothRegimes();

        // O destino já tem a unidade (e a turma escolar, sem dados): restaurou antes só a estrutura.
        [$actor, $destination] = $this->ownDestination('Docente Fictício Destino O1 Existente');
        $structureOnly = $this->uploadBackup($file, $actor, $destination, fn (array $json): array => $this->withoutSchoolData($json));
        $this->confirmImport($structureOnly, $actor, $destination);
        $this->assertSame(1, DB::table('higher_education_regimes')->where('organization_id', $destination->id)->count());

        $import = $this->uploadBackup($file, $actor, $destination, fn (array $json): array => $this->intoTheUnit($json));
        $plan = $this->planOf($import, $actor, $destination);
        $this->assertSame('existing', collect($plan['rows']['classes'])->firstWhere('ulid', $this->heClass->ulid)['classification']);

        $this->assertRefusedInThePreview($plan);
        $this->confirmOrNothingNew($import, $actor, $destination);
        $this->assertNothingSchoolInTheUnit($destination);
    }

    #[Test]
    public function a_55_file_never_restores_school_data_into_its_unit(): void
    {
        $file = $this->sourceWithBothRegimes();

        [$actor, $destination] = $this->ownDestination('Docente Fictício Destino O1 55');
        $import = $this->uploadBackup($file, $actor, $destination, fn (array $json): array => $this->downgradeBackup($this->intoTheUnit($json), 55));
        $plan = $this->planOf($import, $actor, $destination);

        $this->assertRefusedInThePreview($plan);
        $this->confirmImport($import, $actor, $destination);
        $this->assertNothingSchoolInTheUnit($destination);
        $this->assertSame(1, DB::table('higher_education_regimes')->where('organization_id', $destination->id)->count());
    }

    #[Test]
    public function a_54_file_whose_class_resolves_to_an_existing_unit_never_restores_school_data_into_it(): void
    {
        $file = $this->sourceWithBothRegimes();

        // Um ficheiro anterior à separação (sem nível nos anos nem tabelas do superior), restaurado na PRÓPRIA
        // conta: a turma resolve pelo ulid para a unidade que lá está. Os registos têm identidades novas, para
        // serem `new` e não os que a conta já tem.
        $destination = $this->heOrganization;
        $import = $this->uploadBackup($file, $this->heTeacher, $destination, fn (array $json): array => $this->downgradeBackup($this->withFreshRecordIdentities($this->intoTheUnit($json)), 54));
        $plan = $this->planOf($import, $this->heTeacher, $destination);
        $this->assertSame('existing', collect($plan['rows']['classes'])->firstWhere('ulid', $this->heClass->ulid)['classification']);

        $this->assertRefusedInThePreview($plan);
        $this->confirmOrNothingNew($import, $this->heTeacher, $destination);
        $this->assertNothingSchoolInTheUnit($destination);
    }

    #[Test]
    public function a_class_without_regime_moved_into_a_higher_year_by_a_tampered_ulid_never_brings_school_data(): void
    {
        $file = $this->sourceWithBothRegimes();
        $higherYear = $this->heClass->academicYear;

        // M-1: a turma ESCOLAR (sem regime) é levada para o ano do superior pelo ulid adulterado.
        [$actor, $destination] = $this->ownDestination('Docente Fictício Destino O1 Ulid');
        $import = $this->uploadBackup($file, $actor, $destination, function (array $json) use ($higherYear): array {
            foreach ($json['classes'] as $index => $class) {
                if ($class['ulid'] === $this->schoolClass->ulid) {
                    $json['classes'][$index]['academic_year_ulid'] = $higherYear->ulid;
                    $json['classes'][$index]['academic_year'] = $higherYear->label;
                }
            }

            return $json;
        });
        $plan = $this->planOf($import, $actor, $destination);

        foreach (self::SCHOOL_DOMAINS as $domain) {
            $rows = collect($plan['rows'][$domain]);
            $this->assertNotEmpty($rows, $domain);
            $this->assertSame([], $rows->where('classification', 'new')->values()->all(), "Nada de {$domain} entra na turma do ano do superior.");
        }
        $this->assertSame(self::UNIT_REASON, collect($plan['rows']['evidence_records'])->first()['reason']);

        $this->confirmImport($import, $actor, $destination);
        $moved = $this->inTenant($destination, fn () => SchoolClass::query()->where('label', $this->schoolClass->label)->sole());
        $this->assertSame(EducationLevel::Higher, $this->inTenant($destination, fn () => $moved->academicYear->education_level));
        $this->assertSchoolTablesEmptyFor($destination, $moved);
    }

    #[Test]
    public function a_report_of_a_higher_year_without_a_class_is_refused(): void
    {
        $file = $this->sourceWithBothRegimes();
        $higherYear = $this->heClass->academicYear;

        [$actor, $destination] = $this->ownDestination('Docente Fictício Destino O1 Relatório');
        $import = $this->uploadBackup($file, $actor, $destination, function (array $json) use ($higherYear): array {
            foreach ($json['reports'] as $index => $report) {
                $json['reports'][$index]['class_ulid'] = null;
                $json['reports'][$index]['enrollment_ulid'] = null;
                $json['reports'][$index]['academic_year_ulid'] = $higherYear->ulid;
                $json['reports'][$index]['academic_year'] = $higherYear->label;
            }

            return $json;
        });
        $plan = $this->planOf($import, $actor, $destination);
        $reports = collect($plan['rows']['reports']);

        $this->assertNotEmpty($reports);
        $this->assertSame(['invalid'], $reports->pluck('classification')->unique()->values()->all());
        $this->assertSame(self::YEAR_REASON, $reports->first()['reason']);

        $this->confirmImport($import, $actor, $destination);
        $higherIds = $this->inTenant($destination, fn () => AcademicYear::query()->forHigherEducation()->pluck('id')->all());
        $this->assertSame(0, $this->inTenant($destination, fn () => Report::query()->whereIn('academic_year_id', $higherIds)->count()));
    }

    #[Test]
    public function the_writer_refuses_school_data_for_a_unit_even_if_a_plan_let_it_through(): void
    {
        [, $destination] = $this->cleanDestination('Docente Fictício Destino O1 Escrita');

        // Defesa em profundidade: um plano que (por defeito futuro) deixasse passar uma linha escolar para uma
        // turma cujo ano é do superior é recusado à escrita, pelo nível real do ano, e nada fica gravado.
        $this->inTenant($destination, function () use ($destination): void {
            $higher = AcademicYear::factory()->recycle($destination)->create(['label' => 'Ano Fictício Superior', 'education_level' => EducationLevel::Higher]);
            $school = AcademicYear::factory()->recycle($destination)->create(['label' => 'Ano Fictício Escola', 'education_level' => EducationLevel::School]);
            $unit = SchoolClass::factory()->recycle($destination)->create(['academic_year_id' => $higher->id, 'label' => 'Unidade Fictícia Escrita']);
            $class = SchoolClass::factory()->recycle($destination)->create(['academic_year_id' => $school->id, 'label' => 'Turma Fictícia Escrita']);
            $guard = app(AssertNoSchoolDataInHigherEducation::class);
            $classes = [$unit->ulid => $unit->id, $class->ulid => $class->id];

            // A turma da escola passa; a unidade não, venha pela turma, pela inscrição ou pelo ano.
            $guard->assert(['evidence_records' => [['ulid' => 'a', 'classification' => 'new', 'class_ulid' => $class->ulid]]], $classes, [], [$school->ulid => $school->id]);

            foreach ([
                ['evidence_records' => [['classification' => 'new', 'class_ulid' => $unit->ulid]]],
                ['reports' => [['classification' => 'new', 'class_ulid' => null, 'academic_year_ulid' => $higher->ulid]]],
                ['academic_periods' => [['classification' => 'new', 'academic_year_id' => $higher->id]]],
            ] as $rows) {
                try {
                    $guard->assert($rows, $classes, [], [$higher->ulid => $higher->id, $school->ulid => $school->id]);
                    $this->fail('A escrita devia recusar dados escolares numa unidade do superior.');
                } catch (UnresolvedRestoreReferenceException) {
                    $this->addToAssertionCount(1);
                }
            }
        });
    }

    #[Test]
    public function the_writer_refuses_a_school_strategy_whose_participant_is_a_unit_enrolment(): void
    {
        [, $destination] = $this->cleanDestination('Docente Fictício Destino Participantes');

        // O plano já retira os participantes das unidades (com aviso); a escrita não confia nele.
        $this->inTenant($destination, function () use ($destination): void {
            $higher = AcademicYear::factory()->recycle($destination)->create(['label' => 'Ano Fictício Superior', 'education_level' => EducationLevel::Higher]);
            $school = AcademicYear::factory()->recycle($destination)->create(['label' => 'Ano Fictício Escola', 'education_level' => EducationLevel::School]);
            $unit = SchoolClass::factory()->recycle($destination)->create(['academic_year_id' => $higher->id, 'label' => 'Unidade Fictícia Participantes']);
            $class = SchoolClass::factory()->recycle($destination)->create(['academic_year_id' => $school->id, 'label' => 'Turma Fictícia Participantes']);
            $unitEnrollment = Enrollment::factory()->recycle($destination)->create(['class_id' => $unit->id]);
            $schoolEnrollment = Enrollment::factory()->recycle($destination)->create(['class_id' => $class->id]);
            $guard = app(AssertNoSchoolDataInHigherEducation::class);
            $classes = [$unit->ulid => $unit->id, $class->ulid => $class->id];
            $enrollments = [$unitEnrollment->ulid => $unitEnrollment->id, $schoolEnrollment->ulid => $schoolEnrollment->id];
            $strategy = fn (array $participants): array => ['interventions' => [[
                'ulid' => (string) Str::ulid(), 'classification' => 'new', 'class_ulid' => $class->ulid, 'enrollment_ulid' => null,
                'participant_enrollment_ulids' => $participants,
            ]]];

            // Uma estratégia da turma escolar com participantes da escola passa.
            $guard->assert($strategy([$schoolEnrollment->ulid]), $classes, $enrollments, []);

            try {
                $guard->assert($strategy([$schoolEnrollment->ulid, $unitEnrollment->ulid]), $classes, $enrollments, []);
                $this->fail('A escrita devia recusar um participante inscrito numa unidade do superior.');
            } catch (UnresolvedRestoreReferenceException $exception) {
                $this->assertStringContainsString('participante de interventions', $exception->getMessage());
            }
        });
    }

    #[Test]
    public function a_plan_that_let_a_unit_participant_through_restores_nothing(): void
    {
        $file = $this->sourceWithBothRegimes();
        $unitEnrollmentUlid = $this->inTenant($this->heOrganization, fn (): string => Enrollment::query()->where('class_id', $this->heClass->id)->firstOrFail()->ulid);
        [$actor, $destination] = $this->ownDestination('Docente Fictício Destino Plano Forjado');
        $import = $this->uploadBackup($file, $actor, $destination);

        // Um plano com um defeito futuro: a estratégia escolar leva um participante da unidade do superior.
        $real = app(BuildImportPlan::class);
        $this->mock(BuildImportPlan::class, function (MockInterface $mock) use ($real, $unitEnrollmentUlid): void {
            $mock->shouldReceive('build')->andReturnUsing(function (...$arguments) use ($real, $unitEnrollmentUlid): array {
                $plan = $real->build(...$arguments);
                foreach ($plan['rows']['interventions'] as $index => $row) {
                    $plan['rows']['interventions'][$index]['participant_enrollment_ulids'] = [$unitEnrollmentUlid];
                }

                return $plan;
            });
        });

        $this->actAs($actor, $destination)->post("/data-imports/{$import->ulid}/confirm");

        $this->assertSame(0, DB::table('intervention_enrollment')->count());
        $this->assertSame(0, DB::table('interventions')->where('organization_id', $destination->id)->count());
        $this->assertSame(0, DB::table('classes')->where('organization_id', $destination->id)->count(), 'O restauro reverte por inteiro.');
    }

    #[Test]
    public function a_new_regime_for_an_existing_school_class_is_refused_in_the_preview_exactly_as_the_writer_would(): void
    {
        $file = $this->sourceWithBothRegimes();

        // Restauro na PRÓPRIA conta: a turma escolar é `existing` pelo ulid. O ficheiro forjado traz um regime
        // novo (identidades novas) para ela.
        [$actor, $destination] = [$this->heTeacher, $this->heOrganization];
        $schoolClass = $this->schoolClass;

        $import = $this->uploadBackup($file, $actor, $destination, function (array $json): array {
            $map = [];
            foreach (['higher_education_regimes', 'higher_education_components'] as $domain) {
                foreach ($json[$domain] as $row) {
                    $map[$row['ulid']] = strtolower((string) Str::ulid());
                }
            }
            foreach (['higher_education_component_scores', 'higher_education_improvements', 'higher_education_exam_attempts', 'higher_education_score_events'] as $domain) {
                $json[$domain] = [];
            }
            /** @var array<string, mixed> $json */
            $json = json_decode(strtr((string) json_encode($json), $map), true);
            foreach ($json['higher_education_regimes'] as $index => $regime) {
                $json['higher_education_regimes'][$index]['class_ulid'] = $this->schoolClass->ulid;
            }

            return $json;
        });
        $plan = $this->planOf($import, $actor, $destination);
        $this->assertSame('existing', collect($plan['rows']['classes'])->firstWhere('ulid', $this->schoolClass->ulid)['classification']);
        $regimes = collect($plan['rows']['higher_education_regimes']);

        // A pré-visualização diz o que a escrita faz: nenhum regime numa turma da escola, com a razão.
        $this->assertSame(['invalid'], $regimes->pluck('classification')->unique()->values()->all());
        $this->assertSame([self::SCHOOL_CLASS_REASON], $regimes->pluck('reason')->unique()->values()->all());
        $this->confirmOrNothingNew($import, $actor, $destination);
        $this->assertSame($regimes->where('classification', 'new')->count(), DB::table('higher_education_regimes')->where('class_id', $schoolClass->id)->count());
        $this->assertSame(0, DB::table('higher_education_regimes')->where('class_id', $schoolClass->id)->count());
    }

    #[Test]
    public function a_55_file_warns_when_a_present_year_reference_overrides_the_designation(): void
    {
        $file = $this->sourceWithBothRegimes();
        $schoolYearUlid = $this->inTenant($this->heOrganization, fn () => $this->schoolClass->academicYear->ulid);

        [$actor, $destination] = $this->ownDestination('Docente Fictício Destino Designação');
        $import = $this->uploadBackup($file, $actor, $destination, function (array $json) use ($schoolYearUlid): array {
            $json = $this->downgradeBackup($json, 55);
            foreach ($json['classes'] as $index => $class) {
                if ($class['ulid'] === $this->schoolClass->ulid) {
                    $json['classes'][$index]['academic_year_ulid'] = $schoolYearUlid;
                    $json['classes'][$index]['academic_year'] = 'Designação Fictícia Diferente';
                }
            }

            return $json;
        });
        $row = collect($this->planOf($import, $actor, $destination)['rows']['classes'])->firstWhere('ulid', $this->schoolClass->ulid);

        // Não bloqueia: a turma restaura-se pelo ano da referência, e o aviso diz que ela se sobrepôs à designação.
        $this->assertSame('new', $row['classification']);
        $this->assertStringContainsString('«2026/2027»', (string) ($row['notice'] ?? ''));
        $this->assertStringContainsString('«Designação Fictícia Diferente»', (string) ($row['notice'] ?? ''));

        // Sem referência (o ficheiro ≤55 normal), nenhum aviso.
        [$actor, $other] = $this->ownDestination('Docente Fictício Destino Designação Normal');
        $plain = $this->uploadBackup($file, $actor, $other, fn (array $json): array => $this->downgradeBackup($json, 55));
        $this->assertSame([], collect($this->planOf($plain, $actor, $other)['rows']['classes'])->pluck('notice')->filter()->values()->all());
    }

    #[Test]
    public function a_notebook_entry_tied_to_a_unit_is_restored_without_the_tie_and_the_preview_says_so(): void
    {
        $file = $this->sourceWithBothRegimes();
        $studentUlid = $this->inTenant($this->heOrganization, fn () => $this->heEnrollments[0]->student->ulid);
        $entryUlid = strtolower((string) Str::ulid());

        [$actor, $destination] = $this->ownDestination('Docente Fictício Destino Caderneta');
        $import = $this->uploadBackup($file, $actor, $destination, function (array $json) use ($studentUlid, $entryUlid): array {
            $json['student_notebook_entries'] = [[
                'ulid' => $entryUlid,
                'student_ulid' => $studentUlid,
                'author_email' => $this->heTeacher->email,
                'kind' => 'participation',
                'body' => 'Registo fictício ligado à unidade.',
                'occurred_on' => '2026-10-05',
                'context' => StudentNotebookContext::SchoolClass->value,
                'class_ulid' => $this->heClass->ulid,
                'accompaniment_ulid' => null,
                'scope' => 'private',
                'created_at' => '2026-10-05T10:00:00+01:00',
                'edited_at' => null,
            ]];

            return $json;
        });
        $plan = $this->planOf($import, $actor, $destination);

        $row = collect($plan['rows']['student_notebook_entries'])->firstWhere('ulid', $entryUlid);
        $this->assertIsArray($row);
        $this->assertSame('new', $row['classification']);
        $this->assertStringContainsString('unidade curricular do Ensino Superior', (string) ($row['notice'] ?? ''));

        $this->confirmImport($import, $actor, $destination);

        $restored = DB::table('student_notebook_entries')->where('organization_id', $destination->id)->where('ulid', $entryUlid)->first();
        $this->assertNotNull($restored, 'O registo não se perde: restaura-se.');
        $this->assertNull($restored->class_id, 'Sem a ligação à unidade.');
        $this->assertSame(StudentNotebookContext::General->value, $restored->context);
    }

    #[Test]
    public function the_normal_school_restore_is_untouched(): void
    {
        $file = $this->sourceWithBothRegimes();

        [$actor, $destination] = $this->ownDestination('Docente Fictício Destino O1 Normal');
        $import = $this->uploadBackup($file, $actor, $destination);
        $plan = $this->planOf($import, $actor, $destination);

        foreach (self::SCHOOL_DOMAINS as $domain) {
            $this->assertSame(['new'], collect($plan['rows'][$domain])->pluck('classification')->unique()->values()->all(), $domain);
        }

        $this->confirmImport($import, $actor, $destination);
        $class = $this->inTenant($destination, fn () => SchoolClass::query()->where('label', $this->schoolClass->label)->sole());
        $this->assertSame(2, $this->inTenant($destination, fn () => EvidenceRecord::query()->where('class_id', $class->id)->count()));
        $this->assertSame(1, $this->inTenant($destination, fn () => Lesson::query()->where('class_id', $class->id)->count()));
        $this->assertSame(1, $this->inTenant($destination, fn () => Report::query()->where('class_id', $class->id)->count()));
        $this->assertSame(1, DB::table('higher_education_regimes')->where('organization_id', $destination->id)->count());
    }

    /** A conta de origem: uma unidade do superior (2 estudantes, com notas) e uma turma escolar com dados. */
    private function sourceWithBothRegimes(): UploadedFile
    {
        $this->higherUnit(2);
        $this->grade('12.00', '14.00', null, 0)->assertSessionHasNoErrors();
        $this->grade('10.00', '11.00', null, 1)->assertSessionHasNoErrors();
        $this->schoolScenario($this->heOrganization, $this->heTeacher);
        $this->inTenant($this->heOrganization, fn () => $this->heClass->load('academicYear'));

        return $this->backupUpload($this->heTeacher, $this->heOrganization);
    }

    private function schoolScenario(Organization $organization, User $teacher): void
    {
        $this->inTenant($organization, function () use ($organization, $teacher): void {
            $year = AcademicYear::factory()->recycle($organization)->create(['label' => '2026/2027', 'starts_on' => '2026-09-01', 'ends_on' => '2027-08-31', 'education_level' => EducationLevel::School]);
            $period = AcademicPeriod::factory()->recycle($organization)->for($year)->create(['label' => '1.º Período', 'sequence' => 1, 'starts_on' => '2026-09-01', 'ends_on' => '2026-12-31']);
            $subject = Subject::factory()->recycle($organization)->create(['name' => 'Matemática Fictícia']);
            $scale = Scale::where('name', 'Escala 1 a 5')->with('levels')->firstOrFail();
            $profile = AssessmentProfile::factory()->recycle($organization)->create(['academic_year_id' => $year->id, 'subject_id' => $subject->id, 'name' => 'Perfil Fictício']);
            $version = AssessmentProfileVersion::factory()->recycle($organization)->create(['assessment_profile_id' => $profile->id, 'scale_id' => $scale->id, 'domain_weight_mode' => 'must_total_100']);
            $domain = Domain::factory()->recycle($organization)->create(['subject_id' => $subject->id, 'name' => 'Conhecimento', 'code' => 'CON', 'sequence' => 1]);
            $version->domains()->create(['domain_id' => $domain->id, 'weight_percent' => 100, 'sequence' => 1]);
            $version->periods()->create(['academic_period_id' => $period->id, 'contributes_to_accumulated' => true]);
            $version = app(ActivateProfileVersion::class)->activate($version->refresh(), $teacher);

            $this->schoolClass = SchoolClass::factory()->recycle($organization)->create([
                'academic_year_id' => $year->id, 'subject_id' => $subject->id, 'label' => 'Turma Escolar Fictícia', 'assessment_profile_version_id' => $version->id,
            ]);
            $this->schoolClass->teachers()->attach($teacher, ['role' => 'owner']);

            $this->schoolEnrollments = [];
            foreach (['Aluno Fictício Um', 'Aluno Fictício Dois'] as $index => $name) {
                $student = Student::factory()->recycle($organization)->create();
                StudentIdentity::create(['student_id' => $student->id, 'organization_id' => $organization->id, 'display_name' => $name]);
                $this->schoolEnrollments[] = Enrollment::factory()->recycle($organization)->create([
                    'class_id' => $this->schoolClass->id, 'student_id' => $student->id, 'class_number' => $index + 1, 'enrolled_on' => '2026-09-01',
                ]);
            }

            $instrument = Instrument::factory()->recycle($organization)->create([
                'class_id' => $this->schoolClass->id, 'academic_period_id' => $period->id, 'title' => 'Ficha fictícia', 'applied_on' => '2026-10-15',
                'status' => 'completed', 'counts_toward_classification' => true, 'total_points' => 10,
            ]);
            $item = InstrumentItem::factory()->recycle($organization)->create(['instrument_id' => $instrument->id, 'code' => 'Q1', 'sequence' => 1, 'points_possible' => 10]);
            ItemDomainAllocation::create(['instrument_item_id' => $item->id, 'domain_id' => $domain->id, 'allocation_percent' => 100]);

            foreach ($this->schoolEnrollments as $enrollment) {
                StudentItemScore::create([
                    'instrument_id' => $instrument->id, 'instrument_item_id' => $item->id, 'enrollment_id' => $enrollment->id,
                    'result_state' => ResultState::Assessed, 'points_earned' => 7, 'assessed_at' => '2026-10-20 12:00:00', 'assessed_by' => $teacher->id,
                ]);
                EvidenceRecord::create([
                    'class_id' => $this->schoolClass->id, 'enrollment_id' => $enrollment->id, 'academic_period_id' => $period->id, 'domain_id' => $domain->id,
                    'occurred_at' => '2026-10-21 09:00:00', 'kind' => EvidenceKind::Note, 'description' => 'Registo fictício.', 'created_by' => $teacher->id,
                ]);
            }

            $level = $scale->levels->firstWhere('code', '4') ?? $scale->levels->sortByDesc('sequence')->firstOrFail();
            Classification::create([
                'enrollment_id' => $this->schoolEnrollments[0]->id, 'academic_period_id' => $period->id, 'scope' => ClassificationScope::Period,
                'assessment_profile_version_id' => $version->id, 'status' => ClassificationStatus::Confirmed,
                'proposed_normalized_value' => 70, 'proposed_value' => 4, 'proposed_scale_level_id' => $level->id,
                'final_value' => 4, 'final_scale_level_id' => $level->id, 'confirmed_by' => $teacher->id, 'confirmed_at' => '2026-12-15 12:00:00',
            ]);

            Intervention::create([
                'class_id' => $this->schoolClass->id, 'enrollment_id' => $this->schoolEnrollments[0]->id, 'academic_period_id' => $period->id, 'domain_id' => $domain->id,
                'target_type' => InterventionTargetType::Student, 'domain_relation' => InterventionDomainRelation::Specific,
                'title' => 'Medida fictícia', 'description' => 'Descrição fictícia.', 'description_source' => InterventionDescriptionSource::Manual,
                'status' => InterventionStatus::InProgress, 'started_on' => '2026-10-22', 'include_in_report' => true, 'available_for_reports' => true, 'created_by' => $teacher->id,
            ]);

            Report::factory()->recycle($organization)->finalized()->create([
                'class_id' => $this->schoolClass->id, 'academic_year_id' => $year->id, 'academic_period_id' => $period->id,
                'title' => 'Relatório fictício', 'scope_label' => $period->label, 'finalized_by' => $teacher->id, 'created_by' => $teacher->id,
            ]);

            Lesson::create([
                'class_id' => $this->schoolClass->id, 'starts_at' => '2026-10-30 09:00:00', 'ends_at' => '2026-10-30 10:00:00',
                'status' => LessonStatus::Prepared, 'created_by' => $teacher->id,
            ]);

            $entry = new ClassNotebookEntry;
            $entry->forceFill(['class_id' => $this->schoolClass->id, 'author_id' => $teacher->id, 'title' => null, 'body' => 'Nota fictícia.', 'is_pinned' => false, 'lock_version' => 0])->save();
        });
    }

    /**
     * A cópia forjada: as linhas escolares da turma e das suas inscrições passam a apontar para a unidade do
     * superior e para as inscrições dela (uma a uma), e os relatórios para o ano do superior.
     *
     * @param  array<string, mixed>  $json
     * @return array<string, mixed>
     */
    private function intoTheUnit(array $json): array
    {
        $enrollmentMap = [];
        foreach ($this->schoolEnrollments as $index => $enrollment) {
            $enrollmentMap[$enrollment->ulid] = $this->heEnrollments[$index]->ulid;
        }
        $higherYear = $this->heClass->academicYear;

        foreach ($json as $domain => $rows) {
            if (! is_array($rows) || ! array_is_list($rows) || in_array($domain, ['classes', 'enrollments', 'students', 'academic_years'], true) || str_starts_with((string) $domain, 'higher_education_')) {
                continue;
            }

            foreach ($rows as $index => $row) {
                if (! is_array($row)) {
                    continue;
                }

                if (($row['class_ulid'] ?? null) === $this->schoolClass->ulid) {
                    $json[$domain][$index]['class_ulid'] = $this->heClass->ulid;
                }

                if (is_string($row['enrollment_ulid'] ?? null) && isset($enrollmentMap[$row['enrollment_ulid']])) {
                    $json[$domain][$index]['enrollment_ulid'] = $enrollmentMap[$row['enrollment_ulid']];
                }

                if ($domain === 'reports') {
                    $json[$domain][$index]['academic_year_ulid'] = $higherYear->ulid;
                    $json[$domain][$index]['academic_year'] = $higherYear->label;
                }
            }
        }

        return $json;
    }

    /**
     * Identidades novas para todos os registos (não a estrutura nem as turmas, alunos e inscrições), trocadas
     * em todo o ficheiro para que as referências entre eles se mantenham.
     *
     * @param  array<string, mixed>  $json
     * @return array<string, mixed>
     */
    private function withFreshRecordIdentities(array $json): array
    {
        $kept = ['classes', 'enrollments', 'students', 'academic_years', 'subjects', 'academic_periods', 'scales', 'instrument_types', 'domains', 'assessment_profiles', 'assessment_profile_versions'];
        $map = [];

        foreach ($json as $domain => $rows) {
            if (! is_array($rows) || ! array_is_list($rows) || in_array($domain, $kept, true) || str_starts_with((string) $domain, 'higher_education_')) {
                continue;
            }

            foreach ($rows as $row) {
                if (is_array($row) && is_string($row['ulid'] ?? null)) {
                    $map[$row['ulid']] = strtolower((string) Str::ulid());
                }
            }
        }

        /** @var array<string, mixed> */
        return json_decode(strtr((string) json_encode($json), $map), true);
    }

    /**
     * @param  array<string, mixed>  $json
     * @return array<string, mixed>
     */
    private function withoutSchoolData(array $json): array
    {
        foreach ($json as $domain => $rows) {
            if (is_array($rows) && array_is_list($rows) && ! in_array($domain, ['classes', 'enrollments', 'students', 'academic_years', 'subjects', 'capabilities'], true) && ! str_starts_with((string) $domain, 'higher_education_')) {
                $json[$domain] = [];
            }
        }

        return $json;
    }

    /** @param  array{rows: array<string, array<int, array<string, mixed>>>}  $plan */
    private function assertRefusedInThePreview(array $plan): void
    {
        foreach (self::SCHOOL_DOMAINS as $domain) {
            $rows = collect($plan['rows'][$domain] ?? []);
            $this->assertNotEmpty($rows, $domain);
            $this->assertSame(['invalid'], $rows->pluck('classification')->unique()->values()->all(), "{$domain}: nada escolar entra na unidade.");
            $this->assertSame([self::UNIT_REASON], $rows->pluck('reason')->unique()->values()->all(), "{$domain}: a razão diz porquê.");
        }

        foreach (['student_item_scores', 'instrument_items'] as $child) {
            $this->assertSame([], collect($plan['rows'][$child] ?? [])->where('classification', 'new')->values()->all(), $child);
        }
    }

    private function assertNothingSchoolInTheUnit(Organization $destination): void
    {
        $unit = $this->inTenant($destination, fn () => SchoolClass::query()->where('label', $this->heClass->label)->sole());
        $this->assertSchoolTablesEmptyFor($destination, $unit);
    }

    private function assertSchoolTablesEmptyFor(Organization $destination, SchoolClass $unit): void
    {
        $enrollmentIds = DB::table('enrollments')->where('class_id', $unit->id)->pluck('id');

        foreach (['evidence_records', 'interventions', 'instruments', 'reports', 'lessons', 'class_notebook_entries', 'interim_assessments'] as $table) {
            $this->assertSame(0, DB::table($table)->where('organization_id', $destination->id)->where('class_id', $unit->id)->count(), "{$table} na unidade");
        }

        $this->assertSame(0, DB::table('classifications')->whereIn('enrollment_id', $enrollmentIds)->count(), 'classificações na unidade');
        $this->assertSame(0, DB::table('student_item_scores')->whereIn('enrollment_id', $enrollmentIds)->count(), 'cotações na unidade');
    }

    /**
     * Uma conta limpa da MESMA docente: o que só se restaura para a própria autora (aulas, caderno) é avaliado
     * pelo que interessa aqui, e não recusado por ser de outra pessoa.
     *
     * @return array{User, Organization}
     */
    private function ownDestination(string $name): array
    {
        return [$this->heTeacher, Organization::factory()->withMember($this->heTeacher)->create(['owner_id' => $this->heTeacher->id, 'name' => $name])];
    }

    private function confirmOrNothingNew(DataImport $import, User $actor, Organization $destination): void
    {
        if ($this->planOf($import, $actor, $destination)['can_confirm']) {
            $this->confirmImport($import, $actor, $destination);
        }
    }
}
