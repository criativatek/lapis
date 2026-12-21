<?php

namespace Tests\Feature\Assessment;

use App\Domain\Assessment\CalculationOutcome;
use App\Models\AcademicPeriod;
use App\Models\AcademicPeriodKind;
use App\Models\AssessmentProfileVersion;
use App\Models\Classification;
use App\Models\ClassificationScope;
use App\Models\ClassificationStatus;
use App\Models\Enrollment;
use App\Models\ProfileVersionPeriod;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Assessment\CaptureEvaluationSheet;
use App\Services\Assessment\ClassResultsCalculator;
use App\Services\Assessment\ContinuousAssessment;
use App\Services\Assessment\FormalProposalBasis;
use App\Services\Assessment\ProposalFreshness;
use App\Services\Assessment\ProposeClassifications;
use App\Services\Assessment\ScaleProposalResolver;
use App\Support\Assessment\AssessmentCutoff;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A PROPOSTA DE UMA UNIDADE INTERMÉDIA É A AVALIAÇÃO CONTÍNUA ATÉ ELA
 * (product-direction §3.10, decisão de 2026-12-21).
 *
 * O motor não é exercitado aqui: `FormalProposalBasis` recebe o resultado formal
 * de cada unidade de `ClassResultsCalculator`, e os números fabricados deixam
 * ver exatamente o que é média de quê — sobretudo que NÃO HÁ DUPLA CONTAGEM.
 * O comportamento dos semestres, esse, mede-se com o motor a sério.
 */
