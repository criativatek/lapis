<?php

namespace Tests\Unit\Assessment;

use App\Domain\Assessment\ScoreInput;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\ItemDomainAllocation;
use App\Models\ResultState;
use App\Models\StudentItemScore;
use App\Models\SubjectParticipation;
use App\Services\Assessment\ClassResultsCalculator;
use Closure;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * PROVA DE EQUIVALÊNCIA da extração da elegibilidade por data (D-C2).
 *
 * `referenceScoreInputsFor()` é a implementação de `ClassResultsCalculator::
 * scoreInputsFor()` ANTES da extração, copiada à letra (com a
 * `ClassCohort::wasAttendingOn()` de então, também copiada, para que a
 * referência fique congelada mesmo que o original mude). O teste compara-a,
 * ScoreInput a ScoreInput, com o método atual — que delega em
 * `ElementEligibility::appliesTo()` — sobre uma matriz de casos em memória:
 * inscrição antes, no dia e depois do elemento; saída antes, no dia e depois;
 * janelas de não frequência abertas antes e depois, fechadas, a começar ou a
 * acabar no próprio dia; diagnóstico; estados draft, cancelled e archived;
 * bónus; item dividido entre dois domínios; célula sem linha (pending);
 * not_applicable, absent e exempt.
 *
 * Não toca na base de dados: os modelos são instâncias por gravar.
 */
class ElementEligibilityEquivalenceTest extends TestCase
{
    private const ELEMENT_DATES = ['2026-10-14', '2026-10-15', '2026-10-16'];

    #[Test]
    public function the_delegating_adapter_builds_exactly_the_score_inputs_of_the_old_implementation(): void
    {
        $instruments = $this->instruments();
        $scoresTemplate = [
            // item code => [state, points] ; null = sem linha (pending)
            'A' => [ResultState::Assessed, '7.5000'],
            'S' => [ResultState::NotApplicable, null],
            'B' => [ResultState::Assessed, '1.0000'],
        ];
        $alternativeScores = [
            'A' => [ResultState::Absent, null],
            'S' => null,
            'B' => [ResultState::Exempt, null],
        ];

        $enrolledOnOptions = ['2026-10-14', '2026-10-15', '2026-10-16'];
        $leftOnOptions = [null, '2026-10-14', '2026-10-15', '2026-10-16'];
        $windowOptions = [
            'sem janelas' => null,
            'coleção vazia' => [],
            'aberta antes' => [['2026-10-01', null]],
            'aberta no dia' => [['2026-10-15', null]],
            'aberta depois' => [['2026-10-20', null]],
            'fechada a cobrir' => [['2026-10-01', '2026-10-20']],
            'fechada antes' => [['2026-10-01', '2026-10-14']],
            'fechada no dia' => [['2026-10-01', '2026-10-15']],
            'fechada depois' => [['2026-10-16', '2026-10-30']],
            'fechada antes e aberta depois' => [['2026-09-20', '2026-10-01'], ['2026-10-16', null]],
        ];

        $calculator = app(ClassResultsCalculator::class);
        $current = Closure::bind(
            fn (Enrollment $enrollment, $instruments, $scores, Collection $windows): array => $this->scoreInputsFor($enrollment, $instruments, $scores, $windows),
            $calculator,
            ClassResultsCalculator::class,
        );

        $enrollmentId = 100;
        $cases = 0;
        $eligibleSeen = [true => 0, false => 0];

        foreach ($enrolledOnOptions as $enrolledOn) {
            foreach ($leftOnOptions as $leftOn) {
                if ($leftOn !== null && $leftOn < $enrolledOn) {
                    continue;
                }

                foreach ($windowOptions as $windowLabel => $windowDates) {
                    foreach ([$scoresTemplate, $alternativeScores] as $cellTemplate) {
                        $enrollmentId++;
                        $enrollment = (new Enrollment)->forceFill([
                            'id' => $enrollmentId,
                            'enrolled_on' => $enrolledOn,
                            'left_on' => $leftOn,
                        ]);

                        $windows = $this->windows($enrollmentId, $windowDates);
                        $scores = $this->scores($enrollmentId, $instruments, $cellTemplate);

                        $expected = $this->referenceScoreInputsFor($enrollment, $instruments, $scores, $windows);
                        $actual = $current($enrollment, $instruments, $scores, $windows);

                        $context = sprintf('inscrição %s · saída %s · janelas «%s»', $enrolledOn, $leftOn ?? '—', $windowLabel);
                        $this->assertEquals($expected, $actual, $context);
                        $this->assertSame($this->plain($expected), $this->plain($actual), $context);

                        foreach ($actual as $input) {
                            $eligibleSeen[$input->eligible]++;
                        }
                        $cases++;
                    }
                }
            }
        }

        // A matriz exercita os dois lados da regra, não só um.
        $this->assertGreaterThan(0, $eligibleSeen[true]);
        $this->assertGreaterThan(0, $eligibleSeen[false]);
        $this->assertSame(180, $cases);
    }

