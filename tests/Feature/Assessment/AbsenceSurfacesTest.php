<?php

namespace Tests\Feature\Assessment;

use App\Domain\Assessment\CalculationEngine;
use App\Domain\Assessment\CalculationOutcome;
use App\Domain\Assessment\CalculationRule;
use App\Models\AcademicYear;
use App\Models\AssessmentMomentOrigin;
use App\Models\Classification;
use App\Models\ClassificationScope;
use App\Models\Domain;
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
use App\Services\Assessment\AccumulatedBreakdown;
use App\Services\Assessment\ActivateProfileVersion;
use App\Services\Assessment\Analysis\BuildResultsAnalysis;
use App\Services\Assessment\BuildClassStatistics;
use App\Services\Assessment\BuildClassSynopsis;
use App\Services\Assessment\BuildEvaluationSheet;
use App\Services\Assessment\CaptureEvaluationSheet;
use App\Services\Assessment\ClassResultsCalculator;
use App\Services\Assessment\ConfirmClassification;
use App\Services\Assessment\ContinuousAssessment;
use App\Services\Assessment\CoverageExplanation;
use App\Services\Assessment\Export\ClassSynopsisExport;
use App\Services\Assessment\Export\EvaluationSheetCsvWriter;
use App\Services\Assessment\Export\EvaluationSheetDocument;
use App\Services\Assessment\Export\EvaluationSheetXlsxWriter;
use App\Services\Assessment\Export\LiveEvaluationSheet;
use App\Services\Assessment\InstrumentBuilder;
use App\Services\Assessment\InstrumentItemAnalysis;
use App\Services\Assessment\Moments\ConsolidateAssessmentMoment;
use App\Services\Assessment\ProfileBuilder;
use App\Services\Assessment\ProposeClassifications;
use App\Services\Assessment\RecordScores;
use App\Services\Assessment\WriteInstrumentResults;
use App\Services\Export\ContinuousResultsSource;
use App\Services\Export\InovarCodeResolver;
use App\Services\Reporting\ClassDocuments\EvaluationSheetGrid;
use App\Services\Reporting\ClassDocuments\EvaluationSheetGridOptions;
use App\Services\Reporting\ClassDocuments\InstrumentGrid;
use App\Services\Reporting\ClassDocuments\InstrumentGridOptions;
use App\Services\Reporting\CreateReport;
use App\Services\StudentEnrollmentService;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\InstrumentTypesSeeder;
use Database\Seeders\SystemScalesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\Assessment\CalculationEngineV11;
use Tests\TestCase;

/**
 * Ausência integral nas superfícies (DEC-RESP-20261224-G): o estado de participação («Faltou») e o
 * resultado da regra são duas coisas. Uma turma fictícia, um elemento, duas questões normais de 10 e
 * um bónus de 5, um aluno por situação, nos quatro modos de faltas.
 */
class AbsenceSurfacesTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private Organization $organization;

    private const CASES = [
        1 => 'falta_total', 2 => 'falta_total_bonus', 3 => 'falta_parcial', 4 => 'falta_parcial_bonus',
        5 => 'justificada_total', 6 => 'em_branco', 7 => 'dispensa', 8 => 'anulada', 9 => 'nao_aplicavel',
        10 => 'sem_registo', 11 => 'falta_mais_dispensa', 12 => 'falta_mais_na', 13 => 'falta_mais_anulada',
        14 => 'falta_mais_branco',
    ];

    private function scenario(): void
    {
        $this->teacher = User::factory()->create();
        $this->organization = $this->teacher->personalOrganization();
        $this->seed(SystemScalesSeeder::class);
        $this->seed(InstrumentTypesSeeder::class);

        $this->asTenant(function (): void {
            $year = AcademicYear::create([
                'label' => '2026/2027', 'starts_on' => '2026-09-14', 'ends_on' => '2027-06-30',
                'status' => 'active', 'country_code' => 'PT',
            ]);
            $year->periods()->create([
                'label' => '1.º Período', 'kind' => 'term', 'sequence' => 1,
                'starts_on' => '2026-09-14', 'ends_on' => '2026-12-19', 'status' => 'open',
            ]);
            $subject = Subject::factory()->recycle($this->organization)->create(['name' => 'Matemática']);
            $profile = app(ProfileBuilder::class)->create(
                ['academic_year_id' => $year->id, 'subject_id' => $subject->id, 'name' => 'Perfil fictício', 'description' => 'B2'],
                Scale::where('name', 'Escala 1 a 5')->firstOrFail()->id,
                [['name' => 'Leitura', 'weight' => 100]],
                ['8.º'],
            );
            $version = app(ActivateProfileVersion::class)->activate($profile->draftVersion(), $this->teacher);
            $class = SchoolClass::create([
                'academic_year_id' => $year->id, 'subject_id' => $subject->id, 'label' => '8.º Z',
                'grade_level' => '8.º', 'status' => 'active', 'assessment_profile_version_id' => $version->id,
            ]);
            $class->teachers()->attach($this->teacher, ['role' => 'owner']);
            foreach (array_keys(self::CASES) as $n) {
                app(StudentEnrollmentService::class)->enrollNew($class, ['name' => "Ficticio {$n}", 'class_number' => $n, 'enrolled_on' => '2026-09-14']);
            }

            $domain = Domain::where('name', 'Leitura')->firstOrFail();
            $allocation = [['domain_id' => $domain->id, 'allocation_percent' => 100]];
            $instrument = app(InstrumentBuilder::class)->create($class, [
                'academic_period_id' => $year->periods()->firstOrFail()->id,
                'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
                'title' => 'Teste B2', 'applied_on' => '2026-10-15', 'status' => 'in_correction',
                'counts_toward_classification' => true, 'purpose' => 'summative', 'total_points' => 20,
            ], [
                ['code' => 'Q1', 'points_possible' => 10, 'domains' => $allocation],
                ['code' => 'Q2', 'points_possible' => 10, 'domains' => $allocation],
                ['code' => 'B', 'points_possible' => 5, 'domains' => $allocation, 'is_bonus' => true],
            ]);

            $a = [ResultState::Absent, null];
            $j = [ResultState::AbsentJustified, null];
            $z = [ResultState::Assessed, 0.0];
            $ok = [ResultState::Assessed, 8.0];
            $ex = [ResultState::Exempt, null];
            $na = [ResultState::NotApplicable, null];
            $an = [ResultState::Annulled, null];
            $bonus = [ResultState::Assessed, 5.0];
            $marks = [
                1 => [$a, $a, null], 2 => [$a, $a, $bonus], 3 => [$ok, $a, null], 4 => [$ok, $a, $bonus],
                5 => [$j, $j, null], 6 => [$z, $z, null], 7 => [$ex, $ex, null], 8 => [$an, $an, null],
                9 => [$na, $na, null], 10 => [null, null, null], 11 => [$a, $ex, null], 12 => [$a, $na, null],
                13 => [$a, $an, null], 14 => [$a, $z, null],
            ];

            $items = $instrument->items()->orderBy('sequence')->get()->values();
            $enrollments = $class->enrollments()->get()->keyBy('class_number');
            $cells = [];
            foreach ($marks as $number => $row) {
                foreach ($row as $position => $mark) {
                    if ($mark === null) {
                        continue;
                    }
                    $cells[] = [
                        'enrollment_id' => $enrollments[$number]->id,
                        'instrument_item_id' => $items[$position]->id,
                        'result_state' => $mark[0]->value,
                        ...($mark[1] === null ? [] : ['points_earned' => $mark[1]]),
                    ];
                }
            }
            app(RecordScores::class)->save($instrument, $cells, $this->teacher);
        });
    }

    private function asTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->organization, $callback);
    }

    private function absenceMode(string $mode): void
    {
        DB::table('assessment_profile_versions')->update(['absence_mode' => $mode]);
    }

    /** @return array<string, array<string, mixed>> */
    private function matrix(): array
    {
        return $this->asTenant(function (): array {
            $class = SchoolClass::where('label', '8.º Z')->firstOrFail();
            $period = $class->academicYear->periods()->firstOrFail();
            $instrument = Instrument::where('title', 'Teste B2')->firstOrFail();
            $domain = Domain::where('name', 'Leitura')->firstOrFail();
            $enrollments = $class->enrollments()->get()->keyBy('class_number');

            app(ProposeClassifications::class)->forPeriod($class, $period);

            $sheet = app(BuildEvaluationSheet::class)->for($class, $period, ClassificationScope::Period, withElements: true);
            $accumulated = app(BuildEvaluationSheet::class)->for($class, $period, ClassificationScope::Accumulated);
            $live = app(LiveEvaluationSheet::class)->for($class, $period)['document'];
            $csv = preg_split('/\r?\n/', app(EvaluationSheetCsvWriter::class)->write($live));
            $sheetPdf = app(EvaluationSheetGrid::class)->build($live, new EvaluationSheetGridOptions);
            $elementPdf = app(InstrumentGrid::class)->build($instrument, new InstrumentGridOptions);
            $results = app(BuildResultsAnalysis::class)->officialCells($instrument->fresh());
            $inovar = (new ContinuousResultsSource(
                $class, $period, app(ClassResultsCalculator::class), app(CoverageExplanation::class),
                app(ContinuousAssessment::class), app(InovarCodeResolver::class),
            ))->cells();
            $statistics = app(BuildClassStatistics::class)->for($class, $period);
            $synopsis = app(BuildClassSynopsis::class)->for($class);
            $this->files($class, $period, $instrument, $live, $sheetPdf, $synopsis);

            $matrix = [];
            foreach (self::CASES as $number => $case) {
                $id = $enrollments[$number]->id;
                $row = collect($sheet['students'])->firstWhere('enrollment_id', $id);
                $acc = collect($accumulated['students'])->firstWhere('enrollment_id', $id);
                $stat = collect($statistics['students'])->firstWhere('enrollment_id', $id);
                $breakdown = app(AccumulatedBreakdown::class)->for($class, $period, $enrollments[$number], $domain->id);
                $report = app(CreateReport::class)->forStudent($enrollments[$number], $this->teacher, $period);
                $bodies = [];
                foreach ($report->sections()->get() as $section) {
                    $key = $section->key instanceof \BackedEnum ? $section->key->value : (string) $section->key;
                    if (str_contains($key, 'classification') || str_contains($key, 'domain') || str_contains($key, 'synthesis')) {
                        $bodies[$key] = trim(preg_replace('/\s+/', ' ', strip_tags((string) $section->body)));
                    }
                }
                $pdfRow = fn (array $grid): array => array_map(
                    fn (array $cell) => $cell['text'] ?? null,
                    collect($grid['blocks'][0]['rows'])->first(fn (array $r) => (string) $r['number'] === (string) $number)['cells'],
                );

                $matrix[$case] = [
                    'sheet_absence' => $row['overall']['full_absence'] ?? null,
                    'domain_absence' => $row['domains'][0]['full_absence'] ?? null,
                    'element_absence' => $row['domains'][0]['elements'][0]['full_absence'] ?? null,
                    'accumulated_absence' => $acc['overall']['full_absence'] ?? null,
                    'breakdown_absence' => $breakdown['total']['full_absence'] ?? null,
                    'statistics_absence' => $stat['primary_full_absence'] ?? null,
                    'results_absence' => $results['students'][$id]['full_absence'] ?? null,
                    'synopsis' => collect($synopsis['students'])->firstWhere('enrollment_id', $id),
                    'pauta' => [
                        'normalized' => $row['overall']['normalized_value'],
                        'scale_value' => $row['overall']['scale_value'],
                        'level' => $row['overall']['scale_level_code'],
                        'coverage_warning' => $row['overall']['has_coverage_warning'],
                        'absence_notes' => array_column($row['coverage']['absences'], 'reason'),
                        'element_reasons' => array_column($row['domains'][0]['elements'][0]['reasons'] ?? [], 'reason'),
                        'element_counted' => $row['domains'][0]['elements'][0]['counted'] ?? null,
                        'proposed_value' => $row['classification']['proposed_value'] ?? null,
                        'participation_key' => array_key_exists('participation', $row),
                    ],
                    'acumulado' => $acc['overall']['normalized_value'],
                    'acumulado_detalhe' => [
                        'total' => $breakdown['total']['normalized_value'],
                        'elements' => array_values(array_unique(array_column($breakdown['elements'], 'state_label'))),
                        'excluded' => array_values(array_unique(array_column($breakdown['excluded'], 'reason_label'))),
                    ],
                    'estatistica' => $stat['period']['weighted_average'] ?? ($stat['weighted_average'] ?? null),
                    'csv' => collect($csv)->first(fn (string $line) => preg_match('/Ficticio '.$number.'\b/', $line) === 1),
                    'pdf_pauta' => $pdfRow($sheetPdf),
                    'pdf_elemento' => $pdfRow($elementPdf),
                    'resultados' => [
                        'status' => $results['students'][$id]['status_label'] ?? null,
                        'global' => $results['students'][$id]['global']['value'] ?? null,
                    ],
                    'inovar' => collect($inovar)->filter(fn (array $cell) => ($cell['enrollment_id'] ?? null) === $id)->values()->all(),
                    'relatorio' => $bodies,
                ];
            }

            return $matrix;
        });
    }

    /** @var array<string, mixed> o que saiu nos ficheiros da turma inteira */
    private array $files = [];

    private function files(SchoolClass $class, mixed $period, Instrument $instrument, mixed $live, array $sheetPdf, array $synopsis): void
    {
        $xlsx = function (string $bytes): array {
            $path = tempnam(storage_path('framework/testing'), 'b2');
            file_put_contents($path, $bytes);
            $book = IOFactory::load($path);
            $sheets = [];

            foreach ($book->getAllSheets() as $sheet) {
                $sheets[$sheet->getTitle()] = $sheet->toArray(null, false, false, false);
            }

            unlink($path);

            return $sheets;
        };

        $results = storage_path('framework/testing/b2-resultados.xlsx');
        app(WriteInstrumentResults::class)->write($instrument, $results);

        $this->files = [
            'sheet_columns' => array_column($sheetPdf['blocks'][count($sheetPdf['blocks']) - 1]['columns'], 'kind'),
            'sheet_xlsx' => $xlsx(app(EvaluationSheetXlsxWriter::class)->write($live))['Pauta'],
            'results_xlsx' => $xlsx((string) file_get_contents($results))['Resultados'],
            'synopsis_xlsx' => $xlsx(app(ClassSynopsisExport::class)->build($class)['bytes']),
            'class_report' => $this->reportText(app(CreateReport::class)->forClass($class, $this->teacher, $period)),
            'item_analysis' => app(InstrumentItemAnalysis::class)->forInstrument($instrument->fresh()),
        ];

        unlink($results);
    }

    private function reportText(Report $report): string
    {
        return $report->sections()->get()->map(fn ($section): string => trim(preg_replace('/\s+/', ' ', strip_tags((string) $section->body))))->implode(' | ');
    }

    public static function modes(): array
    {
        return [['zero_all'], ['exclude_all'], ['zero_unjustified_only'], ['exclude_all_warn']];
    }

    #[Test]
    #[DataProvider('modes')]
    public function cada_superficie_diz_faltou_so_a_quem_faltou_a_tudo_sem_mudar_numeros(string $mode): void
    {
        $this->scenario();
        $this->absenceMode($mode);
        $matrix = $this->matrix();

        $zeroAbsent = in_array($mode, ['zero_all', 'zero_unjustified_only'], true);
        $zeroJustified = $mode === 'zero_all';

        // Faltaram a tudo, com e sem bónus, e com dispensa, «não aplicável» ou anulada à mistura.
        foreach (['falta_total', 'falta_total_bonus', 'falta_mais_dispensa', 'falta_mais_na', 'falta_mais_anulada', 'justificada_total'] as $case) {
            $row = $matrix[$case];
            $justified = $case === 'justificada_total';
            $zero = $justified ? $zeroJustified : $zeroAbsent;
            $state = $justified ? 'absent_justified' : 'absent';

            foreach (['sheet_absence', 'domain_absence', 'element_absence', 'accumulated_absence', 'breakdown_absence', 'statistics_absence', 'results_absence'] as $key) {
                $this->assertSame($state, $row[$key], "{$case} {$key}");
            }

            // O número é o do motor, inalterado.
            $this->assertSame($zero ? '0.000000' : null, $row['pauta']['normalized'], $case);
            $this->assertSame($zero ? '0.000000' : null, $row['acumulado'], $case);

            // Resultados do elemento e PDF do elemento: «Faltou · 0%» ou «Faltou».
            $this->assertSame('Faltou', $row['resultados']['status'], $case);
            $this->assertContains($zero ? 'Faltou · 0,0 %' : 'Faltou', array_map(fn ($text) => str_replace('%', ' %', str_replace(' %', '%', (string) $text)), $row['pdf_elemento']), $case);
            $this->assertNotContains('5/20', $row['pdf_elemento'], $case);

            // PDF da pauta e CSV: estado em coluna própria; o número fica número.
            $this->assertContains('Faltou', $row['pdf_pauta'], $case);
            $this->assertStringEndsWith(';Faltou', $row['csv'], $case);

            // Quadro Síntese, no momento formal.
            $formal = collect($row['synopsis']['moments'])->first(fn (array $moment) => $moment['available']);
            $this->assertSame($state, $formal['overall']['full_absence'], $case);
            $this->assertSame('Faltou', $row['synopsis']['elements'][0]['state_label'], $case);

            $report = implode(' ', $row['relatorio']);
            $this->assertStringContainsString('faltou', $report, $case);
            $this->assertStringNotContainsString('não existe informação suficiente', $report, $case);
        }

        // Falta parcial, em branco, dispensa, anulação, sem registo, não aplicável e falta com uma
        // resposta em branco: ninguém «faltou».
        foreach (['falta_parcial', 'falta_parcial_bonus', 'em_branco', 'dispensa', 'anulada', 'nao_aplicavel', 'sem_registo', 'falta_mais_branco'] as $case) {
            $row = $matrix[$case];

            foreach (['sheet_absence', 'domain_absence', 'element_absence', 'accumulated_absence', 'breakdown_absence', 'statistics_absence', 'results_absence'] as $key) {
                $this->assertNull($row[$key], "{$case} {$key}");
            }

            $this->assertStringNotContainsString('Faltou', json_encode([$row['resultados'], $row['pdf_pauta'], $row['pdf_elemento'], $row['csv']], JSON_UNESCAPED_UNICODE), $case);
            $this->assertStringNotContainsString('faltou', implode(' ', $row['relatorio']), $case);
        }

        // Cada estado continua a dizer o seu nome, mesmo com a célula de bónus em branco.
        $this->assertSame('Dispensado', $matrix['dispensa']['resultados']['status']);
        $this->assertSame('Anulado', $matrix['anulada']['resultados']['status']);
        $this->assertSame('Não aplicável', $matrix['nao_aplicavel']['resultados']['status']);
        $this->assertSame('Por avaliar', $matrix['sem_registo']['resultados']['status']);
        $this->assertSame('0.000000', $matrix['em_branco']['pauta']['normalized']);

        // Os ficheiros da turma.
        $this->assertContains('participation', $this->files['sheet_columns']);

        foreach (['sheet_xlsx', 'results_xlsx'] as $file) {
            $cells = collect($this->files[$file])->flatten();
            $this->assertContains('Participação', $cells->all(), $file);
            $this->assertContains('Faltou', $cells->all(), $file);
        }

        $synopsisCells = collect($this->files['synopsis_xlsx'])->flatten();
        $this->assertContains('Participação', $synopsisCells->all());
        $this->assertNotEmpty($synopsisCells->filter(fn ($cell) => is_string($cell) && str_starts_with($cell, 'Faltou')));

        $counted = 0;
        $without = 0;

        foreach (['falta_total', 'falta_total_bonus', 'falta_mais_dispensa', 'falta_mais_na', 'falta_mais_anulada', 'justificada_total'] as $case) {
            $matrix[$case]['pauta']['normalized'] === null ? $without++ : $counted++;
        }

        if ($counted > 0) {
            $this->assertStringContainsString("{$counted} alunos faltaram e entram nas médias com 0%", $this->files['class_report']);
        }

        if ($without === 1) {
            $this->assertStringContainsString('1 aluno faltou no', $this->files['class_report']);
        } elseif ($without > 1) {
            $this->assertStringContainsString("{$without} alunos faltaram no", $this->files['class_report']);
        }

        // Análise por questão: o bónus em branco de quem faltou a tudo não está «por avaliar», nem o de
        // quem não tem nenhuma questão normal com pontos possíveis (dispensa, anulada, não aplicável:
        // DEC-G.4) — esses três dizem-se «não aplicável».
        $bonus = collect($this->files['item_analysis']['questions'])->firstWhere('is_bonus', true);
        $this->assertSame(4, $bonus['pending']);
        $this->assertSame(3, $bonus['not_applicable']);
    }

    #[Test]
    public function quem_faltou_a_um_elemento_e_fez_outro_so_faltou_nesse(): void
    {
        $this->scenario();
        $this->absenceMode('zero_all');

        $this->asTenant(function (): void {
            $class = SchoolClass::where('label', '8.º Z')->firstOrFail();
            $period = $class->academicYear->periods()->firstOrFail();
            $first = Instrument::where('title', 'Teste B2')->firstOrFail();
            $domain = Domain::where('name', 'Leitura')->firstOrFail();
            $second = app(InstrumentBuilder::class)->create($class, [
                'academic_period_id' => $period->id,
                'instrument_type_id' => $first->instrument_type_id,
                'title' => 'Segundo', 'applied_on' => '2026-11-15', 'status' => 'in_correction',
                'counts_toward_classification' => true, 'purpose' => 'summative', 'total_points' => 10,
            ], [['code' => 'Q1', 'points_possible' => 10, 'domains' => [['domain_id' => $domain->id, 'allocation_percent' => 100]]]]);
            $enrollment = $class->enrollments()->where('class_number', 1)->firstOrFail();
            app(RecordScores::class)->save($second, [[
                'enrollment_id' => $enrollment->id,
                'instrument_item_id' => $second->items()->firstOrFail()->id,
                'result_state' => ResultState::Assessed->value,
                'points_earned' => 8,
            ]], $this->teacher);

            $row = collect(app(BuildEvaluationSheet::class)->for($class, $period, withElements: true)['students'])
                ->firstWhere('enrollment_id', $enrollment->id);

            $this->assertArrayNotHasKey('full_absence', $row['overall']);
            $this->assertArrayNotHasKey('full_absence', $row['domains'][0]);
            $elements = collect($row['domains'][0]['elements'])->keyBy('title');
            $this->assertSame('absent', $elements['Teste B2']['full_absence']);
            $this->assertArrayNotHasKey('full_absence', $elements['Segundo']);
        });
    }

    #[Test]
    public function um_momento_consolidado_com_a_1_1_nao_e_recalculado_ao_ser_visto(): void
    {
        $this->travelTo(Carbon::parse('2027-01-10 10:00:00'));
        $this->scenario();
        $this->absenceMode('zero_all');

        $this->asTenant(function (): void {
            $class = SchoolClass::where('label', '8.º Z')->firstOrFail();
            $period = $class->academicYear->periods()->firstOrFail();
            $enrollment = $class->enrollments()->where('class_number', 2)->firstOrFail();

            app()->instance(CalculationEngine::class, new class extends CalculationEngine
            {
                public function calculate(array $scores, array $domainWeights, CalculationRule $rule, array $scaleBands = []): CalculationOutcome
                {
                    return (new CalculationEngineV11)->calculate($scores, $domainWeights, $rule, $scaleBands);
                }
            });
            app(ProposeClassifications::class)->forPeriod($class, $period);
            $find = fn () => Classification::query()->where('enrollment_id', $enrollment->id)->where('scope', ClassificationScope::Period)->firstOrFail();
            app(ConfirmClassification::class)->confirm($find(), $this->teacher);
            $sheets = app(CaptureEvaluationSheet::class);
            [, $moment] = app(ConsolidateAssessmentMoment::class)->captureAndConsolidate(
                $class, $period, ClassificationScope::Period, $sheets->suggestedLabel($period, SheetMomentKind::Final),
                Carbon::parse('2026-12-18'), $this->teacher, SheetMomentKind::Final, AssessmentMomentOrigin::ClassificationPublish,
            );
            $row = fn () => collect($moment->fresh()->periodSheet->payload['students'])->firstWhere('enrollment_id', $enrollment->id);
            $hash = $moment->fresh()->periodSheet->payload_hash;
            $before = [$find()->proposed_value, $find()->final_value, $find()->snapshot->payload_hash, $row()['overall']['normalized_value']];

            // De volta ao motor 1.2 (o desta PR): ver tudo outra vez.
            app()->forgetInstance(CalculationEngine::class);
            app()->forgetInstance(BuildEvaluationSheet::class);
            app()->forgetInstance(ClassResultsCalculator::class);
            app()->forgetInstance(ProposeClassifications::class);
            $live = collect(app(BuildEvaluationSheet::class)->for($class, $period)['students'])->firstWhere('enrollment_id', $enrollment->id);
            app(ProposeClassifications::class)->forPeriod($class, $period);
            $after = [$find()->proposed_value, $find()->final_value, $find()->snapshot->payload_hash, $row()['overall']['normalized_value']];

            $this->assertSame($before, $after);
            $this->assertSame($hash, $moment->fresh()->periodSheet->payload_hash);
            $this->assertSame('25.000000', $row()['overall']['normalized_value']);
            $this->assertSame('0.000000', $live['overall']['normalized_value']);
            $this->assertSame('absent', $live['overall']['full_absence']);

            // Uma pauta guardada antes desta regra não traz a chave e não a ganha ao ser lida.
            $export = $moment->fresh()->periodSheet;
            $payload = $export->payload;

            foreach ($payload['students'] as &$student) {
                unset($student['overall']['full_absence']);

                foreach ($student['domains'] as &$domainRow) {
                    unset($domainRow['full_absence']);
                }
                unset($domainRow);
            }
            unset($student);

            $export->payload = $payload;
            $document = EvaluationSheetDocument::fromSnapshot($export);
            $this->assertFalse($document->hasFullAbsence());
            $this->assertStringNotContainsString('Participação', app(EvaluationSheetCsvWriter::class)->write($document));
        });
    }
}