class FormalProposalBasisIntermediateUnitsTest extends TestCase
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

    // ------------------------------------------------------------ dois semestres

    #[Test]
    public function the_first_semester_proposes_from_itself_exactly_as_before(): void
    {
        $this->asTenant(function (): void {
            $class = $this->schoolClass();
            $first = $this->period($class, 1);

            $own = app(ClassResultsCalculator::class)->forScope($class, $first, ClassificationScope::Period);
            $proposed = app(FormalProposalBasis::class)->forScope($class, $first);

            $this->assertSame($this->values($own), $this->values($proposed));
            $this->assertFalse(app(FormalProposalBasis::class)->isFromContinuous($class, $first));
        });
    }

    #[Test]
    public function the_second_semester_is_still_the_average_of_the_two_formal_results(): void
    {
        $this->asTenant(function (): void {
            $class = $this->schoolClass();
            $second = $this->period($class, 2);

            $proposed = app(FormalProposalBasis::class)->forScope($class, $second);
            $carolina = $this->valueOf($proposed, 'Carolina Nunes');

            // (91.302083 + 87.5) / 2 — o mesmo número de sempre.
            $this->assertSame('89.4010415000', $carolina);
            $this->assertTrue(app(FormalProposalBasis::class)->isFromContinuous($class, $second));
            $this->assertTrue(app(FormalProposalBasis::class)->isFinalUnit($class, $second));
        });
    }

    // ---------------------------------------------------------------- trimestres

    #[Test]
    public function the_first_period_of_three_proposes_from_itself(): void
    {
        $this->asTenant(function (): void {
            [$class, $periods] = $this->threePeriods();
            $basis = $this->basisWith($periods, [1 => '80', 2 => '40', 3 => '30']);

            $rows = $basis->forScope($class, $periods[0]);

            $this->assertSame('80', $rows[0]['outcome']->normalizedValue);
            $this->assertSame('own', $rows[0]['outcome']->explanation['basis']);
            $this->assertFalse($basis->isFromContinuous($class, $periods[0]));
        });
    }

    #[Test]
    public function the_second_period_of_three_now_proposes_from_the_continuous_assessment_up_to_it(): void
    {
        $this->asTenant(function (): void {
            [$class, $periods] = $this->threePeriods();
            $basis = $this->basisWith($periods, [1 => '80', 2 => '40', 3 => '10']);

            $rows = $basis->forScope($class, $periods[1]);
            $outcome = $rows[0]['outcome'];

            $this->assertSame('60.0000000000', $outcome->normalizedValue);
            $this->assertSame('continuous_assessment', $outcome->explanation['basis']);
            $this->assertTrue($basis->isFromContinuous($class, $periods[1]));
            $this->assertFalse($basis->isFinalUnit($class, $periods[1]));

            // As unidades posteriores nunca entram, nem sequer na explicação.
            $this->assertSame(
                [(int) $periods[0]->getKey(), (int) $periods[1]->getKey()],
                array_column($outcome->explanation['continuous']['units'], 'period_id'),
            );
            $this->assertSame(2, $outcome->explanation['continuous']['counted_units']);

            // E o retrato isolado da unidade continua lá, nomeado como o que é.
            $this->assertSame('40', $outcome->explanation['standalone_unit']['normalized_value']);
        });
    }

    #[Test]
    public function the_last_period_of_three_is_unchanged_it_is_the_average_of_all_three(): void
    {
        $this->asTenant(function (): void {
            [$class, $periods] = $this->threePeriods();
            $basis = $this->basisWith($periods, [1 => '80', 2 => '40', 3 => '30']);

            $rows = $basis->forScope($class, $periods[2]);
            $direct = app(ContinuousAssessment::class)->for($class, collect($periods), [
                (int) $periods[0]->getKey() => [$this->enrollmentId($class) => '80'],
                (int) $periods[1]->getKey() => [$this->enrollmentId($class) => '40'],
                (int) $periods[2]->getKey() => [$this->enrollmentId($class) => '30'],
            ]);

            $this->assertSame('50.0000000000', $rows[0]['outcome']->normalizedValue);
            $this->assertSame($direct['students'][$this->enrollmentId($class)]['normalized_value'], $rows[0]['outcome']->normalizedValue);
            $this->assertTrue($basis->isFinalUnit($class, $periods[2]));
        });
    }

    #[Test]
    public function there_is_no_double_counting_the_weighting_is_on_each_units_own_result(): void
    {
        $this->asTenant(function (): void {
            [$class, $periods] = $this->threePeriods();

            // P1 próprio 80, P2 próprio 40. O que o motor diria do ACUMULADO de
            // P1+P2 (aqui, 70) nunca é consultado: a base só pede o resultado
            // formal de cada unidade.
            $fake = $this->fakeCalculator($periods, [1 => '80', 2 => '40', 3 => '10']);
            $basis = new FormalProposalBasis($fake, app(ContinuousAssessment::class), app(ScaleProposalResolver::class));

            $rows = $basis->forScope($class, $periods[1]);

            $this->assertSame('60.0000000000', $rows[0]['outcome']->normalizedValue);
            $this->assertSame([ClassificationScope::Period], array_unique($fake->scopesAsked, SORT_REGULAR));
            $this->assertNotContains($periods[2]->getKey(), $fake->periodsAsked, 'Uma unidade posterior não é lida.');

            // Com pesos declarados 40/60.
            $this->declareWeights($class, [$periods[0]->getKey() => '40', $periods[1]->getKey() => '60']);

            $weighted = $basis->forScope($class->fresh(), $periods[1]);

            $this->assertSame('56.0000000000', $weighted[0]['outcome']->normalizedValue);
        });
    }

    #[Test]
    public function a_previous_unit_without_results_does_not_count_as_zero(): void
    {
        $this->asTenant(function (): void {
            [$class, $periods] = $this->threePeriods();
            $basis = $this->basisWith($periods, [1 => null, 2 => '40', 3 => '30']);

            $outcome = $basis->forScope($class, $periods[1])[0]['outcome'];

            // A proposta é o resultado da própria unidade: nada de 20 (média com um zero).
            $this->assertSame('40.0000000000', $outcome->normalizedValue);
            $this->assertSame(1, $outcome->explanation['continuous']['counted_units']);
        });
    }

    #[Test]
    public function the_coverage_and_the_domains_of_the_unit_are_kept(): void
    {
        $this->asTenant(function (): void {
            [$class, $periods] = $this->threePeriods();
            $fake = $this->fakeCalculator($periods, [1 => '80', 2 => '40', 3 => '30']);
            $basis = new FormalProposalBasis($fake, app(ContinuousAssessment::class), app(ScaleProposalResolver::class));

            $own = $fake->forScope($class, $periods[1], ClassificationScope::Period)[0]['outcome'];
            $outcome = $basis->forRows($class, $periods[1], ClassificationScope::Period, $fake->forScope($class, $periods[1], ClassificationScope::Period))[0]['outcome'];

            $this->assertSame($own->domains, $outcome->domains);
            $this->assertSame($own->coverageWarning, $outcome->coverageWarning);
            $this->assertSame($own->contributingCount, $outcome->contributingCount);
        });
    }

    #[Test]
    public function the_accumulated_scope_is_unchanged(): void
    {
        $this->asTenant(function (): void {
            [$class, $periods] = $this->threePeriods();
            $basis = $this->basisWith($periods, [1 => '80', 2 => '40', 3 => '30']);
            $rows = $this->fakeCalculator($periods, [1 => '80', 2 => '40', 3 => '30'])
                ->forScope($class, $periods[1], ClassificationScope::Accumulated);

            $this->assertSame($rows, $basis->forRows($class, $periods[1], ClassificationScope::Accumulated, $rows));
        });
    }

    // --------------------------------------------- propostas pendentes e histórico

    #[Test]
    public function a_pending_proposal_becomes_stale_a_confirmed_one_and_a_saved_sheet_stay_untouched(): void
    {
        // Dentro do 2.º período (a unidade intermédia), para a pauta se poder guardar.
        $this->travelTo(Carbon::parse('2027-03-01 10:00:00'));

        $this->asTenant(function (): void {
            [$class, $periods] = $this->threePeriods();
            $p2 = $periods[1];
            $enrollments = $class->enrollments()->orderBy('id')->take(2)->get();

            // Guardada ANTES da regra: a proposta nasceu do resultado próprio (40).
            $pending = $this->classificationRow($enrollments[0], $p2, ClassificationStatus::Proposed, '40');
            $confirmed = $this->classificationRow($enrollments[1], $p2, ClassificationStatus::Confirmed, '40');

            $export = app(CaptureEvaluationSheet::class)->capture(
                $class,
                $p2,
                ClassificationScope::Period,
                'Conselho de Turma',
                Carbon::parse('2027-02-20'),
                $this->teacher,
            );
            $payloadBefore = $export->fresh()->payload;

            $basis = $this->basisWith($periods, [1 => '80', 2 => '40', 3 => '30'], $enrollments->pluck('id')->all());
            $current = $basis->forScope($class, $p2)[0]['outcome']->proposedValue;

            // 60, e já não 40: o serviço que valida a confirmação recusa-a, e a
            // Pauta/Resultados/Classificações avisam.
            $this->assertSame('60', $current);
            $this->assertTrue(ProposalFreshness::isStale($pending->proposed_value, $current));

            // Voltar a propor atualiza a pendente e deixa a confirmada.
            $counts = (new ProposeClassifications($basis))->forPeriod($class, $p2);

            $this->assertSame(1, $counts['updated']);
            $this->assertSame(1, $counts['skipped_frozen']);
            $this->assertSame('60', (string) (float) $pending->fresh()->proposed_value);
            $this->assertSame('40', (string) (float) $confirmed->fresh()->proposed_value);
            $this->assertSame(ClassificationStatus::Confirmed, $confirmed->fresh()->status);

            // A pauta guardada é o que foi: nada a recalcula.
            $this->assertSame($payloadBefore, $export->fresh()->payload);
        });
    }

    // ------------------------------------------------------------------- helpers

    /**
     * @return array{0: SchoolClass, 1: list<AcademicPeriod>} a turma e três unidades formais (as duas semestrais e uma terceira)
     */
    private function threePeriods(): array
    {
        $class = $this->schoolClass();
        $first = $this->period($class, 1);
        $second = $this->period($class, 2);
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

        return [$class->fresh(), [$first, $second, $third]];
    }

    /**
     * @param  list<AcademicPeriod>  $periods
     * @param  array<int, string|null>  $own  sequence => resultado próprio
     * @param  list<int>|null  $enrollmentIds
     */
    private function basisWith(array $periods, array $own, ?array $enrollmentIds = null): FormalProposalBasis
    {
        return new FormalProposalBasis(
            $this->fakeCalculator($periods, $own, $enrollmentIds),
            app(ContinuousAssessment::class),
            app(ScaleProposalResolver::class),
        );
    }

    /**
     * Um calculador cujos resultados formais são os dados — e que regista o que lhe foi pedido.
     *
     * @param  list<AcademicPeriod>  $periods
     * @param  array<int, string|null>  $own
     * @param  list<int>|null  $enrollmentIds  por omissão, só a primeira matrícula da turma
     */
    private function fakeCalculator(array $periods, array $own, ?array $enrollmentIds = null): ClassResultsCalculator
    {
        $class = $this->schoolClass();
        $ids = $enrollmentIds ?? [$this->enrollmentId($class)];
        $enrollments = Enrollment::query()->whereIn('id', $ids)->orderBy('id')->get();
        $bySequence = [];

        foreach ($periods as $period) {
            $bySequence[(int) $period->getKey()] = $own[(int) $period->sequence] ?? null;
        }

        return new class($enrollments, $bySequence) extends ClassResultsCalculator
        {
            /** @var list<int> */
            public array $periodsAsked = [];

            /** @var list<ClassificationScope> */
            public array $scopesAsked = [];

            /**
             * @param  Collection<int, Enrollment>  $enrollments
             * @param  array<int, string|null>  $values
             */
            public function __construct(private $enrollments, private array $values) {}

            public function forScope(
                SchoolClass $class,
                AcademicPeriod $period,
                ClassificationScope $scope,
                ?AssessmentProfileVersion $versionOverride = null,
                ?AssessmentCutoff $cutoff = null,
            ): array {
                $this->periodsAsked[] = (int) $period->getKey();
                $this->scopesAsked[] = $scope;
                $value = $this->values[(int) $period->getKey()] ?? null;

                return $this->enrollments->map(fn (Enrollment $enrollment): array => [
                    'enrollment' => $enrollment,
                    'outcome' => new CalculationOutcome(
                        domains: [],
                        normalizedValue: $value,
                        proposedValue: $value === null ? null : (string) round((float) $value),
                        resultState: $value === null ? 'pending' : 'complete',
                        coverageWarning: false,
                        contributingCount: $value === null ? 0 : 3,
                        scaleLevelId: null,
                        explanation: ['basis' => 'own'],
                    ),
                ])->values()->all();
            }
        };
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

    private function classificationRow(Enrollment $enrollment, AcademicPeriod $period, ClassificationStatus $status, string $proposed): Classification
    {
        return Classification::create([
            'enrollment_id' => $enrollment->id,
            'academic_period_id' => $period->id,
            'scope' => ClassificationScope::Period,
            'assessment_profile_version_id' => $enrollment->schoolClass->assessment_profile_version_id,
            'status' => $status,
            'proposed_normalized_value' => $proposed,
            'proposed_value' => $proposed,
            // Uma confirmada tem sempre autor (CHECK em MySQL; o SQLite não o vê).
            ...($status === ClassificationStatus::Confirmed
                ? ['confirmed_by' => $this->teacher->id, 'confirmed_at' => now(), 'final_value' => $proposed]
                : []),
        ]);
    }

    /**
     * @param  list<array{enrollment: Enrollment, outcome: CalculationOutcome}>  $rows
     * @return list<array{int, string|null, string|null}>
     */
    private function values(array $rows): array
    {
        return array_map(
            fn (array $row): array => [(int) $row['enrollment']->getKey(), $row['outcome']->normalizedValue, $row['outcome']->proposedValue],
            $rows,
        );
    }

    /**
     * @param  list<array{enrollment: Enrollment, outcome: CalculationOutcome}>  $rows
     */
    private function valueOf(array $rows, string $name): ?string
    {
        foreach ($rows as $row) {
            if ($row['enrollment']->student->identity->display_name === $name) {
                return $row['outcome']->normalizedValue;
            }
        }

        $this->fail("Sem linha para {$name}.");
    }

    private function enrollmentId(SchoolClass $class): int
    {
        return (int) $class->enrollments()->orderBy('id')->value('id');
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
