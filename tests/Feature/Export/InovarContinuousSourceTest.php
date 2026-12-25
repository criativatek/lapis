<?php

namespace Tests\Feature\Export;

use App\Domain\Assessment\CalculationOutcome;
use App\Domain\Assessment\DomainOutcome;
use App\Models\AcademicPeriod;
use App\Models\AcademicPeriodKind;
use App\Models\AssessmentProfileVersion;
use App\Models\ClassificationScope;
use App\Models\DomainAppreciationDecision;
use App\Models\Enrollment;
use App\Models\ProfileVersionPeriod;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Assessment\BuildResultsProgression;
use App\Services\Assessment\ClassResultsCalculator;
use App\Services\Assessment\ContinuousAssessment;
use App\Services\Assessment\CoverageExplanation;
use App\Services\Export\ContinuousResultsSource;
use App\Services\Export\InovarCodeResolver;
use App\Support\Assessment\AssessmentCutoff;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * O QUE VAI PARA AS COLUNAS DE DOMÍNIO DO INOVAR É A AVALIAÇÃO CONTÍNUA POR
 * DOMÍNIO ATÉ À UNIDADE EXPORTADA (product-direction §3.10, 2026-12-21).
 *
 * Os números fabricados deixam ver de que é feita cada banda. Na escala de
 * demonstração (1 a 5): 49,5–69,5 é «Suficiente» (S), 69,5–89,5 é «Bom» (B).
 */
class InovarContinuousSourceTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));
        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
    }

    // ------------------------------------------------ a primeira unidade não muda

    #[Test]
    public function the_first_unit_is_exactly_what_it_always_was(): void
    {
        $this->asTenant(function (): void {
            $class = $this->schoolClass();
            $first = $this->period($class, 1);

            $cells = $this->realSource($class, $first)->cells();
            $progression = app(BuildResultsProgression::class)->for($class);
            $notes = app(CoverageExplanation::class)->forResults(app(ClassResultsCalculator::class)->forPeriod($class, $first));
            $compared = 0;

            foreach ($progression['students'] as $student) {
                foreach ($student['periods'][0]['domains'] as $domain) {
                    $cell = $cells[$student['enrollment_id']][$domain['domain_id']] ?? null;

                    // A banda, o código e o aviso: os que o leitor acumulado
                    // sempre deu à primeira unidade.
                    $this->assertSame($domain['mention']['label'] ?? null, $cell['band_label'] ?? null);
                    $this->assertSame((bool) $domain['coverage_warning'], (bool) ($cell['coverage_warning'] ?? false));
                    $this->assertSame(
                        $notes[$student['enrollment_id']]['domains'][$domain['domain_id']]['absences'] ?? [],
                        $cell['coverage_elements'] ?? [],
                    );

                    if ($domain['mention'] !== null) {
                        $compared++;
                    }
                }
            }

            $this->assertGreaterThan(0, $compared);
        });
    }

    #[Test]
    public function the_first_unit_band_is_the_units_own_value(): void
    {
        $this->asTenant(function (): void {
            [$class, $periods] = $this->threePeriods();
            $source = $this->fakeSource($class, $periods[0], $this->fake($periods, [1 => ['a' => '72'], 2 => ['a' => '10']]));

            $cell = $this->cell($source, 'a');

            $this->assertSame('B', $cell['inovar_code']);
            $this->assertSame([(int) $periods[0]->getKey()], $cell['units']);
        });
    }

    // ---------------------------------------------- unidades seguintes: contínua

    #[Test]
    public function the_second_period_is_the_continuous_by_domain_of_the_first_two_and_never_reads_the_third(): void
    {
        $this->asTenant(function (): void {
            [$class, $periods] = $this->threePeriods();
            $fake = $this->fake($periods, [1 => ['a' => '90'], 2 => ['a' => '50'], 3 => ['a' => '5']]);

            $cell = $this->cell($this->fakeSource($class, $periods[1], $fake), 'a');

            // (90 + 50) / 2 = 70 → B. O 3.º período, com 5, nunca entra.
            $this->assertSame('B', $cell['inovar_code']);
            $this->assertSame([(int) $periods[0]->getKey(), (int) $periods[1]->getKey()], $cell['units']);
            $this->assertNotContains((int) $periods[2]->getKey(), $fake->periodsAsked);
        });
    }

    #[Test]
    public function it_is_the_continuous_reading_and_not_the_accumulated_reprocessing(): void
    {
        $this->asTenant(function (): void {
            [$class, $periods] = $this->threePeriods();
            $fake = $this->fake($periods, [1 => ['a' => '90'], 2 => ['a' => '50']], accumulated: ['a' => '40']);

            $cell = $this->cell($this->fakeSource($class, $periods[1], $fake), 'a');

            // O acumulado dava 40 (I); a avaliação contínua dá 70 (B).
            $this->assertSame('B', $cell['inovar_code']);
            $this->assertSame([ClassificationScope::Period], array_values(array_unique($fake->scopesAsked, SORT_REGULAR)));
        });
    }

    #[Test]
    public function there_is_no_double_counting_and_the_profile_weights_apply(): void
    {
        $this->asTenant(function (): void {
            [$class, $periods] = $this->threePeriods();
            $fake = $this->fake($periods, [1 => ['a' => '90'], 2 => ['a' => '50']]);

            // Sem pesos declarados: 70, «Bom».
            $this->assertSame('B', $this->cell($this->fakeSource($class, $periods[1], $fake), 'a')['inovar_code']);

            // Pesos 40/60: 0,4 × 90 + 0,6 × 50 = 66, «Suficiente».
            $this->declareWeights($class, [$periods[0]->getKey() => '40', $periods[1]->getKey() => '60']);

            $this->assertSame('S', $this->cell($this->fakeSource($class->fresh(), $periods[1], $fake), 'a')['inovar_code']);
        });
    }

    #[Test]
    public function a_domain_without_results_in_the_first_unit_reads_only_the_second_and_says_so(): void
    {
        $this->asTenant(function (): void {
            [$class, $periods] = $this->threePeriods();
            $fake = $this->fake($periods, [1 => ['a' => null], 2 => ['a' => '80']]);

            $cell = $this->cell($this->fakeSource($class, $periods[1], $fake), 'a');

            // Nada de 40 (média com um zero): a banda é a do 2.º período.
            $this->assertSame('B', $cell['inovar_code']);
            $this->assertSame([(int) $periods[1]->getKey()], $cell['units']);
            // E o ecrã avisa: a leitura não viu a unidade que faltou.
            $this->assertTrue($cell['coverage_warning']);
        });
    }

    #[Test]
    public function the_coverage_warning_comes_from_any_unit_that_entered(): void
    {
        $this->asTenant(function (): void {
            [$class, $periods] = $this->threePeriods();

            $partialInTheFirst = $this->fake($periods, [1 => ['a' => '80'], 2 => ['a' => '80']], warn: [1 => ['a']]);
            $this->assertTrue($this->cell($this->fakeSource($class, $periods[1], $partialInTheFirst), 'a')['coverage_warning']);

            $clean = $this->fake($periods, [1 => ['a' => '80'], 2 => ['a' => '80']]);
            $this->assertFalse($this->cell($this->fakeSource($class, $periods[1], $clean), 'a')['coverage_warning']);

            // Uma unidade posterior com aviso não conta.
            $laterOnly = $this->fake($periods, [1 => ['a' => '80'], 2 => ['a' => '80'], 3 => ['a' => '80']], warn: [3 => ['a']]);
            $this->assertFalse($this->cell($this->fakeSource($class, $periods[1], $laterOnly), 'a')['coverage_warning']);
        });
    }

    #[Test]
    public function the_reading_says_which_units_entered_and_what_it_is(): void
    {
        $this->asTenant(function (): void {
            [$class, $periods] = $this->threePeriods();
            $source = $this->fakeSource($class, $periods[1], $this->fake($periods, [1 => ['a' => '80']]));

            $reading = $source->reading();

            $this->assertSame('continuous_assessment', $reading['kind']);
            $this->assertSame('As menções vêm da avaliação contínua até ao 2.º Semestre.', $reading['statement']);
            $this->assertSame([1, 2], array_column($reading['units'], 'sequence'));
        });
    }

    // ------------------------------------------- decisão final do ano por domínio

    #[Test]
    public function the_final_year_decision_overrides_the_continuous_band_in_the_final_unit(): void
    {
        $this->asTenant(function (): void {
            [$class, $periods] = $this->threePeriods();
            $fake = $this->fake($periods, [1 => ['a' => '90'], 2 => ['a' => '90'], 3 => ['a' => '90']]);
            $this->decide($periods[2], ClassificationScope::Accumulated, 'S');

            $cell = $this->cell($this->fakeSource($class, $periods[2], $fake), 'a');

            // Contínua = 90 (MB); a decisão final do ano manda: S.
            $this->assertSame('S', $cell['inovar_code']);
            $this->assertTrue($cell['decided_by_teacher']);
            $this->assertSame('final_year', $cell['decision_kind']);
        });
    }

    #[Test]
    public function the_final_year_decision_wins_over_a_period_decision_of_the_same_unit(): void
    {
        $this->asTenant(function (): void {
            [$class, $periods] = $this->threePeriods();
            $fake = $this->fake($periods, [1 => ['a' => '90'], 2 => ['a' => '90'], 3 => ['a' => '90']]);
            $this->decide($periods[2], ClassificationScope::Period, 'B');
            $this->decide($periods[2], ClassificationScope::Accumulated, 'S');

            $cell = $this->cell($this->fakeSource($class, $periods[2], $fake), 'a');

            $this->assertSame('S', $cell['inovar_code']);
            $this->assertSame('final_year', $cell['decision_kind']);
        });
    }

    #[Test]
    public function without_decisions_the_final_unit_keeps_the_continuous_band_and_a_period_decision_still_counts(): void
    {
        $this->asTenant(function (): void {
            [$class, $periods] = $this->threePeriods();
            $fake = $this->fake($periods, [1 => ['a' => '90'], 2 => ['a' => '90'], 3 => ['a' => '90']]);

            $cell = $this->cell($this->fakeSource($class, $periods[2], $fake), 'a');
            $this->assertSame('MB', $cell['inovar_code']);
            $this->assertFalse($cell['decided_by_teacher']);

            $this->decide($periods[2], ClassificationScope::Period, 'S');
            $cell = $this->cell($this->fakeSource($class, $periods[2], $fake), 'a');
            $this->assertSame('S', $cell['inovar_code']);
            $this->assertSame('period', $cell['decision_kind']);
        });
    }

    #[Test]
    public function a_final_year_decision_is_applied_even_without_any_formal_result(): void
    {
        $this->asTenant(function (): void {
            [$class, $periods] = $this->threePeriods();
            // Domínio «b» com resultados; «a» sem nenhum, mas com decisão final.
            $fake = $this->fake($periods, [1 => ['b' => '80'], 2 => ['b' => '80'], 3 => ['b' => '80']]);
            $this->decide($periods[2], ClassificationScope::Accumulated, 'S');

            $cell = $this->cell($this->fakeSource($class, $periods[2], $fake), 'a');

            $this->assertSame('S', $cell['inovar_code']);
            $this->assertTrue($cell['decided_by_teacher']);
            $this->assertSame('final_year', $cell['decision_kind']);
        });
    }

    #[Test]
    public function an_accumulated_decision_does_not_touch_a_non_final_unit(): void
    {
        $this->asTenant(function (): void {
            [$class, $periods] = $this->threePeriods();
            $fake = $this->fake($periods, [1 => ['a' => '90'], 2 => ['a' => '90'], 3 => ['a' => '90']]);
            $this->decide($periods[2], ClassificationScope::Accumulated, 'S');

            $cell = $this->cell($this->fakeSource($class, $periods[1], $fake), 'a');

            $this->assertSame('MB', $cell['inovar_code']);
            $this->assertFalse($cell['decided_by_teacher']);
        });
    }

    #[Test]
    public function the_statement_mentions_the_final_decisions_only_in_the_final_unit(): void
    {
        $this->asTenant(function (): void {
            [$class, $periods] = $this->threePeriods();
            $fake = $this->fake($periods, []);

            $this->assertSame(
                'As menções vêm da avaliação contínua até ao 3.º Período, com as decisões finais por domínio do professor.',
                $this->fakeSource($class, $periods[2], $fake)->reading()['statement'],
            );
        });
    }

    // ------------------------------------------------------- entrada tardia

    #[Test]
    public function a_unit_before_the_student_was_enrolled_does_not_warn_but_partial_coverage_in_an_enrolled_unit_does(): void
    {
        $this->asTenant(function (): void {
            [$class, $periods] = $this->threePeriods();
            $enrollment = Enrollment::query()->orderBy('id')->firstOrFail();
            $enrollment->forceFill(['enrolled_on' => $periods[1]->starts_on->toDateString()])->save();

            // Sem resultado no 1.º período (onde ainda não estava) e 80 no 2.º.
            $late = $this->fake($periods, [1 => ['a' => null], 2 => ['a' => '80']]);
            $cell = $this->cell($this->fakeSource($class, $periods[1], $late), 'a');
            $this->assertSame('B', $cell['inovar_code']);
            $this->assertFalse($cell['coverage_warning']);

            // Cobertura parcial na unidade em que estava: avisa.
            $partial = $this->fake($periods, [1 => ['a' => null], 2 => ['a' => '80']], warn: [2 => ['a']]);
            $this->assertTrue($this->cell($this->fakeSource($class, $periods[1], $partial), 'a')['coverage_warning']);

            // E quem estava desde o início continua a avisar pela unidade em falta.
            $enrollment->forceFill(['enrolled_on' => '2026-09-14'])->save();
            $this->assertTrue($this->cell($this->fakeSource($class, $periods[1], $late), 'a')['coverage_warning']);
        });
    }

    // ------------------------------------------------------------------- helpers

    private function decide(AcademicPeriod $period, ClassificationScope $scope, string $inovarCode): void
    {
        $class = $this->schoolClass();
        $level = $class->profileVersion->scale->levels()->where('inovar_code', $inovarCode)->firstOrFail();

        DomainAppreciationDecision::create([
            'enrollment_id' => Enrollment::query()->orderBy('id')->value('id'),
            'academic_period_id' => $period->getKey(),
            'scope' => $scope,
            'domain_id' => $this->domainIds()['a'],
            'scale_level_id' => $level->getKey(),
            'decided_by' => $this->teacher->getKey(),
        ]);
    }

    private function realSource(SchoolClass $class, AcademicPeriod $period): ContinuousResultsSource
    {
        return new ContinuousResultsSource(
            $class,
            $period,
            app(ClassResultsCalculator::class),
            app(CoverageExplanation::class),
            app(ContinuousAssessment::class),
            app(InovarCodeResolver::class),
        );
    }

    private function fakeSource(SchoolClass $class, AcademicPeriod $period, ClassResultsCalculator $calculator): ContinuousResultsSource
    {
        return new ContinuousResultsSource(
            $class,
            $period,
            $calculator,
            app(CoverageExplanation::class),
            app(ContinuousAssessment::class),
            app(InovarCodeResolver::class),
        );
    }

    /**
     * A célula do primeiro aluno para o domínio «a» (o primeiro do perfil).
     *
     * @return array<string, mixed>
     */
    private function cell(ContinuousResultsSource $source, string $domain): array
    {
        $domainId = $this->domainIds()[$domain];
        $enrollmentId = (int) Enrollment::query()->orderBy('id')->value('id');

        return $source->cells()[$enrollmentId][$domainId];
    }

    /**
     * @return array<string, int>
     */
    private function domainIds(): array
    {
        $ids = $this->schoolClass()->profileVersion->domains()->orderBy('domain_id')->pluck('domain_id')->all();

        return ['a' => (int) $ids[0], 'b' => (int) $ids[1]];
    }

    /**
     * Um calculador cujos resultados por domínio são os dados — e que regista o que lhe foi pedido.
     *
     * @param  list<AcademicPeriod>  $periods
     * @param  array<int, array<string, string|null>>  $own  sequência => domínio => resultado próprio
     * @param  array<int, list<string>>  $warn  sequência => domínios com cobertura parcial
     * @param  array<string, string|null>  $accumulated  o que o acumulado diria, para provar que não é lido
     */
    private function fake(array $periods, array $own, array $warn = [], array $accumulated = []): ClassResultsCalculator
    {
        $domainIds = $this->domainIds();
        $bySequence = [];

        foreach ($periods as $period) {
            $bySequence[(int) $period->getKey()] = [
                'own' => $own[(int) $period->sequence] ?? [],
                'warn' => $warn[(int) $period->sequence] ?? [],
            ];
        }

        $enrollment = Enrollment::query()->orderBy('id')->first();

        return new class($enrollment, $bySequence, $domainIds, $accumulated) extends ClassResultsCalculator
        {
            /** @var list<int> */
            public array $periodsAsked = [];

            /** @var list<ClassificationScope> */
            public array $scopesAsked = [];

            /**
             * @param  array<int, array{own: array<string, string|null>, warn: list<string>}>  $units
             * @param  array<string, int>  $domainIds
             * @param  array<string, string|null>  $accumulated
             */
            public function __construct(private Enrollment $enrollment, private array $units, private array $domainIds, private array $accumulated) {}

            public function forScope(
                SchoolClass $class,
                AcademicPeriod $period,
                ClassificationScope $scope,
                ?AssessmentProfileVersion $versionOverride = null,
                ?AssessmentCutoff $cutoff = null,
            ): array {
                $this->periodsAsked[] = (int) $period->getKey();
                $this->scopesAsked[] = $scope;

                $unit = $this->units[(int) $period->getKey()] ?? ['own' => [], 'warn' => []];
                $values = $scope === ClassificationScope::Accumulated ? $this->accumulated : $unit['own'];
                $domains = [];

                foreach ($this->domainIds as $key => $domainId) {
                    $value = $values[$key] ?? null;
                    $domains[] = new DomainOutcome($domainId, $value, '0', '0', '50', $value === null ? 0 : 2, in_array($key, $unit['warn'], true));
                }

                return [[
                    'enrollment' => $this->enrollment,
                    'outcome' => new CalculationOutcome(
                        domains: $domains,
                        normalizedValue: null,
                        proposedValue: null,
                        resultState: 'complete',
                        coverageWarning: false,
                        contributingCount: 2,
                        scaleLevelId: null,
                        explanation: ['basis' => 'own'],
                    ),
                    // A forma de ClassResultsCalculator::forPeriod(): ninguém faltou a tudo neste duplo.
                    'full_absence' => ['overall' => null, 'domains' => [], 'elements' => []],
                ]];
            }
        };
    }

    /**
     * @return array{0: SchoolClass, 1: list<AcademicPeriod>}
     */
    private function threePeriods(): array
    {
        $class = $this->schoolClass();
        $third = AcademicPeriod::factory()
            ->recycle($this->teacher->personalOrganization())
            ->for($class->academicYear)
            ->create([
                'label' => '3.º Período',
                'kind' => AcademicPeriodKind::Trimester,
                'sequence' => 3,
                'starts_on' => '2027-02-01',
                'ends_on' => '2027-06-30',
            ]);

        return [$class->fresh(), [$this->period($class, 1), $this->period($class, 2), $third]];
    }

    /**
     * @param  array<int, string>  $weights  period id => peso
     */
    private function declareWeights(SchoolClass $class, array $weights): void
    {
        foreach ($weights as $periodId => $weight) {
            ProfileVersionPeriod::query()->updateOrCreate(
                ['assessment_profile_version_id' => $class->assessment_profile_version_id, 'academic_period_id' => $periodId],
                ['period_weight_percent' => $weight, 'contributes_to_accumulated' => true],
            );
        }
    }

    private function schoolClass(): SchoolClass
    {
        return SchoolClass::where('label', '7.º A')->firstOrFail();
    }

    private function period(SchoolClass $class, int $sequence): AcademicPeriod
    {
        return $class->academicYear->periods()->where('sequence', $sequence)->firstOrFail();
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function asTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), $callback);
    }
}
