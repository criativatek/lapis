<?php

namespace Tests\Feature\Assessment;

use App\Models\AcademicPeriod;
use App\Models\Domain;
use App\Models\Enrollment;
use App\Models\EvaluationAdaptationCode;
use App\Models\Instrument;
use App\Models\InstrumentGroup;
use App\Models\InstrumentItem;
use App\Models\Intervention;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\InterventionType;
use App\Models\ItemDomainAllocation;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\User;
use App\Services\Assessment\Analysis\BuildResultsAnalysis;
use App\Services\Assessment\AssessmentSummaryQuery;
use App\Services\Assessment\BuildClassElements;
use App\Services\Assessment\ClassResultsCalculator;
use App\Services\Assessment\InstrumentChangeImpact;
use App\Services\Assessment\InstrumentPointsSummary;
use App\Services\Assessment\Progress\BuildStudentProgress;
use App\Services\Assessment\WriteInstrumentResults;
use App\Services\Interventions\SinceMeasureStarted;
use App\Services\Reporting\ClassDocuments\InstrumentGrid;
use App\Services\Reporting\ClassDocuments\InstrumentGridOptions;
use App\Support\Assessment\PercentageDisplay;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A CLASSIFICAÇÃO DE UM ELEMENTO É O DESEMPENHO DEMONSTRADO NELE (DEC-RESP-20261227-S,
 * docs/adr/0022): pontuação obtida / cotação aplicável × 100. A média ponderada dos domínios
 * fica como indicador complementar (a grelha) e continua a ser a regra do período e do
 * acumulado, que não mudam.
 *
 * O caso de referência é o exemplo real que levantou a questão, anonimizado: um teste com
 * Leitura (36 pts) e Educação Literária (64 pts), pesos 50/50 no perfil. Dados fictícios.
 *
 *   aluno  pontos         mostrado antes (ponderada)   classificação do elemento
 *   A      15 + 40 = 55   52,0 %                       55,0 % Suficiente
 *   B      18 + 29 = 47   47,6 %                       47,0 % Insuficiente
 *   C      36 + 33 = 69   75,7 % Bom                   69,0 % Suficiente
 *   D      36 + 47 = 83   86,7 %                       83,0 % Bom
 */
class InstrumentClassificationTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
    }

    /** @return array<string, array{string, string, string, string}> name => [points, element exact, element band, weighted exact] */
    private static function referenceCase(): array
    {
        return [
            'Ana Marques' => ['55.0000', '55.000000', 'Suficiente', '52.083334'],
            'Bruno Teixeira' => ['47.0000', '47.000000', 'Insuficiente', '47.656250'],
            'Carolina Nunes' => ['69.0000', '69.000000', 'Suficiente', '75.781250'],
            'Diogo Ferreira' => ['83.0000', '83.000000', 'Bom', '86.718750'],
        ];
    }

    #[Test]
    public function the_four_reference_students_get_the_classification_they_demonstrated_on_every_surface(): void
    {
        [$instrument, $ids] = $this->referenceInstrument();

        // Resultados (a página que mostrava a média ponderada como «Classificação global»).
        $this->actingAs($this->teacher)->get("/instruments/{$instrument->ulid}/resultados")->assertOk()->assertInertia(
            function (AssertableInertia $page) use ($ids): void {
                $students = collect($page->toArray()['props']['students'])->keyBy('enrollment_id');

                foreach (self::referenceCase() as $name => [$points, $exact, $band]) {
                    $global = $students[$ids[$name]]['global'];
                    $this->assertSame($exact, $global['exact'], $name);
                    $this->assertSame($band, $global['band']['label'], $name);
                    // A fração e a percentagem têm a mesma base.
                    $this->assertSame($points, $global['points_earned'], $name);
                    $this->assertSame('100.0000', $global['points_possible'], $name);
                    // A média ponderada não segue para Resultados como classificação.
                    $this->assertArrayHasKey('weighted', $students[$ids[$name]]);
                }

                $globalDimension = collect($page->toArray()['props']['dimensions'])->firstWhere('key', 'global');
                $this->assertSame('Classificação do elemento', $globalDimension['label']);
                // A média da turma é a das classificações dos elementos: (55 + 47 + 69 + 83) / 4 = 63,5.
                $this->assertSame('63.5', $globalDimension['analysis']['mean']);
            },
        );

        // A grelha: a classificação por pontos (com o valor exato do servidor) e a média ponderada à parte.
        $this->actingAs($this->teacher)->get("/instruments/{$instrument->ulid}")->assertOk()->assertInertia(
            function (AssertableInertia $page) use ($ids): void {
                $props = $page->toArray()['props'];

                foreach (self::referenceCase() as $name => [, $exact, , $weighted]) {
                    $this->assertSame($exact, $props['points'][$ids[$name]]['percent_exact'], $name);
                    $this->assertSame($exact, $props['official']['students'][$ids[$name]]['global']['exact'], $name);
                    $this->assertSame($weighted, $props['official']['students'][$ids[$name]]['weighted']['exact'], $name);
                }
            },
        );

        $this->asTenant(function () use ($instrument, $ids): void {
            $fresh = Instrument::findOrFail($instrument->id);

            // «Avaliações».
            $summary = collect(app(AssessmentSummaryQuery::class)->summaryFor($fresh)['students'])->keyBy('enrollment_id');

            // O PDF / impressão da grelha: a coluna «Classificação» e o «Nível».
            $document = app(InstrumentGrid::class)->build($fresh, InstrumentGridOptions::fromQuery([]));
            $rows = collect($document['blocks'])->flatMap(fn (array $block): array => $block['rows'])->keyBy('name');

            // O Excel da grelha.
            $book = $this->workbookRows($fresh);

            // Acompanhamento individual («Últimas avaliações») e o Quadro Síntese (elementos do aluno).
            $class = SchoolClass::findOrFail($fresh->class_id);
            $elements = app(BuildClassElements::class)->for($class, AcademicPeriod::whereKey($fresh->academic_period_id)->get());
            $impact = app(InstrumentChangeImpact::class)->readings($fresh)[InstrumentChangeImpact::READING_ELEMENT];

            foreach (self::referenceCase() as $name => [$points, $exact, $band]) {
                $enrollment = Enrollment::findOrFail($ids[$name]);

                $this->assertSame($exact, $summary[$ids[$name]]['points']['percent_exact'], $name);

                $texts = collect($rows[$name]['cells'])->pluck('text')->all();
                $this->assertContains(str_replace('.', ',', substr($exact, 0, 4)).' %', $texts, $name);
                $this->assertContains($band, $texts, $name);

                $this->assertEqualsWithDelta((float) $exact / 100, (float) $book[$name][WriteInstrumentResults::ELEMENT_HEADING], 0.0000001, $name);
                $this->assertSame($band, $book[$name]['Apreciação do elemento — correção concluída'], $name);

                $recent = collect(app(BuildStudentProgress::class)->for($class, $enrollment)['recentInstruments'])->firstWhere('ulid', $fresh->ulid);
                $this->assertSame(substr($exact, 0, 4), $recent['result'], $name);
                $this->assertSame($band, $recent['scale_label'], $name);

                $row = collect($elements['by_student'][$ids[$name]])->firstWhere('instrument_id', $fresh->id);
                $this->assertSame($exact, $row['normalized_value'], $name);
                $this->assertSame($band, $row['level']['label'], $name);
                $this->assertSame($points, $row['points_earned'], $name);

                $this->assertSame($exact, $impact[$ids[$name]]['value'], $name);
            }

            $this->assertNotEmpty(array_filter($document['notes'], fn (string $note): bool => str_contains($note, 'A classificação do elemento não é a classificação do período')));
        });
    }

    #[Test]
    public function the_weighted_average_stays_the_rule_of_the_period_and_of_the_accumulated(): void
    {
        [$instrument, $ids] = $this->referenceInstrument();

        $this->asTenant(function () use ($instrument, $ids): void {
            $class = SchoolClass::findOrFail($instrument->class_id);
            $period = AcademicPeriod::findOrFail($instrument->academic_period_id);
            $calculator = app(ClassResultsCalculator::class);

            $periodRows = collect($calculator->forPeriod($class, $period))->keyBy(fn (array $row): int => (int) $row['enrollment']->getKey());
            $accumulatedRows = collect($calculator->forAccumulated($class, $period))->keyBy(fn (array $row): int => (int) $row['enrollment']->getKey());

            foreach (self::referenceCase() as $name => [, , , $weighted]) {
                // A pauta do período e o acumulado continuam a ser a média ponderada dos domínios —
                // o mesmo valor que tinham antes desta correção (o motor não foi tocado).
                $this->assertSame($weighted, $periodRows[$ids[$name]]['outcome']->normalizedValue, $name);
                $this->assertSame($weighted, $accumulatedRows[$ids[$name]]['outcome']->normalizedValue, $name);
            }

            // A proposta do período de C continua a ser 4 (Bom), pela média ponderada: a classificação
            // do elemento (69 %, Suficiente) não a substitui.
            $this->assertSame('76', $periodRows[$ids['Carolina Nunes']]['outcome']->proposedValue);
        });
    }

    /**
     * Each case: absence mode, weights by domain name, items [cotação, [domínio => %], bónus],
     * cells [estado, pontos] (null: sem registo), exact classification, band label, partial.
     *
     * @return array<string, array{string, array<string, int>, list<array{float|int, array<string, int>, bool}>, list<array{string, float|int|null}|null>, string|null, string|null, bool}>
     */
    public static function classificationCases(): array
    {
        $two = ['Leitura' => 50, 'Educação Literária' => 50];

        return [
            'different cotações per domain and different weights' => ['exclude_all', ['Leitura' => 80, 'Educação Literária' => 20], [[36, ['Leitura' => 100], false], [64, ['Educação Literária' => 100], false]], [['assessed', 36], ['assessed', 33]], '69.000000', 'Suficiente', false],
            'one domain' => ['exclude_all', ['Leitura' => 100], [[20, ['Leitura' => 100], false], [30, ['Leitura' => 100], false]], [['assessed', 10], ['assessed', 27]], '74.000000', 'Bom', false],
            'three domains, total cotação 60 (not 100)' => ['exclude_all', ['Leitura' => 20, 'Escrita' => 30, 'Gramática' => 50], [[10, ['Leitura' => 100], false], [20, ['Escrita' => 100], false], [30, ['Gramática' => 100], false]], [['assessed', 5], ['assessed', 15], ['assessed', 30]], '83.333333', 'Bom', false],
            'a question in two domains counts once' => ['exclude_all', ['Leitura' => 50, 'Escrita' => 30, 'Gramática' => 20], [[40, ['Leitura' => 60, 'Escrita' => 40], false], [10, ['Gramática' => 100], false]], [['assessed', 30], ['assessed', 5]], '70.000000', 'Bom', false],
            'an annulled question leaves the denominator' => ['exclude_all', $two, [[10, ['Leitura' => 100], false], [10, ['Educação Literária' => 100], false]], [['assessed', 8], ['annulled', null]], '80.000000', 'Bom', false],
            'individual adaptation: an exempt question leaves the denominator' => ['exclude_all', $two, [[10, ['Leitura' => 100], false], [10, ['Educação Literária' => 100], false]], [['assessed', 5], ['exempt', null]], '50.000000', 'Suficiente', false],
            'individual adaptation: «não aplicável» leaves the denominator' => ['zero_all', $two, [[10, ['Leitura' => 100], false], [10, ['Educação Literária' => 100], false]], [['assessed', 7], ['not_applicable', null]], '70.000000', 'Bom', false],
            'an absence counted as zero' => ['zero_all', $two, [[10, ['Leitura' => 100], false], [10, ['Educação Literária' => 100], false]], [['assessed', 8], ['absent', null]], '40.000000', 'Insuficiente', false],
            'an absence excluded' => ['exclude_all', $two, [[10, ['Leitura' => 100], false], [10, ['Educação Literária' => 100], false]], [['assessed', 8], ['absent', null]], '80.000000', 'Bom', false],
            'partially corrected: over what was corrected, marked partial' => ['exclude_all', $two, [[10, ['Leitura' => 100], false], [10, ['Educação Literária' => 100], false]], [['assessed', 6], null], '60.000000', 'Suficiente', true],
            'zero points is a classification, not empty' => ['exclude_all', $two, [[10, ['Leitura' => 100], false], [10, ['Educação Literária' => 100], false]], [['assessed', 0], ['assessed', 0]], '0.000000', 'Fraco', false],
            'nothing corrected is empty, not zero' => ['exclude_all', $two, [[10, ['Leitura' => 100], false], [10, ['Educação Literária' => 100], false]], [null, null], null, null, false],
            'exactly 49,5 % is Suficiente' => ['exclude_all', $two, [[100, ['Leitura' => 100], false], [100, ['Educação Literária' => 100], false]], [['assessed', 49], ['assessed', 50]], '49.500000', 'Suficiente', false],
            'just under 49,5 % is Insuficiente' => ['exclude_all', $two, [[100, ['Leitura' => 100], false], [100, ['Educação Literária' => 100], false]], [['assessed', 48.99], ['assessed', 50]], '49.495000', 'Insuficiente', false],
            'exactly 69,5 % is Bom' => ['exclude_all', $two, [[100, ['Leitura' => 100], false], [100, ['Educação Literária' => 100], false]], [['assessed', 69], ['assessed', 70]], '69.500000', 'Bom', false],
            'just under 69,5 % is Suficiente' => ['exclude_all', $two, [[100, ['Leitura' => 100], false], [100, ['Educação Literária' => 100], false]], [['assessed', 68.99], ['assessed', 70]], '69.495000', 'Suficiente', false],
            'a question without a domain still counts for the element' => ['exclude_all', ['Leitura' => 100], [[10, ['Leitura' => 100], false], [10, [], false]], [['assessed', 5], ['assessed', 10]], '75.000000', 'Bom', false],
            'the bonus is bounded as in the engine (100 %, not 150 %)' => ['exclude_all', ['Leitura' => 100], [[10, ['Leitura' => 100], false], [5, ['Leitura' => 100], true]], [['assessed', 10], ['assessed', 5]], '100.000000', 'Muito Bom', false],
        ];
    }

    /**
     * @param  array<string, int>  $weights
     * @param  list<array{float|int, array<string, int>, bool}>  $items
     * @param  list<array{string, float|int|null}|null>  $cells
     */
    #[Test]
    #[DataProvider('classificationCases')]
    public function the_classification_of_the_element_is_points_over_the_applicable_cotacao(
        string $absenceMode,
        array $weights,
        array $items,
        array $cells,
        ?string $exact,
        ?string $band,
        bool $partial,
    ): void {
        [$instrument, $ids] = $this->asTenant(fn (): array => $this->build($absenceMode, $weights, $items, ['Carolina Nunes' => $cells], 'completed'));
        $enrollmentId = $ids['Carolina Nunes'];

        $student = $this->asTenant(fn (): array => collect(app(BuildResultsAnalysis::class)->forInstrument(Instrument::findOrFail($instrument->id), false)['students'])->firstWhere('enrollment_id', $enrollmentId));

        $this->assertSame($exact, $student['global']['exact']);
        $this->assertSame($band, $student['global']['band']['label'] ?? null);
        $this->assertSame($partial, $student['global']['is_partial']);

        // The canonical formula, for the record: the same number.
        if ($exact !== null) {
            $this->assertSame($exact, InstrumentPointsSummary::classification($student['global']['points_earned'], $student['global']['points_possible']));
        }
    }

    #[Test]
    public function a_student_the_element_does_not_apply_to_is_out_of_scope_and_an_absent_one_says_so(): void
    {
        // Filipe entrou a 2026-11-03, depois do elemento (2026-10-20); Eva faltou a tudo.
        [$instrument, $ids] = $this->referenceInstrument();

        $students = $this->asTenant(fn (): array => collect(app(BuildResultsAnalysis::class)->forInstrument(Instrument::findOrFail($instrument->id), false)['students'])->keyBy('enrollment_id')->all());

        $this->assertSame('out_of_scope', $students[$ids['Filipe Andrade']]['status']);
        $this->assertNull($students[$ids['Filipe Andrade']]['global']['exact']);
        // Faltas excluídas (exclude_all): «Faltou», sem número — nunca um zero.
        $this->assertSame('absent', $students[$ids['Eva Salgado']]['status']);
        $this->assertNull($students[$ids['Eva Salgado']]['global']['exact']);
        $this->assertSame('Faltou', $students[$ids['Eva Salgado']]['status_label']);
    }

    #[Test]
    public function concluded_and_reopened_read_the_same_classification(): void
    {
        [$instrument, $ids] = $this->referenceInstrument();
        $read = fn (): array => $this->asTenant(fn (): array => app(BuildResultsAnalysis::class)->officialCells(Instrument::findOrFail($instrument->id))['students']);

        $concluded = $read();
        $this->asTenant(fn () => Instrument::query()->whereKey($instrument->id)->update(['status' => 'in_correction']));
        $reopened = $read();

        foreach (self::referenceCase() as $name => [, $exact]) {
            $this->assertSame($exact, $concluded[$ids[$name]]['global']['exact'], $name);
            $this->assertSame($concluded[$ids[$name]]['global'], $reopened[$ids[$name]]['global'], $name);
            $this->assertSame($concluded[$ids[$name]]['weighted'], $reopened[$ids[$name]]['weighted'], $name);
        }
    }

    #[Test]
    public function since_a_measure_started_reads_the_classification_of_the_element(): void
    {
        [$instrument, $ids] = $this->referenceInstrument();

        foreach (['Carolina Nunes' => ['69.0', 'Suficiente', 'Avaliado'], 'Eva Salgado' => [null, null, 'Faltou']] as $name => [$value, $band, $label]) {
            $result = $this->sinceMeasure($instrument, $ids[$name]);

            $this->assertSame($value, $result['value'], $name);
            $this->assertSame($band, $result['band'], $name);
            $this->assertSame($label, $result['status_label'], $name);
        }
    }

    /**
     * Um elemento SEM DOMÍNIOS: o estado lê-se das células de todas as questões, como em «Avaliações».
     * Antes, com faltas a zero, saía «Avaliado · 0 % · Fraco» sem «Faltou»; com faltas excluídas, «Por
     * avaliar»; e a dispensa perdia-se.
     *
     * @return array<string, array{string, list<array{string, float|int|null}>, string, string, string|null, string|null}>
     */
    public static function elementsWithoutDomains(): array
    {
        return [
            'faltou a tudo, faltas a zero: «Faltou · 0 %»' => ['zero_all', [['absent', null], ['absent', null]], 'classified', 'Faltou', '0.000000', 'absent'],
            'faltou a tudo, faltas excluídas: «Faltou», sem número' => ['exclude_all', [['absent', null], ['absent', null]], 'absent', 'Faltou', null, 'absent'],
            'dispensado de tudo: «Dispensado», sem número' => ['exclude_all', [['exempt', null], ['exempt', null]], 'exempt', 'Dispensado', null, null],
            'uma corrigida e uma dispensada: classificação sobre a corrigida' => ['exclude_all', [['assessed', 6], ['exempt', null]], 'classified', 'Avaliado', '60.000000', null],
        ];
    }

    /** @param list<array{string, float|int|null}> $cells */
    #[Test]
    #[DataProvider('elementsWithoutDomains')]
    public function an_element_without_domains_keeps_faltou_and_dispensado(string $absenceMode, array $cells, string $status, string $label, ?string $exact, ?string $fullAbsence): void
    {
        [$instrument, $ids] = $this->asTenant(fn (): array => $this->build($absenceMode, ['Leitura' => 100], [[10, [], false], [10, [], false]], ['Carolina Nunes' => $cells], 'completed'));
        $id = $ids['Carolina Nunes'];

        $results = $this->asTenant(fn (): array => app(BuildResultsAnalysis::class)->forInstrument(Instrument::findOrFail($instrument->id), false));
        $student = collect($results['students'])->firstWhere('enrollment_id', $id);

        $this->assertSame($status, $student['status']);
        $this->assertSame($label, $student['status_label']);
        $this->assertSame($exact, $student['global']['exact']);
        $this->assertSame($fullAbsence, $student['full_absence'] ?? null);

        // Os indicadores contam-no onde ele está, e não «por avaliar» (os outros quatro alunos não têm notas).
        $analysis = collect($results['dimensions'])->firstWhere('key', 'global')['analysis'];
        $this->assertSame(4, $analysis['missing']['pending']);
        if ($status === 'classified') {
            $this->assertSame(1, $analysis['classified']);
        } else {
            $this->assertSame(1, $analysis['missing'][$status]);
        }

        // O Excel («Participação») e «Desde o início desta medida» dizem o mesmo.
        $book = $this->asTenant(fn (): array => $this->workbookRows(Instrument::findOrFail($instrument->id)));
        $this->assertSame($fullAbsence === null ? null : 'Faltou', $book['Carolina Nunes']['Participação'] ?? null);
        $this->assertSame($label, $this->sinceMeasure($instrument, $id)['status_label']);
    }

    #[Test]
    public function with_one_question_of_a_domain_and_one_without_the_state_is_the_one_avaliacoes_shows(): void
    {
        // Q1 de Leitura dispensada, Q2 sem domínio ainda por avaliar (sem célula).
        [$instrument, $ids] = $this->asTenant(fn (): array => $this->build('exclude_all', ['Leitura' => 100], [[10, ['Leitura' => 100], false], [10, [], false]], ['Carolina Nunes' => [['exempt', null], null]], 'in_correction'));
        $id = $ids['Carolina Nunes'];

        [$results, $summary] = $this->asTenant(fn (): array => [
            app(BuildResultsAnalysis::class)->officialCells(Instrument::findOrFail($instrument->id))['students'][$id],
            collect(app(AssessmentSummaryQuery::class)->summaryFor(Instrument::findOrFail($instrument->id))['students'])->firstWhere('enrollment_id', $id),
        ]);

        $this->assertSame('pending', $summary['state_key']);
        $this->assertSame('pending', $results['status']);
        $this->assertSame('Por avaliar', $results['status_label']);
    }

    /**
     * Domínio retirado da versão do perfil (9.6). Decisão da coordenação (27/12/2026, a confirmar pelo
     * responsável): as suas questões CONTAM para a classificação do elemento — todas as questões aplicáveis,
     * como a grelha sempre somou — e não para o período. É o mesmo número e o mesmo estado em todas as
     * superfícies. Escrita sai da versão do perfil depois de lançadas as notas; Leitura pesa 100.
     *
     * Cada caso: regra de faltas, questões [cotação, [domínio => %], bónus], células da Carolina,
     * classificação exata esperada, falta a tudo esperada.
     *
     * @return array<string, array{string, list<array{int, array<string, int>, bool}>, list<array{string, int|null}|null>, string|null, string|null}>
     */
    public static function removedDomainCases(): array
    {
        $two = [[10, ['Leitura' => 100], false], [10, ['Escrita' => 100], false]];

        return [
            'bónus +5 num domínio retirado (não chega a domínio nenhum: sem efeito, como no motor)' => ['exclude_all', [...$two, [5, ['Escrita' => 100], true]], [['assessed', 5], ['assessed', 10], ['assessed', 5]], '75.000000', null],
            'desconto -5 num domínio retirado (sem efeito, como no motor)' => ['exclude_all', [...$two, [5, ['Escrita' => 100], true]], [['assessed', 5], ['assessed', 10], ['assessed', -5]], '75.000000', null],
            'falta na questão que conta, nota na retirada, faltas a zero' => ['zero_all', $two, [['absent', null], ['assessed', 10]], '50.000000', null],
            'falta na questão que conta, nota na retirada, faltas excluídas' => ['exclude_all', $two, [['absent', null], ['assessed', 10]], '100.000000', null],
            'faltou a tudo, faltas a zero' => ['zero_all', $two, [['absent', null], ['absent', null]], '0.000000', 'absent'],
            'faltou a tudo, faltas excluídas' => ['exclude_all', $two, [['absent', null], ['absent', null]], null, 'absent'],
            'elemento todo num domínio retirado' => ['exclude_all', [[10, ['Escrita' => 100], false], [10, ['Escrita' => 100], false]], [['assessed', 5], ['assessed', 10]], '75.000000', null],
            'dispensado da questão retirada' => ['exclude_all', $two, [['assessed', 5], ['exempt', null]], '50.000000', null],
            'questão repartida entre um domínio atual e um retirado' => ['exclude_all', [[10, ['Leitura' => 100], false], [10, ['Leitura' => 50, 'Escrita' => 50], false]], [['assessed', 5], ['assessed', 10]], '75.000000', null],
        ];
    }

    /**
     * @param  list<array{int, array<string, int>, bool}>  $items
     * @param  list<array{string, int|null}|null>  $cells
     */
    #[Test]
    #[DataProvider('removedDomainCases')]
    public function the_questions_of_a_removed_domain_count_for_the_element_with_one_number_everywhere(string $absenceMode, array $items, array $cells, ?string $exact, ?string $fullAbsence): void
    {
        $this->assertTrue(InstrumentPointsSummary::includesRemovedDomainQuestions());

        [$instrument, $ids] = $this->asTenant(function () use ($absenceMode, $items, $cells): array {
            $built = $this->build($absenceMode, ['Leitura' => 100], $items, ['Carolina Nunes' => $cells], 'completed');
            $class = SchoolClass::findOrFail($built[0]->class_id);
            DB::table('profile_version_domains')->where('assessment_profile_version_id', $class->assessment_profile_version_id)
                ->where('domain_id', Domain::where('name', 'Escrita')->firstOrFail()->id)->delete();

            return $built;
        });
        $id = $ids['Carolina Nunes'];

        // A grelha (pontos e linha oficial).
        $grid = [];
        $this->actingAs($this->teacher)->get("/instruments/{$instrument->ulid}")->assertOk()->assertInertia(function (AssertableInertia $page) use (&$grid, $id): void {
            $props = $page->toArray()['props'];
            $grid = ['points' => $props['points'][$id]['percent_exact'] ?? null, 'official' => $props['official']['students'][$id]];
        });

        $this->asTenant(function () use ($instrument, $id, $exact, $fullAbsence, $grid): void {
            $fresh = Instrument::findOrFail($instrument->id);
            $class = SchoolClass::findOrFail($fresh->class_id);

            $summary = collect(app(AssessmentSummaryQuery::class)->summaryFor($fresh)['students'])->firstWhere('enrollment_id', $id);
            $results = collect(app(BuildResultsAnalysis::class)->forInstrument($fresh, false)['students'])->firstWhere('enrollment_id', $id);
            $quadro = collect(app(BuildClassElements::class)->for($class, AcademicPeriod::whereKey($fresh->academic_period_id)->get())['by_student'][$id])->firstWhere('instrument_id', $fresh->id);
            $recent = collect(app(BuildStudentProgress::class)->for($class, Enrollment::findOrFail($id))['recentInstruments'])->firstWhere('ulid', $fresh->ulid);
            $impact = app(InstrumentChangeImpact::class)->readings($fresh)[InstrumentChangeImpact::READING_ELEMENT][$id];
            $book = $this->workbookRows($fresh)['Carolina Nunes'];
            $pdf = collect(collect(app(InstrumentGrid::class)->build($fresh, InstrumentGridOptions::fromQuery([]))['blocks'])->flatMap(fn (array $block): array => $block['rows'])->firstWhere('name', 'Carolina Nunes')['cells'])->pluck('text')->implode(' | ');

            // O MESMO NÚMERO em todas as superfícies.
            if ($exact !== null) {
                $this->assertSame($exact, $grid['points'], 'grelha (pontos)');
            }
            $this->assertSame($exact, $grid['official']['global']['exact'], 'grelha (linha oficial)');
            $this->assertSame($exact, $results['global']['exact'], 'Resultados');
            $this->assertSame($exact, $quadro['normalized_value'], 'Quadro Síntese');
            $this->assertSame($exact === null ? null : PercentageDisplay::truncate($exact), $recent['result'], 'acompanhamento');
            $this->assertSame($exact, $impact['value'], '«Neste elemento»');
            $this->assertSame($exact === null ? null : (float) $exact / 100, $book[WriteInstrumentResults::ELEMENT_HEADING] === null ? null : round((float) $book[WriteInstrumentResults::ELEMENT_HEADING], 8), 'Excel');
            if ($exact !== null) {
                $this->assertStringContainsString(str_replace('.', ',', (string) PercentageDisplay::truncate($exact)).' %', $pdf, 'PDF');
                if ($summary['points']['counted'] !== null) {
                    $this->assertSame($exact, $summary['points']['percent_exact'], '«Avaliações»');
                }
            }

            // O MESMO ESTADO: quem faltou a tudo diz «Faltou» em todo o lado; os outros não.
            $this->assertSame($fullAbsence, $results['full_absence'] ?? null, 'Resultados');
            $this->assertSame($fullAbsence, $grid['official']['full_absence'] ?? null, 'grelha');
            $this->assertSame($fullAbsence !== null, $summary['points']['absent'], '«Avaliações»');
            $this->assertSame($fullAbsence, $quadro['full_absence'] ?? null, 'Quadro Síntese');
            $this->assertSame($fullAbsence, $recent['full_absence'] ?? null, 'acompanhamento');
            $this->assertSame($fullAbsence === null ? null : 'Faltou', $book['Participação'] ?? null, 'Excel');
            if ($fullAbsence !== null) {
                $this->assertSame('Faltou', $results['status_label']);
                $this->assertSame('absent', $summary['state_key']);
                $this->assertStringContainsString('Faltou', $pdf, 'PDF');
            }
        });
    }

    /**
     * Fronteiras com decimais não exatos: 69,495 % e 49,495 % ficam do lado de baixo em TODAS as superfícies,
     * cortadas e nunca arredondadas (domain-model §6). Antes, o acompanhamento, «Desde o início desta medida»
     * e «Neste elemento» arredondavam: «69,5 % · Suficiente».
     *
     * @return array<string, array{float, int, string, string, string, string, string}>
     */
    public static function decimalBoundaries(): array
    {
        return [
            '69,495 % (68,99 + 70 em 200)' => [68.99, 70, '69.495000', 'Suficiente', '69.4', '69,4%', '69,49 %'],
            '49,495 % (48,99 + 50 em 200)' => [48.99, 50, '49.495000', 'Insuficiente', '49.4', '49,4%', '49,49 %'],
        ];
    }

    #[Test]
    #[DataProvider('decimalBoundaries')]
    public function a_decimal_just_under_a_boundary_is_cut_on_every_surface(float $leitura, int $literaria, string $exact, string $band, string $shown, string $impactText, string $pdfText): void
    {
        [$instrument, $ids] = $this->asTenant(fn (): array => $this->build('exclude_all', ['Leitura' => 50, 'Educação Literária' => 50], [[100, ['Leitura' => 100], false], [100, ['Educação Literária' => 100], false]], ['Carolina Nunes' => [['assessed', $leitura], ['assessed', $literaria]]], 'completed'));
        $id = $ids['Carolina Nunes'];

        $this->asTenant(function () use ($instrument, $id, $exact, $band, $shown, $impactText, $pdfText): void {
            $fresh = Instrument::findOrFail($instrument->id);
            $class = SchoolClass::findOrFail($fresh->class_id);

            $global = app(BuildResultsAnalysis::class)->officialCells($fresh)['students'][$id]['global'];
            $this->assertSame($exact, $global['exact']);
            $this->assertSame($band, $global['band']['label']);
            $this->assertSame(substr($exact, 0, 5), $global['value_precise'], 'Resultados mostra as duas casas cortadas');

            $recent = collect(app(BuildStudentProgress::class)->for($class, Enrollment::findOrFail($id))['recentInstruments'])->firstWhere('ulid', $fresh->ulid);
            $this->assertSame($shown, $recent['result']);
            $this->assertSame($band, $recent['scale_label']);

            $row = collect(app(BuildClassElements::class)->for($class, AcademicPeriod::whereKey($fresh->academic_period_id)->get())['by_student'][$id])->firstWhere('instrument_id', $fresh->id);
            $this->assertSame($exact, $row['normalized_value']);
            $this->assertSame($band, $row['level']['label']);

            $this->assertSame($impactText, app(InstrumentChangeImpact::class)->readings($fresh)[InstrumentChangeImpact::READING_ELEMENT][$id]['text']);

            $document = app(InstrumentGrid::class)->build($fresh, InstrumentGridOptions::fromQuery([]));
            $texts = collect($document['blocks'])->flatMap(fn (array $block): array => $block['rows'])->firstWhere('name', 'Carolina Nunes')['cells'];
            $this->assertContains($pdfText, array_column($texts, 'text'));
        });

        $since = $this->sinceMeasure($instrument, $id);
        $this->assertSame($shown, $since['value']);
        $this->assertSame($band, $since['band']);
    }

    /**
     * «Desde o início desta medida» para um aluno: uma adaptação (tempo extra) da turma, desde 25/09, que
     * abrange o elemento de 20/10.
     *
     * @return array<string, mixed>
     */
    private function sinceMeasure(Instrument $instrument, int $enrollmentId): array
    {
        return $this->asTenant(function () use ($instrument, $enrollmentId): array {
            $class = SchoolClass::findOrFail($instrument->class_id);
            $measure = new Intervention;
            $measure->forceFill([
                'class_id' => $class->id, 'enrollment_id' => $enrollmentId,
                'target_type' => InterventionTargetType::Student, 'domain_relation' => InterventionDomainRelation::None,
                'intervention_type' => InterventionType::ExtraTime, 'evaluation_adaptation_code' => EvaluationAdaptationCode::ExtraTime,
                'title' => 'Medida fictícia', 'description_source' => InterventionDescriptionSource::Manual,
                'status' => InterventionStatus::InProgress, 'started_on' => '2026-09-25', 'created_by' => $this->teacher->id,
            ])->save();

            $reading = app(SinceMeasureStarted::class)->forClassMeasure($measure->fresh() ?? $measure, $class);
            $element = collect($reading['elements'])->firstWhere('title', 'Teste fictício');
            $this->assertNotNull($element, 'o elemento está sob a medida');

            return $element['results'][0];
        });
    }

    /**
     * @return array{Instrument, array<string, int>}
     */
    private function referenceInstrument(): array
    {
        return $this->asTenant(fn (): array => $this->build(
            'exclude_all',
            ['Leitura' => 50, 'Educação Literária' => 50],
            [[36, ['Leitura' => 100], false], [64, ['Educação Literária' => 100], false]],
            [
                'Ana Marques' => [['assessed', 15], ['assessed', 40]],
                'Bruno Teixeira' => [['assessed', 18], ['assessed', 29]],
                'Carolina Nunes' => [['assessed', 36], ['assessed', 33]],
                'Diogo Ferreira' => [['assessed', 36], ['assessed', 47]],
                'Eva Salgado' => [['absent', null], ['absent', null]],
                'Filipe Andrade' => [null, null],
            ],
            'completed',
        ));
    }

    /**
     * @param  array<string, int>  $weights  by domain name; the profile's other domains weigh 0
     * @param  list<array{float|int, array<string, int>, bool}>  $items
     * @param  array<string, list<array{string, float|int|null}|null>>  $cellsByStudent
     * @return array{Instrument, array<string, int>}
     */
    private function build(string $absenceMode, array $weights, array $items, array $cellsByStudent, string $status): array
    {
        $class = SchoolClass::where('label', '7.º A')->firstOrFail();
        $versionId = $class->assessment_profile_version_id;

        DB::table('assessment_profile_versions')->where('id', $versionId)->update(['absence_mode' => $absenceMode]);
        DB::table('profile_version_domains')->where('assessment_profile_version_id', $versionId)->update(['weight_percent' => 0]);

        $domainIds = [];
        foreach (array_unique([...array_keys($weights), ...array_merge(...array_map(fn (array $item): array => array_keys($item[1]), $items))]) as $name) {
            $domainIds[$name] = Domain::where('name', $name)->whereIn('id', DB::table('profile_version_domains')->where('assessment_profile_version_id', $versionId)->pluck('domain_id'))->firstOrFail()->id;
        }

        foreach ($weights as $name => $weight) {
            DB::table('profile_version_domains')->where('assessment_profile_version_id', $versionId)
                ->where('domain_id', $domainIds[$name])->update(['weight_percent' => $weight]);
        }

        $base = Instrument::query()->orderBy('id')->firstOrFail();
        $baseGroup = InstrumentGroup::where('instrument_id', $base->id)->firstOrFail();
        Instrument::query()->update(['status' => 'cancelled']);

        $instrument = $base->replicate(['ulid']);
        $instrument->fill(['title' => 'Teste fictício', 'status' => $status, 'applied_on' => '2026-10-20', 'total_points' => null, 'counts_toward_classification' => true]);
        $instrument->save();
        $group = $baseGroup->replicate(['ulid']);
        $group->instrument_id = $instrument->id;
        $group->save();

        $enrollments = $class->enrollments()->with('student.identity')->get()
            ->keyBy(fn (Enrollment $enrollment): string => (string) $enrollment->student->identity->display_name);

        foreach ($items as $index => [$pointsPossible, $allocations, $isBonus]) {
            $item = InstrumentItem::create([
                'instrument_id' => $instrument->id, 'instrument_group_id' => $group->id, 'code' => 'Q'.($index + 1), 'label' => '',
                'sequence' => $index + 1, 'points_possible' => $pointsPossible, 'scoring_mode' => 'points', 'is_bonus' => $isBonus,
            ]);

            foreach ($allocations as $name => $percent) {
                ItemDomainAllocation::create(['instrument_item_id' => $item->id, 'domain_id' => $domainIds[$name], 'allocation_percent' => (string) $percent]);
            }

            foreach ($cellsByStudent as $name => $cells) {
                $cell = $cells[$index] ?? null;

                if ($cell !== null) {
                    StudentItemScore::create([
                        'instrument_id' => $instrument->id, 'instrument_item_id' => $item->id, 'enrollment_id' => $enrollments[$name]->id,
                        'result_state' => $cell[0], 'points_earned' => $cell[1],
                    ]);
                }
            }
        }

        return [$instrument->fresh(), $enrollments->map(fn (Enrollment $enrollment): int => (int) $enrollment->id)->all()];
    }

    /**
     * The grid's workbook, as [student name => [heading => value]].
     *
     * @return array<string, array<string, mixed>>
     */
    private function workbookRows(Instrument $instrument): array
    {
        $file = tempnam(sys_get_temp_dir(), 'lapis-classificacao').'.xlsx';

        try {
            app(WriteInstrumentResults::class)->write($instrument, $file);
            $sheet = IOFactory::load($file)->getActiveSheet();
            $headings = [];

            for ($column = 1; $column <= Coordinate::columnIndexFromString($sheet->getHighestColumn()); $column++) {
                $headings[$column] = (string) $sheet->getCell([$column, 1])->getValue();
            }

            $rows = [];
            for ($row = 3; $row <= $sheet->getHighestRow(); $row++) {
                $values = [];
                foreach ($headings as $column => $heading) {
                    $values[$heading] = $sheet->getCell([$column, $row])->getValue();
                }
                $rows[(string) $values['Nome']] = $values;
            }

            return $rows;
        } finally {
            @unlink($file);
        }
    }

    private function asTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), $callback);
    }
}