    #[Test]
    public function an_enrollment_without_any_window_entry_is_read_the_same_as_one_with_an_empty_collection(): void
    {
        $instruments = $this->instruments();
        $enrollment = (new Enrollment)->forceFill(['id' => 7, 'enrolled_on' => '2026-09-14', 'left_on' => null]);
        $scores = collect();

        $calculator = app(ClassResultsCalculator::class);
        $current = Closure::bind(
            fn (Enrollment $enrollment, $instruments, $scores, Collection $windows): array => $this->scoreInputsFor($enrollment, $instruments, $scores, $windows),
            $calculator,
            ClassResultsCalculator::class,
        );

        // Janelas de OUTRA inscrição não contam para esta.
        $windows = $this->windows(8, [['2026-09-01', null]]);

        $this->assertEquals(
            $this->referenceScoreInputsFor($enrollment, $instruments, $scores, $windows),
            $current($enrollment, $instruments, $scores, $windows),
        );
        $this->assertTrue(collect($current($enrollment, $instruments, $scores, $windows))->every(fn (ScoreInput $input): bool => $input->eligible));
    }

    /**
     * A implementação de `scoreInputsFor()` em origin/main 5776ce72, antes da
     * extração. Não alterar: é a referência.
     *
     * @param  Collection<int, Instrument>  $instruments
     * @param  Collection<string, StudentItemScore>  $scores
     * @param  Collection<int, Collection<int, SubjectParticipation>>  $windows
     * @return list<ScoreInput>
     */
    private function referenceScoreInputsFor(Enrollment $enrollment, $instruments, $scores, Collection $windows): array
    {
        $inputs = [];

        foreach ($instruments as $instrument) {
            $applicable = $enrollment->enrolled_on->lessThanOrEqualTo($instrument->applied_on)
                && ($enrollment->left_on === null || $enrollment->left_on->greaterThanOrEqualTo($instrument->applied_on))
                && self::referenceWasAttendingOn($windows, (int) $enrollment->getKey(), $instrument->applied_on->toDateString());

            foreach ($instrument->items as $item) {
                $score = $scores->get($enrollment->id.':'.$item->id);

                $allocations = [];
                foreach ($item->domainAllocations as $allocation) {
                    $allocations[] = [
                        'domain_id' => (int) $allocation->domain_id,
                        'allocation_percent' => (string) $allocation->allocation_percent,
                    ];
                }

                $inputs[] = new ScoreInput(
                    instrumentId: $instrument->id,
                    itemCode: $item->code,
                    pointsPossible: (string) $item->points_possible,
                    state: $score !== null ? $score->result_state : ResultState::Pending,
                    pointsEarned: $score !== null ? $score->points_earned : null,
                    isBonus: $item->is_bonus,
                    eligible: $applicable,
                    allocations: $allocations,
                );
            }
        }

        return $inputs;
    }

    /**
     * `ClassCohort::wasAttendingOn()` em origin/main 5776ce72. Não alterar.
     *
     * @param  Collection<int, Collection<int, SubjectParticipation>>  $windows
     */
    private static function referenceWasAttendingOn(Collection $windows, int $enrollmentId, string $on): bool
    {
        $enrollmentWindows = $windows->get($enrollmentId);

        if ($enrollmentWindows === null || $enrollmentWindows->isEmpty()) {
            return true;
        }

        foreach ($enrollmentWindows as $window) {
            if ($window->effective_from->toDateString() > $on) {
                continue;
            }

            if ($window->effective_until === null || $window->effective_until->toDateString() >= $on) {
                return false;
            }
        }

        return true;
    }

