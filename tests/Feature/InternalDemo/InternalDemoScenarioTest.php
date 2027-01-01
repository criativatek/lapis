<?php

namespace Tests\Feature\InternalDemo;

use App\Actions\InternalDemo\InternalDemoScenario;
use App\Actions\InternalDemo\ProvisionInternalDemoAccount;
use App\Models\AcademicYear;
use App\Models\AssessmentProfileVersion;
use App\Models\ClassCharacterisation;
use App\Models\DescriptorDimension;
use App\Models\Enrollment;
use App\Models\EnrollmentCharacterisation;
use App\Models\Instrument;
use App\Models\Intervention;
use App\Models\Organization;
use App\Models\ProfileVersionStatus;
use App\Models\Report;
use App\Models\ReportLibraryEntry;
use App\Models\ReportType;
use App\Models\ResultState;
use App\Models\SchoolClass;
use App\Models\StudentIdentity;
use App\Models\StudentItemScore;
use App\Models\SubjectParticipation;
use App\Models\SubjectParticipationReason;
use App\Models\User;
use App\Services\Assessment\Ai\ResultsAnalyst;
use App\Services\Progress\Ai\Results\BuildResultsEvidence;
use App\Support\Limits\LimitKey;
use App\Support\Limits\Limits;
use App\Support\Retention\AcademicYearRetentionClassifier;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * O cenário alargado da conta de demonstração interna (`InternalDemoScenario`): várias turmas,
 * níveis, perfis e situações pedagógicas, SÓ COM DADOS FICTÍCIOS, e a «7.º A» como era.
 */
class InternalDemoScenarioTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-31 10:00:00', 'Europe/Lisbon'));
        $this->operator = User::factory()->create(['email' => 'operadora-ficticia@example.test']);
        $this->operator->forceFill(['is_platform_admin' => true])->save();
    }

    private function apply(): string
    {
        $code = Artisan::call('lapis:demo-account:create', ['--apply' => true, '--operator-id' => $this->operator->id]);
        $output = Artisan::output();
        $this->assertSame(0, $code, $output);

        return $output;
    }

    private function demo(): Organization
    {
        return Organization::query()->where('is_internal_demo', true)->sole();
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function inDemo(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->demo(), $callback);
    }

    private function classLabelled(string $label): SchoolClass
    {
        return SchoolClass::query()->with(['academicYear', 'subject', 'profileVersion'])->where('label', $label)->sole();
    }

    private function enrollmentAt(SchoolClass $class, int $position): Enrollment
    {
        return $class->enrollments()->where('class_number', $position)->sole();
    }

    #[Test]
    public function it_creates_classes_in_three_levels_with_their_own_active_profiles(): void
    {
        $output = $this->apply();

        foreach (InternalDemoScenario::STEPS as $step) {
            $this->assertStringContainsString('passo_'.$step.'=criado', $output);
        }

        $this->inDemo(function (): void {
            $this->assertSame(8, SchoolClass::query()->count());

            $expected = [
                ProvisionInternalDemoAccount::CLASS_LABEL => ['7.º', 'PT7', 6],
                InternalDemoScenario::MATH_CLASS => ['5.º', 'MAT5', 8],
                InternalDemoScenario::BIOLOGY_CLASS => ['10.º', 'BG10', 7],
                InternalDemoScenario::SMALL_CLASS => ['7.º', 'PT7', 4],
                InternalDemoScenario::EVOLUTION_CLASS => ['8.º', 'MAT8', 6],
                InternalDemoScenario::SINGLE_CLASS => ['8.º', 'MAT8', 1],
                InternalDemoScenario::PREVIOUS_CLASS => ['7.º', 'MAT7', 5],
            ];

            foreach ($expected as $label => [$gradeLevel, $subjectCode, $students]) {
                $class = $this->classLabelled($label);
                $this->assertSame($gradeLevel, $class->grade_level, $label);
                $this->assertSame($subjectCode, $class->subject->code, $label);
                $this->assertSame($students, $class->enrollments()->count(), $label);
                $this->assertFalse((bool) $class->is_support_class, $label);
                $this->assertFalse($class->academicYear->isHigherEducation(), $label);

                $version = $class->profileVersion;
                $this->assertInstanceOf(AssessmentProfileVersion::class, $version, $label);
                $this->assertSame(ProfileVersionStatus::Active, $version->status, $label);
            }

            // Ponderações diferentes por disciplina; a turma pequena partilha o perfil da «7.º A».
            $weights = fn (string $label): string => (string) $this->classLabelled($label)->profileVersion?->domains()->orderBy('sequence')->pluck('weight_percent')->map(fn ($weight): string => (string) (float) $weight)->implode('/');
            $this->assertSame('20/25/20/15/20', $weights(ProvisionInternalDemoAccount::CLASS_LABEL));
            $this->assertSame('35/25/15/25', $weights(InternalDemoScenario::MATH_CLASS));
            $this->assertSame('50/30/20', $weights(InternalDemoScenario::BIOLOGY_CLASS));
            $this->assertSame(
                $this->classLabelled(ProvisionInternalDemoAccount::CLASS_LABEL)->assessment_profile_version_id,
                $this->classLabelled(InternalDemoScenario::SMALL_CLASS)->assessment_profile_version_id,
            );

            // O secundário na escala de 0 a 20; o básico na de 1 a 5.
            $this->assertSame('Escala 0 a 20', $this->classLabelled(InternalDemoScenario::BIOLOGY_CLASS)->profileVersion?->scale?->name);
            $this->assertSame('Escala 1 a 5', $this->classLabelled(InternalDemoScenario::MATH_CLASS)->profileVersion?->scale?->name);

            // Instrumentos variados, dos tipos do sistema.
            $types = Instrument::query()->with('type')->get()->map(fn (Instrument $instrument): string => (string) $instrument->type?->code)->unique()->sort()->values()->all();
            $this->assertSame(['DIAGNOSTIC', 'OBSERVATION', 'PROJECT', 'QUESTION_CLASS', 'TEST', 'WORKSHEET', 'WRITTEN_WORK'], $types);

            // O diagnóstico nunca conta para a classificação; a grelha de observação tem os descritores de cada nível.
            $this->assertFalse((bool) Instrument::query()->whereHas('type', fn ($type) => $type->where('code', 'DIAGNOSTIC'))->sole()->counts_toward_classification);
            $grid = Instrument::query()->whereHas('type', fn ($type) => $type->where('code', 'OBSERVATION'))->sole();
            $this->assertSame(4, $grid->items()->whereNotNull('criterion_note')->count());
        });
    }

    #[Test]
    public function every_student_in_the_organization_is_fictitious_and_numbered_once(): void
    {
        $this->apply();

        $this->inDemo(function (): void {
            $identities = StudentIdentity::query()->get();
            $names = $identities->pluck('display_name')->all();

            $this->assertCount(37, $names);
            $this->assertSame(count($names), count(array_unique($names)));

            foreach ($identities as $identity) {
                $this->assertMatchesRegularExpression('/^Fict[ií]ci[oa] \d+$/u', (string) $identity->display_name);
                $this->assertNull($identity->school_number);
                $this->assertNull($identity->birth_date);
                $this->assertNull($identity->photo_path);
            }

            // A «7.º A» continua com 1 a 6; o cenário alargado continua a numeração.
            $seventhA = $this->classLabelled(ProvisionInternalDemoAccount::CLASS_LABEL);
            $this->assertSame('Fictícia 1', $this->enrollmentAt($seventhA, 1)->student?->identity?->display_name);
            $this->assertSame('Fictícia 7', $this->enrollmentAt($this->classLabelled(InternalDemoScenario::MATH_CLASS), 1)->student?->identity?->display_name);
        });
    }

    #[Test]
    public function it_shows_absences_late_entry_and_not_applicable_never_as_zeros(): void
    {
        $this->apply();

        $this->inDemo(function (): void {
            $states = StudentItemScore::query()->pluck('result_state')->map(fn ($state): string => $state instanceof ResultState ? $state->value : (string) $state)->unique()->all();

            foreach ([ResultState::Assessed, ResultState::Absent, ResultState::AbsentJustified, ResultState::NotApplicable] as $state) {
                $this->assertContains($state->value, $states);
            }

            // Vazio não é zero: só uma célula avaliada tem pontos.
            $this->assertSame(0, StudentItemScore::query()->where('result_state', '!=', ResultState::Assessed->value)->whereNotNull('points_earned')->count());

            // Entrada tardia: o n.º 8 do 5.º B não tem nenhuma célula nos elementos de antes da sua entrada.
            $math = $this->classLabelled(InternalDemoScenario::MATH_CLASS);
            $late = $this->enrollmentAt($math, 8);
            $this->assertTrue((bool) $late->is_late_entry);
            $before = $math->instruments()->whereDate('applied_on', '<', $late->enrolled_on->toDateString())->pluck('id');
            $this->assertGreaterThan(0, $before->count());
            $this->assertSame(0, StudentItemScore::query()->where('enrollment_id', $late->id)->whereIn('instrument_id', $before)->count());
            $this->assertGreaterThan(0, StudentItemScore::query()->where('enrollment_id', $late->id)->count());

            // Desempenhos diferentes: o n.º 1 bem acima do n.º 6 no teste.
            $test = $math->instruments()->where('title', 'like', 'Teste%')->sole();
            $points = fn (int $position): float => (float) StudentItemScore::query()->where('instrument_id', $test->id)->where('enrollment_id', $this->enrollmentAt($math, $position)->id)->sum('points_earned');
            $this->assertGreaterThan(90, $points(1));
            $this->assertLessThan(40, $points(6));
        });
    }

    #[Test]
    public function the_small_class_has_fewer_than_five_students_and_one_in_plnm(): void
    {
        $this->apply();

        $this->inDemo(function (): void {
            $small = $this->classLabelled(InternalDemoScenario::SMALL_CLASS);
            $this->assertLessThan(5, $small->enrollments()->count());

            $plnm = $this->enrollmentAt($small, InternalDemoScenario::PLNM_POSITION);
            $participation = SubjectParticipation::query()->where('enrollment_id', $plnm->id)->sole();
            $this->assertSame(SubjectParticipationReason::AlternativeSubject, $participation->reason);
            $this->assertSame(InternalDemoScenario::PLNM_DETAIL, $participation->reason_detail);

            // Sem notas em Português: fica fora da turma que se lê, e não com zeros.
            $this->assertSame(0, StudentItemScore::query()->where('enrollment_id', $plnm->id)->count());

            // Três com resultado: chega à leitura dos resultados, nunca a uma leitura agregada de cinco.
            $withResults = StudentItemScore::query()->whereIn('instrument_id', $small->instruments()->pluck('id'))->distinct()->count('enrollment_id');
            $this->assertSame(3, $withResults);
            $this->assertGreaterThanOrEqual(ResultsAnalyst::MINIMUM_STUDENTS_WITH_RESULT, $withResults);
            $this->assertLessThan(5, $withResults);
        });
    }

    #[Test]
    public function the_support_class_reuses_students_who_already_exist(): void
    {
        $this->apply();

        $this->inDemo(function (): void {
            $support = $this->classLabelled(InternalDemoScenario::SUPPORT_CLASS);
            $math = $this->classLabelled(InternalDemoScenario::MATH_CLASS);

            $this->assertTrue((bool) $support->is_support_class);
            $this->assertNull($support->assessment_profile_version_id);
            $this->assertSame(count(InternalDemoScenario::SUPPORT_POSITIONS), $support->enrollments()->count());

            $mathStudents = $math->enrollments()->pluck('student_id')->all();
            foreach ($support->enrollments()->get() as $enrollment) {
                $this->assertContains($enrollment->student_id, $mathStudents);
                // Entra a meio do semestre: o apoio não começa no primeiro dia.
                $this->assertTrue((bool) $enrollment->is_late_entry);
            }
        });
    }

    #[Test]
    public function it_records_characterisations_measures_descriptors_and_draft_reports(): void
    {
        $this->apply();

        $this->inDemo(function (): void {
            $schoolClasses = SchoolClass::query()->where('is_support_class', false)->get();

            foreach ($schoolClasses as $class) {
                $report = Report::query()->where('class_id', $class->id)->where('type', ReportType::SchoolClass->value)->sole();
                $this->assertTrue($report->isDraft(), $class->label);
            }

            $studentReport = Report::query()->where('type', ReportType::Student->value)->sole();
            $this->assertTrue($studentReport->isDraft());
            $this->assertSame(InternalDemoScenario::STUDENT_REPORT_TITLE, $studentReport->title);

            $this->assertSame(3, ClassCharacterisation::query()->whereNotNull('summary')->count());
            $this->assertSame(4, EnrollmentCharacterisation::query()->count());

            // A «7.º A» fica como era: sem caracterização nem medidas novas.
            $seventhA = $this->classLabelled(ProvisionInternalDemoAccount::CLASS_LABEL);
            $this->assertSame(0, ClassCharacterisation::query()->where('class_id', $seventhA->id)->count());
            $this->assertSame(0, Intervention::query()->where('class_id', $seventhA->id)->count());

            $measures = Intervention::query()->whereNotNull('support_measure_code')->get();
            $this->assertCount(3, $measures);
            foreach ($measures as $measure) {
                $this->assertNotNull($measure->support_measure_level);
                $this->assertSame(1, $measure->supportMeasures()->count());
            }

            $teacher = $this->demo()->owner ?? $this->fail('Sem conta.');
            $kinds = ReportLibraryEntry::query()->where('user_id', $teacher->id)->pluck('kind')->countBy()->all();
            foreach (DescriptorDimension::cases() as $dimension) {
                $this->assertSame(2, $kinds[$dimension->value] ?? 0, $dimension->value);
            }
        });
    }

    #[Test]
    public function the_ids_the_ai_script_reads_still_point_at_the_seventh_a(): void
    {
        $output = $this->apply();

        $this->inDemo(function () use ($output): void {
            $class = $this->classLabelled(ProvisionInternalDemoAccount::CLASS_LABEL);
            $report = Report::query()->where('class_id', $class->id)->where('title', ProvisionInternalDemoAccount::REPORT_TITLE)->sole();

            $this->assertStringContainsString('turma_ulid='.$class->ulid, $output);
            $this->assertStringContainsString('aluno_ulid='.$this->enrollmentAt($class, 1)->ulid, $output);
            $this->assertStringContainsString('relatorio_ulid='.$report->ulid, $output);
            $this->assertSame(2, $class->instruments()->count());
        });

        $this->assertSame(0, Artisan::call('lapis:demo-account:verify'), Artisan::output());
    }

    #[Test]
    public function running_it_again_creates_nothing_more(): void
    {
        $this->apply();

        $tables = [
            'classes', 'enrollments', 'student_identities', 'students', 'assessment_profiles', 'assessment_profile_versions',
            'instruments', 'instrument_items', 'student_item_scores', 'reports', 'subject_participations',
            'class_characterisations', 'enrollment_characterisations', 'characterisation_revisions',
            'interventions', 'intervention_support_measures', 'report_library_entries', 'audit_events',
        ];
        $counts = fn (): array => array_combine($tables, array_map(fn (string $table): int => DB::table($table)->count(), $tables));
        $before = $counts();

        $output = $this->apply();

        $this->assertSame($before, $counts());
        $this->assertStringNotContainsString('=criado', $output);

        Artisan::call('lapis:demo-account:create');
        $this->assertStringNotContainsString('=criar', Artisan::output());
    }

    #[Test]
    public function the_previous_year_has_two_evaluated_periods_and_stays_out_of_the_current_one(): void
    {
        $this->apply();

        $this->inDemo(function (): void {
            $class = $this->classLabelled(InternalDemoScenario::PREVIOUS_CLASS);
            $years = AcademicYear::query()->get();
            $classifier = app(AcademicYearRetentionClassifier::class);
            $current = $classifier->currentYearFor($years);

            $this->assertSame('2025/2026', $class->academicYear->label);
            $this->assertSame('2026/2027', $current->label);
            $this->assertTrue($classifier->classify($years, $current)->firstOrFail(fn (array $row): bool => $row['year']->is($class->academicYear))['within_retention']);
            // Arquivada: não ocupa o limite de turmas ativas, e continua consultável por quem a leciona.
            $this->assertTrue($class->isArchived());
            $this->assertTrue(Gate::forUser($this->demo()->owner)->allows('view', $class));
            $this->assertTrue(Gate::forUser($this->demo()->owner)->allows('requestAiReading', $class));

            foreach ($class->academicYear->periods()->orderBy('sequence')->get() as $period) {
                $this->assertSame(2, $class->instruments()->where('academic_period_id', $period->id)->count(), $period->label);
            }

            foreach ($class->instruments as $instrument) {
                $this->assertLessThan('2026-09-01', $instrument->applied_on->toDateString());
            }

            $reading = fn (int $position): string => implode(' ', app(BuildResultsEvidence::class)->for($class, $this->enrollmentAt($class, $position))->facts);
            $this->assertStringContainsString('Resultado global: subida consistente dos resultados por momento, ao longo de 3 momentos comparáveis.', $reading(1));
            $this->assertStringContainsString('Resultado global: descida consistente dos resultados por momento, ao longo de 3 momentos comparáveis.', $reading(2));
        });

        $code = Artisan::call('lapis:demo-account:verify');
        $output = Artisan::output();
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('alunos_na_organizacao=37', $output);

        // A organização de demonstração está no Pro, sem limite de turmas nem de alunos ativos.
        foreach (LimitKey::cases() as $key) {
            $this->assertTrue(app(Limits::class)->limitFor($this->demo(), $key)->isUnlimited(), $key->value);
        }
    }

    #[Test]
    public function no_date_is_in_the_future_even_early_in_the_school_year(): void
    {
        // Seis dias depois da abertura: todas as datas do cenário ficam encostadas a hoje.
        $this->travelTo(Carbon::parse('2026-09-20 10:00:00', 'Europe/Lisbon'));
        $this->apply();
        $today = '2026-09-20';

        $this->inDemo(function () use ($today): void {
            foreach (Instrument::query()->pluck('applied_on') as $date) {
                $this->assertLessThanOrEqual($today, Carbon::parse($date)->toDateString());
            }
            foreach (Enrollment::query()->pluck('enrolled_on') as $date) {
                $this->assertLessThanOrEqual($today, Carbon::parse($date)->toDateString());
            }
            foreach (Intervention::query()->pluck('started_on') as $date) {
                $this->assertLessThanOrEqual($today, Carbon::parse($date)->toDateString());
            }
            foreach (SubjectParticipation::query()->pluck('effective_from') as $date) {
                $this->assertLessThanOrEqual($today, Carbon::parse($date)->toDateString());
            }

            // Mesmo assim, ninguém tem célula num elemento anterior à sua entrada.
            foreach (Enrollment::query()->get() as $enrollment) {
                $instruments = Instrument::query()->where('class_id', $enrollment->class_id)->whereDate('applied_on', '<', $enrollment->enrolled_on->toDateString())->pluck('id');
                $this->assertSame(0, StudentItemScore::query()->where('enrollment_id', $enrollment->id)->whereIn('instrument_id', $instruments)->count());
            }
        });
    }

    #[Test]
    public function completed_in_a_later_period_each_class_gets_that_period_element_once(): void
    {
        $this->apply();
        $this->travelTo(Carbon::parse('2027-02-10 10:00:00', 'Europe/Lisbon'));

        $output = $this->apply();
        $this->assertStringContainsString('passo_elementos_matematica_5=criado', $output);
        $this->assertStringContainsString('passo_elementos_biologia_10=criado', $output);
        $this->assertStringContainsString('passo_elementos_turma_pequena=criado', $output);
        $this->assertStringContainsString('passo_turma_matematica_5=existe', $output);

        $this->inDemo(function (): void {
            foreach ([InternalDemoScenario::MATH_CLASS, InternalDemoScenario::BIOLOGY_CLASS, InternalDemoScenario::SMALL_CLASS] as $label) {
                $second = $this->classLabelled($label)->instruments()->whereHas('academicPeriod', fn ($period) => $period->where('sequence', 2))->get();
                $this->assertCount(1, $second, $label);
                $this->assertLessThanOrEqual('2027-02-10', Carbon::parse($second->sole()->applied_on)->toDateString());
            }
        });

        $instruments = DB::table('instruments')->count();
        $this->assertStringNotContainsString('=criado', $this->apply());
        $this->assertSame($instruments, DB::table('instruments')->count());
    }
}
