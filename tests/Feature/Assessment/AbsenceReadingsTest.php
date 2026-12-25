<?php

namespace Tests\Feature\Assessment;

use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\AssessmentMomentOrigin;
use App\Models\ClassificationScope;
use App\Models\Domain;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentType;
use App\Models\Organization;
use App\Models\Report;
use App\Models\ResultState;
use App\Models\Scale;
use App\Models\SchoolClass;
use App\Models\SheetMomentKind;
use App\Models\Subject;
use App\Models\User;
use App\Services\Assessment\ActivateProfileVersion;
use App\Services\Assessment\Analysis\BuildResultsAnalysis;
use App\Services\Assessment\BuildClassStatistics;
use App\Services\Assessment\CaptureEvaluationSheet;
use App\Services\Assessment\InstrumentBuilder;
use App\Services\Assessment\Moments\ConsolidateAssessmentMoment;
use App\Services\Assessment\ProfileBuilder;
use App\Services\Assessment\Progress\BuildStudentProgress;
use App\Services\Assessment\RecordScores;
use App\Services\Reporting\CreateReport;
use App\Services\StudentEnrollmentService;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\InstrumentTypesSeeder;
use Database\Seeders\SystemScalesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * «Faltou» dito por LEITURA (período ou acumulada), e o domínio que só tem perguntas de bónus.
 * Dados fictícios.
 */
class AbsenceReadingsTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private Organization $organization;

    public static function modes(): array
    {
        return ['zero_all' => ['zero_all'], 'exclude_all' => ['exclude_all']];
    }

    /** @return iterable<string, array{string, ResultState}> */
    public static function unclassifiableStates(): iterable
    {
        foreach (['zero_all', 'exclude_all'] as $mode) {
            foreach ([ResultState::Absent, ResultState::AbsentJustified, ResultState::Exempt, ResultState::Annulled, ResultState::NotApplicable] as $state) {
                yield "{$mode} {$state->value}" => [$mode, $state];
            }
        }
    }

    #[Test]
    #[DataProvider('unclassifiableStates')]
    public function um_dominio_so_de_bonus_em_branco_nao_entra_em_recursao(string $mode, ResultState $state): void
    {
        $class = $this->scenario($mode, [['name' => 'Leitura', 'weight' => 80], ['name' => 'Escrita', 'weight' => 20]]);

        $this->asTenant(function () use ($class, $state): void {
            $instrument = $this->instrument($class, $this->period(1), 'T1', '2026-10-15', [
                ['code' => 'Q1', 'points_possible' => 10, 'domains' => $this->domain('Leitura')],
                ['code' => 'B', 'points_possible' => 5, 'is_bonus' => true, 'domains' => $this->domain('Escrita')],
            ], [1 => [[$state, null]], 2 => [[ResultState::Assessed, 8.0]]]);

            $official = app(BuildResultsAnalysis::class)->officialCells($instrument->fresh());

            $this->assertArrayHasKey($this->enrollment($class, 1)->id, $official['students']);
        });
    }

    #[Test]
    #[DataProvider('modes')]
    public function faltar_so_neste_periodo_nao_e_faltar_no_acumulado(string $mode): void
    {
        $this->travelTo(Carbon::parse('2027-04-10 10:00:00'));
        $class = $this->secondSemesterAbsence($mode);

        $this->asTenant(function () use ($class, $mode): void {
            $period = $this->period(2);
            $enrollment = $this->enrollment($class, 1);
            [, $moment] = app(ConsolidateAssessmentMoment::class)->captureAndConsolidate(
                $class, $period, ClassificationScope::Period,
                app(CaptureEvaluationSheet::class)->suggestedLabel($period, SheetMomentKind::Final),
                Carbon::parse('2027-04-01'), $this->teacher, SheetMomentKind::Final, AssessmentMomentOrigin::ClassificationPublish,
            );
            $reports = app(CreateReport::class);

            $students = [
                'vivo' => $reports->forStudent($enrollment, $this->teacher, $period),
                'momento' => $reports->forStudent($enrollment, $this->teacher, $period, moment: $moment->fresh()),
            ];

            foreach ($students as $label => $report) {
                $text = $this->textOf($report);
                $this->assertStringContainsString($mode === 'zero_all' ? '40%' : '80%', $text, $label);
                $this->assertStringContainsString('Neste período, o aluno faltou', $text, $label);
                $this->assertStringNotContainsString('aos elementos de avaliação considerados', $text, $label);
                $this->assertStringNotContainsString('em síntese, o aluno faltou', mb_strtolower($text), $label);
                $this->assertDoesNotMatchRegularExpression('/Em síntese,[^.]*faltou/u', $text, $label);

                if ($mode === 'exclude_all') {
                    // Sem resultado neste período, não há «este resultado» de que a cobertura parcial fale.
                    $this->assertStringNotContainsString('Este resultado assenta em parte dos instrumentos previstos', $text, $label);
                }
            }

            $classes = [
                'vivo' => $reports->forClass($class, $this->teacher, $period),
                'momento' => $reports->forClass($class, $this->teacher, $period, moment: $moment->fresh()),
            ];

            foreach ($classes as $label => $report) {
                $text = $this->textOf($report);
                $this->assertStringContainsString(
                    $mode === 'zero_all' ? 'entra na média deste período com 0%' : 'mas entra na Média Ponderada Acumulada',
                    $text,
                    $label,
                );
                $this->assertStringNotContainsString('pelo que não entra nas médias apresentadas', $text, $label);
            }

            $progress = app(BuildStudentProgress::class)->for($class, $enrollment);
            $this->assertArrayNotHasKey('full_absence', $progress['headline']);
            $this->assertSame('absent', $progress['recentInstruments'][0]['full_absence']);
        });
    }

    #[Test]
    #[DataProvider('modes')]
    public function faltar_o_ano_inteiro_diz_se_na_evolucao_do_aluno(string $mode): void
    {
        $class = $this->scenario($mode, [['name' => 'Leitura', 'weight' => 100]]);

        $this->asTenant(function () use ($class): void {
            $this->instrument($class, $this->period(1), 'T1', '2026-10-15', [
                ['code' => 'Q1', 'points_possible' => 10, 'domains' => $this->domain('Leitura')],
            ], [1 => [[ResultState::Absent, null]], 2 => [[ResultState::Assessed, 8.0]]]);

            $progress = app(BuildStudentProgress::class)->for($class, $this->enrollment($class, 1));

            $this->assertSame('absent', $progress['headline']['full_absence']);
            $this->assertSame('absent', $progress['domains']['rows'][0]['full_absence']);
            $this->assertSame('absent', $progress['moments'][0]['full_absence']);
            $this->assertSame('absent', $progress['recentInstruments'][0]['full_absence']);
        });
    }

    /**
     * Revisão de 4fcda43b: na leitura acumulada com `exclude_all`, um aluno SEM registos no
     * 1.º semestre e que faltou a tudo no 2.º não faltou na leitura principal (o 1.º está vazio,
     * não em falta) — não entrava em frase de falta nenhuma, mas era descontado do «ainda sem
     * resultado apurado». Ficava fora de todas as frases. Todo o aluno sem resultado tem de estar
     * em exatamente UMA: a da falta ou a do «ainda sem resultado».
     */
    #[Test]
    #[DataProvider('modes')]
    public function todo_o_aluno_sem_resultado_esta_numa_so_frase_do_relatorio_da_turma(string $mode): void
    {
        $this->travelTo(Carbon::parse('2027-04-10 10:00:00'));
        $class = $this->scenario($mode, [['name' => 'Leitura', 'weight' => 100]], 3);

        $this->asTenant(function () use ($class, $mode): void {
            $items = [['code' => 'Q1', 'points_possible' => 10, 'domains' => $this->domain('Leitura')]];
            $ok = [[ResultState::Assessed, 8.0]];
            $absent = [[ResultState::Absent, null]];
            // 1: nada no 1.º semestre, faltou a tudo no 2.º · 2: avaliado · 3: faltou o ano inteiro.
            $this->instrument($class, $this->period(1), 'T1', '2026-10-15', $items, [2 => $ok, 3 => $absent]);
            $this->instrument($class, $this->period(2), 'T2', '2027-03-15', $items, [1 => $absent, 2 => $ok, 3 => $absent]);

            foreach ([1, 2] as $sequence) {
                $period = $this->period($sequence);
                $statistics = app(BuildClassStatistics::class)->for($class, $period);
                $summary = $statistics['summary'];
                $text = $this->textOf(app(CreateReport::class)->forClass($class, $this->teacher, $period));
                $label = "{$mode} · período {$sequence}";

                preg_match_all('/(\d+) alunos? (?:faltou|faltaram) no [^.:]*? e não (?:tem|têm) resultado/u', $text, $absentWithout);
                preg_match_all('/(\d+) alunos? não (?:tem|têm) ainda resultado apurado/u', $text, $stillWithout);
                $absentTotal = array_sum(array_map('intval', $absentWithout[1]));
                $stillTotal = array_sum(array_map('intval', $stillWithout[1]));

                // As contas das frases somam exatamente os alunos sem resultado: nem zero frases, nem duas.
                $this->assertSame((int) $summary['students_without_result'], $absentTotal + $stillTotal, $label.': '.$text);

                if ($mode === 'exclude_all' && $sequence === 2) {
                    $this->assertSame('accumulated', $statistics['primary']['kind'], $label);
                    $this->assertSame(2, (int) $summary['students_without_result'], $label);
                    $this->assertSame(1, (int) $summary['students_with_result'], $label);
                    $this->assertStringContainsString('1 aluno faltou no', $text, $label);
                    $this->assertStringContainsString('1 aluno não tem ainda resultado apurado', $text, $label);
                }
            }
        });
    }

    private function secondSemesterAbsence(string $mode): SchoolClass
    {
        $class = $this->scenario($mode, [['name' => 'Leitura', 'weight' => 100]]);

        $this->asTenant(function () use ($class): void {
            $items = [['code' => 'Q1', 'points_possible' => 10, 'domains' => $this->domain('Leitura')]];
            $ok = [[ResultState::Assessed, 8.0]];
            $this->instrument($class, $this->period(1), 'T1', '2026-10-15', $items, [1 => $ok, 2 => $ok]);
            $this->instrument($class, $this->period(2), 'T2', '2027-03-15', $items, [1 => [[ResultState::Absent, null]], 2 => $ok]);
        });

        return $class;
    }

    /** @param  list<array{name: string, weight: int}>  $domains */
    private function scenario(string $mode, array $domains, int $students = 2): SchoolClass
    {
        $this->teacher = User::factory()->create();
        $this->organization = $this->teacher->personalOrganization();
        $this->seed(SystemScalesSeeder::class);
        $this->seed(InstrumentTypesSeeder::class);

        return $this->asTenant(function () use ($mode, $domains, $students): SchoolClass {
            $year = AcademicYear::create(['label' => '2026/2027', 'starts_on' => '2026-09-14', 'ends_on' => '2027-06-30', 'status' => 'active', 'country_code' => 'PT']);
            $year->periods()->create(['label' => '1.º Semestre', 'kind' => 'term', 'sequence' => 1, 'starts_on' => '2026-09-14', 'ends_on' => '2027-01-29', 'status' => 'open']);
            $year->periods()->create(['label' => '2.º Semestre', 'kind' => 'term', 'sequence' => 2, 'starts_on' => '2027-02-01', 'ends_on' => '2027-06-30', 'status' => 'open']);
            $subject = Subject::factory()->recycle($this->organization)->create(['name' => 'Matemática']);
            $profile = app(ProfileBuilder::class)->create(
                ['academic_year_id' => $year->id, 'subject_id' => $subject->id, 'name' => 'Perfil fictício', 'description' => 'B2'],
                Scale::where('name', 'Escala 1 a 5')->firstOrFail()->id, $domains, ['8.º'],
            );
            $version = app(ActivateProfileVersion::class)->activate($profile->draftVersion(), $this->teacher);
            DB::table('assessment_profile_versions')->update(['absence_mode' => $mode]);
            $class = SchoolClass::create([
                'academic_year_id' => $year->id, 'subject_id' => $subject->id, 'label' => '8.º Z',
                'grade_level' => '8.º', 'status' => 'active', 'assessment_profile_version_id' => $version->id,
            ]);
            $class->teachers()->attach($this->teacher, ['role' => 'owner']);

            foreach (range(1, $students) as $number) {
                app(StudentEnrollmentService::class)->enrollNew($class, ['name' => "Ficticio {$number}", 'class_number' => $number, 'enrolled_on' => '2026-09-14']);
            }

            return $class;
        });
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<int, list<array{ResultState, float|null}>>  $marks  por número de aluno, pela ordem das questões
     */
    private function instrument(SchoolClass $class, AcademicPeriod $period, string $title, string $date, array $items, array $marks): Instrument
    {
        $instrument = app(InstrumentBuilder::class)->create($class, [
            'academic_period_id' => $period->id, 'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
            'title' => $title, 'applied_on' => $date, 'status' => 'in_correction',
            'counts_toward_classification' => true, 'purpose' => 'summative', 'total_points' => 10,
        ], $items);
        $ids = $instrument->items()->orderBy('sequence')->get()->values();
        $cells = [];

        foreach ($marks as $number => $row) {
            foreach ($row as $position => [$state, $points]) {
                $cells[] = [
                    'enrollment_id' => $this->enrollment($class, $number)->id,
                    'instrument_item_id' => $ids[$position]->id,
                    'result_state' => $state->value,
                    ...($points === null ? [] : ['points_earned' => $points]),
                ];
            }
        }

        app(RecordScores::class)->save($instrument, $cells, $this->teacher);

        return $instrument;
    }

    /** @return list<array{domain_id: int, allocation_percent: int}> */
    private function domain(string $name): array
    {
        return [['domain_id' => Domain::where('name', $name)->firstOrFail()->id, 'allocation_percent' => 100]];
    }

    private function period(int $sequence): AcademicPeriod
    {
        return AcademicPeriod::where('sequence', $sequence)->firstOrFail();
    }

    private function enrollment(SchoolClass $class, int $number): Enrollment
    {
        return $class->enrollments()->where('class_number', $number)->firstOrFail();
    }

    private function textOf(Report $report): string
    {
        return $report->sections()->get()
            ->map(fn ($section): string => trim(preg_replace('/\s+/', ' ', strip_tags((string) $section->body))))
            ->implode(' | ');
    }

    private function asTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->organization, $callback);
    }
}