    /**
     * Três instrumentos por cada data (antes, no dia e depois de 15/10), em
     * todos os estados e propósitos relevantes: o adaptador não filtra por
     * estado nem propósito (isso é `InstrumentEligibility`, antes), mas a prova
     * confirma que a extração também não passou a fazê-lo.
     *
     * @return Collection<int, Instrument>
     */
    private function instruments(): Collection
    {
        $variants = [
            ['status' => 'completed', 'purpose' => 'summative'],
            ['status' => 'completed', 'purpose' => 'diagnostic'],
            ['status' => 'draft', 'purpose' => 'summative'],
            ['status' => 'cancelled', 'purpose' => 'summative'],
            ['status' => 'archived', 'purpose' => 'summative'],
        ];

        $instruments = collect();
        $instrumentId = 0;
        $itemId = 0;

        foreach (self::ELEMENT_DATES as $appliedOn) {
            foreach ($variants as $variant) {
                $instrumentId++;
                $instrument = (new Instrument)->forceFill([
                    'id' => $instrumentId,
                    'applied_on' => $appliedOn,
                    'status' => $variant['status'],
                    'purpose' => $variant['purpose'],
                    'counts_toward_classification' => $variant['purpose'] !== 'diagnostic',
                ]);

                $items = collect([
                    $this->item(++$itemId, 'A', '10', false, [[11, '100']]),
                    // Item dividido entre dois domínios.
                    $this->item(++$itemId, 'S', '8.5', false, [[11, '60'], [12, '40']]),
                    // Bónus.
                    $this->item(++$itemId, 'B', '2', true, [[13, '100']]),
                ]);

                $instrument->setRelation('items', $items);
                $instruments->push($instrument);
            }
        }

        return $instruments;
    }

    /**
     * @param  list<array{0: int, 1: string}>  $allocations
     */
    private function item(int $id, string $code, string $pointsPossible, bool $isBonus, array $allocations): InstrumentItem
    {
        $item = (new InstrumentItem)->forceFill([
            'id' => $id,
            'code' => $code,
            'points_possible' => $pointsPossible,
            'is_bonus' => $isBonus,
        ]);

        $item->setRelation('domainAllocations', collect(array_map(
            fn (array $allocation): ItemDomainAllocation => (new ItemDomainAllocation)->forceFill([
                'domain_id' => $allocation[0],
                'allocation_percent' => $allocation[1],
            ]),
            $allocations,
        )));

        return $item;
    }

    /**
     * @param  list<array{0: string, 1: ?string}>|null  $dates  null = a inscrição não aparece no resultado de windowsFor()
     * @return Collection<int, Collection<int, SubjectParticipation>>
     */
    private function windows(int $enrollmentId, ?array $dates): Collection
    {
        if ($dates === null) {
            return collect();
        }

        return collect([
            $enrollmentId => collect(array_map(
                fn (array $window): SubjectParticipation => (new SubjectParticipation)->forceFill([
                    'enrollment_id' => $enrollmentId,
                    'effective_from' => $window[0],
                    'effective_until' => $window[1],
                ]),
                $dates,
            )),
        ]);
    }

    /**
     * @param  Collection<int, Instrument>  $instruments
     * @param  array<string, array{0: ResultState, 1: ?string}|null>  $template
     * @return Collection<string, StudentItemScore>
     */
    private function scores(int $enrollmentId, Collection $instruments, array $template): Collection
    {
        $scores = collect();

        foreach ($instruments as $instrument) {
            foreach ($instrument->items as $item) {
                $cell = $template[$item->code];

                if ($cell === null) {
                    continue;
                }

                $scores->put($enrollmentId.':'.$item->id, (new StudentItemScore)->forceFill([
                    'enrollment_id' => $enrollmentId,
                    'instrument_item_id' => $item->id,
                    'result_state' => $cell[0],
                    'points_earned' => $cell[1],
                ]));
            }
        }

        return $scores;
    }

    /**
     * @param  array<int, ScoreInput>  $inputs
     * @return array<int, array<string, mixed>>
     */
    private function plain(array $inputs): array
    {
        return array_map(function (ScoreInput $input): array {
            $values = get_object_vars($input);
            $values['state'] = $input->state->value;

            return $values;
        }, $inputs);
    }
}
