<?php

namespace App\Domain\Assessment;

use App\Models\ResultState;

/**
 * @phpstan-type ElementBucket array{normal_possible: numeric-string, normal_earned: numeric-string, bonus_awarded: numeric-string, deductions: numeric-string, mandatory_pending: bool, normal_assessed_or_pending: bool, normal_absent: bool, has_bonus: bool, has_deduction: bool, bonus_items: list<array{item: string, awarded: string}>}
 *
 * The deterministic calculation engine (§13). Pure: no Eloquent, no dates, no
 * side effects — it takes validated data and the frozen rule and returns a
 * result plus a structured explanation. Every rule the product owner decided
 * (ADR-0004) is applied here and nowhere else.
 *
 * The canonical unit is percent-of-max as a decimal string. Nothing is rounded
 * until the single proposal step; division by zero is a state, not a zero (§9).
 */
class CalculationEngine
{
    /**
     * O motor arredonda uma única vez, na proposta final (§9 regra 2).
     * Enquanto for assim, é isto que a explicação pode afirmar.
     */
    public const ROUNDING_STAGE_APPLIED = 'final_only';

    /**
     * Stamped into every snapshot (§13.6): a value frozen by v1.0 stays explainable
     * by v1.0's rules even after the engine evolves. Bump on any change to the
     * arithmetic or rule application here.
     */
    public const VERSION = '1.2';

    /**
     * As casas do valor canónico — a percentagem do máximo de cada domínio e a global.
     */
    public const CANONICAL_DECIMALS = 6;

    /**
     * O VALOR CANÓNICO ARREDONDA-SE A SEIS CASAS, A MEIO PARA CIMA — NÃO SE TRUNCA
     * (D-3, DEC-RESP-20261225-L). A causa era a truncagem do DOMÍNIO a seis casas:
     * Leitura 47/60 = 78,3333333… ficava 78,333333, e com pesos 30/50/20 o global, que
     * é exatamente 69,5, saía 69,4999999 e truncado 69,499999 — proposta 69 em vez de
     * 70, nível abaixo do limite. (A divisão a dez casas, por si, perde só 1e-8.)
     * Arredondar a seis casas devolve exatamente o valor que tem até seis casas, no
     * domínio e no global, e só muda a sexta casa dos restantes (nunca a proposta,
     * salvo junto de um limite). As bandas são contíguas a seis casas (69,499999 |
     * 69,500000), por isso um valor canónico cai sempre numa delas. Usa-o também
     * quem produz um valor nesta unidade fora do motor: a média da avaliação
     * contínua, a percentagem de um elemento, a contribuição de um domínio. Não é o
     * arredondamento pedagógico: esse continua a ser um só, na proposta, com a regra
     * da versão do perfil (ROUNDING_STAGE_APPLIED).
     *
     * @param  numeric-string  $value
     * @return numeric-string
     */
    public static function canonical(string $value): string
    {
        return Bc::round($value, self::CANONICAL_DECIMALS, 'half_up');
    }

    /**
     * @param  list<ScoreInput>  $scores
     * @param  array<int, string>  $domainWeights  domain_id => weight_percent (the profile version's weights)
     * @param  list<ScaleBand>  $scaleBands
     */
    public function calculate(array $scores, array $domainWeights, CalculationRule $rule, array $scaleBands = []): CalculationOutcome
    {
        $domainOutcomes = [];
        $domainExplanations = [];

        foreach ($domainWeights as $domainId => $weightPercent) {
            [$outcome, $explanation] = $this->calculateDomain($domainId, (string) $weightPercent, $scores, $rule);
            $domainOutcomes[] = $outcome;
            $domainExplanations[] = $explanation;
        }

        $outcome = $this->combine($domainOutcomes, $domainExplanations, $rule, $scaleBands);
        $withoutDomain = $this->bonusWithoutDomain($scores, array_map('intval', array_keys($domainWeights)));

        // A bonus or a deduction that reaches no domain of the profile has no effect anywhere
        // (as in v1.1), but it is named in the explanation, with what did not reach, so that
        // the teacher can be told (desenho técnico, §3) and the surfaces that sum the cells can
        // leave it out (BonusSummary). Absent when there is none: v1.1 byte for byte.
        if ($withoutDomain === []) {
            return $outcome;
        }

        return new CalculationOutcome(
            domains: $outcome->domains,
            normalizedValue: $outcome->normalizedValue,
            proposedValue: $outcome->proposedValue,
            resultState: $outcome->resultState,
            coverageWarning: $outcome->coverageWarning,
            contributingCount: $outcome->contributingCount,
            scaleLevelId: $outcome->scaleLevelId,
            explanation: $outcome->explanation + ['bonus_without_domain' => $withoutDomain],
        );
    }

    /**
     * The bonus and deduction marks (≠ 0) that do not reach any domain of the profile, or only
     * part of them does: no allocation at all, or an allocation to a domain the profile no longer
     * weighs. `unrouted` is the part of the mark that reached nowhere (mark × the share that is
     * not in the profile), unrounded.
     *
     * @param  list<ScoreInput>  $scores
     * @param  list<int>  $profileDomains
     * @return list<array{item: string, instrument_id: int, unrouted: string, reason: string}>
     */
    private function bonusWithoutDomain(array $scores, array $profileDomains): array
    {
        $items = [];

        foreach ($scores as $score) {
            if (! $score->isBonus || ! $score->eligible || $score->state !== ResultState::Assessed
                || $score->pointsEarned === null || Bc::isZero(Bc::of($score->pointsEarned))) {
                continue;
            }

            $routed = '0';
            foreach ($score->allocations as $allocation) {
                if (in_array((int) $allocation['domain_id'], $profileDomains, true)) {
                    $routed = Bc::add($routed, Bc::of($allocation['allocation_percent']));
                }
            }

            $share = Bc::sub('100', $routed);
            if (Bc::compare($share, '0') <= 0) {
                continue;
            }

            $items[] = [
                'item' => $score->itemCode,
                'instrument_id' => $score->instrumentId,
                'unrouted' => Bc::mul(Bc::of($score->pointsEarned), Bc::div($share, '100')),
                'reason' => $score->allocations === [] ? 'no_domain' : 'domain_not_in_profile',
            ];
        }

        return $items;
    }

    /**
     * @param  list<ScoreInput>  $scores
     * @return array{0: DomainOutcome, 1: array<string, mixed>}
     */
    protected function calculateDomain(int $domainId, string $weightPercent, array $scores, CalculationRule $rule): array
    {
        $denominator = '0';
        $contributing = 0;
        $coverageWarning = false;
        $included = [];
        $excluded = [];

        // v1.2: the domain is summed element by element, because the bonus is bounded
        // per student × ELEMENT × domain (adenda definitiva do bónus, DEC-RESP-20261224-C/D).
        // Each element keeps its normal points, the bonus it was awarded and its deductions
        // apart; elementNumerator() turns them into what the element contributes.
        /** @var array<int, ElementBucket> $elements */
        $elements = [];

        foreach ($scores as $score) {
            $allocation = $this->allocationFor($score, $domainId);

            if ($allocation === null) {
                continue; // This item does not touch this domain.
            }

            if (! $score->eligible) {
                $excluded[] = [
                    'item' => $score->itemCode,
                    'instrument_id' => $score->instrumentId,
                    'reason' => 'not_applicable_to_enrollment',
                    'raises_coverage_warning' => false,
                ];

                continue;
            }

            $element = &$this->elementBucket($elements, $score->instrumentId);
            $fraction = Bc::div(Bc::of($allocation), '100');
            $weightedPossible = Bc::mul(Bc::of($score->pointsPossible), $fraction);

            if (! $score->isBonus) {
                if ($score->state === ResultState::Pending || $score->state === ResultState::UnderReview) {
                    $element['mandatory_pending'] = true;
                }

                if ($score->state === ResultState::Assessed || $score->state === ResultState::Pending || $score->state === ResultState::UnderReview) {
                    $element['normal_assessed_or_pending'] = true;
                }

                if ($score->state === ResultState::Absent || $score->state === ResultState::AbsentJustified) {
                    $element['normal_absent'] = true;
                }
            }

            $treatment = $this->treatmentFor($score->state, $rule->absenceMode);

            if ($treatment === 'exclude') {
                // Whether this exclusion is the REASON for the warning is decided
                // here and recorded, never re-derived downstream: the page that
                // explains the ⚠ to the teacher must not carry its own copy of the
                // absence rule and drift from the engine that raised it.
                $raisesWarning = $this->raisesCoverageWarning($score->state, $rule->absenceMode);

                if ($raisesWarning) {
                    $coverageWarning = true;
                }

                $excluded[] = [
                    'item' => $score->itemCode,
                    'instrument_id' => $score->instrumentId,
                    'reason' => $score->state->value,
                    'raises_coverage_warning' => $raisesWarning,
                ];

                unset($element);

                continue;
            }

            // 'zero' (an absence counted as zero) contributes 0 to the numerator
            // but still occupies the denominator; 'value' contributes the mark.
            $earned = $treatment === 'zero' ? '0' : Bc::of($score->pointsEarned ?? '0');
            $weightedEarned = Bc::mul($earned, $fraction);

            if (! $score->isBonus) {
                $element['normal_earned'] = Bc::add($element['normal_earned'], $weightedEarned);
                $element['normal_possible'] = Bc::add($element['normal_possible'], $weightedPossible);
                $denominator = Bc::add($denominator, $weightedPossible);
            } elseif (Bc::compare($earned, '0') > 0) {
                // Bonus items add to the numerator but never the denominator (§4.2),
                // and only up to the element's margin in this domain (adenda, 1–3).
                // Several bonus items of one domain are bounded together (adenda, 6).
                $element['has_bonus'] = true;
                $element['bonus_awarded'] = Bc::add($element['bonus_awarded'], $weightedEarned);
                $element['bonus_items'][] = ['item' => $score->itemCode, 'awarded' => Bc::truncate($weightedEarned, 4)];
            } elseif (Bc::compare($earned, '0') < 0) {
                // A deduction applies as before, after the margin (BONUS-1).
                $element['has_deduction'] = true;
                $element['deductions'] = Bc::add($element['deductions'], $weightedEarned);
            }

            unset($element);

            $contributing++;
            $included[] = [
                'item' => $score->itemCode,
                'instrument_id' => $score->instrumentId,
                'state' => $score->state->value,
                'earned' => $earned,
                'possible' => $score->pointsPossible,
                'allocation_percent' => $allocation,
                'is_bonus' => $score->isBonus,
            ];
        }

        $numerator = '0';
        $bonusExplanation = [];

        foreach ($elements as $instrumentId => $element) {
            [$elementNumerator, $elementBonus] = $this->elementNumerator($element);
            $numerator = Bc::add($numerator, $elementNumerator);

            if ($elementBonus !== null) {
                $bonusExplanation[] = ['instrument_id' => $instrumentId] + $elementBonus;
            }
        }

        $normalized = Bc::isZero($denominator)
            ? null
            : self::canonical(Bc::mul(Bc::div($numerator, $denominator), '100'));

        // A domain with weight but no elements is a coverage gap, not a zero.
        if ($normalized === null && $contributing === 0) {
            $coverageWarning = true;
        }

        $outcome = new DomainOutcome(
            domainId: $domainId,
            normalizedValue: $normalized,
            pointsEarned: Bc::truncate($numerator, 4),
            pointsPossible: Bc::truncate($denominator, 4),
            weightPercent: $weightPercent,
            contributingCount: $contributing,
            coverageWarning: $coverageWarning,
        );

        $explanation = [
            'domain_id' => $domainId,
            'weight_percent' => $weightPercent,
            'normalized_value' => $normalized,
            'points_earned' => $outcome->pointsEarned,
            'points_possible' => $outcome->pointsPossible,
            'included' => $included,
            'excluded' => $excluded,
            'coverage_warning' => $coverageWarning,
        ];

        // Only where a bonus or a deduction exists: a domain without either keeps the
        // v1.1 explanation byte for byte.
        if ($bonusExplanation !== []) {
            $explanation['bonus'] = $bonusExplanation;
        }

        return [$outcome, $explanation];
    }

    /**
     * @param  array<int, ElementBucket>  $elements
     * @return ElementBucket
     */
    private function &elementBucket(array &$elements, int $instrumentId): array
    {
        if (! isset($elements[$instrumentId])) {
            $elements[$instrumentId] = [
                'normal_possible' => '0',
                'normal_earned' => '0',
                'bonus_awarded' => '0',
                'deductions' => '0',
                'mandatory_pending' => false,
                'normal_assessed_or_pending' => false,
                'normal_absent' => false,
                'has_bonus' => false,
                'has_deduction' => false,
                'bonus_items' => [],
            ];
        }

        return $elements[$instrumentId];
    }

    /**
     * What one element contributes to the domain's numerator, and — when it has a bonus
     * or a deduction — how it got there.
     *
     * - The bonus fills at most the margin of THIS element in THIS domain, the normal
     *   points still missing; the excess goes nowhere (adenda, 1–2).
     * - It waits while a mandatory question of this domain in this element is pending or
     *   under review (adenda, 5); the result is then partial, the signal that already
     *   exists (DEC-D, B4).
     * - No normal points to fill: no artificial percentage, flagged (adenda, 7).
     * - Absent from every normal question: no bonus, the absence stays (DEC-D, B2).
     * - The margin is counted BEFORE the deduction (BONUS-1), and a deduction never takes
     *   the element below zero in the domain (DEC-D, B1). The cells are never touched.
     *
     * @param  ElementBucket  $element
     * @return array{0: numeric-string, 1: array<string, mixed>|null}
     */
    private function elementNumerator(array $element): array
    {
        if (! $element['has_bonus'] && ! $element['has_deduction']) {
            return [$element['normal_earned'], null];
        }

        $status = 'applied';
        $applied = '0';

        if ($element['has_bonus']) {
            if ($element['normal_absent'] && ! $element['normal_assessed_or_pending']) {
                $status = 'absent';
            } elseif ($element['mandatory_pending']) {
                $status = 'pending_mandatory';
            } elseif (Bc::compare($element['normal_possible'], '0') <= 0) {
                $status = 'no_normal_points';
            } else {
                $margin = Bc::sub($element['normal_possible'], $element['normal_earned']);
                $margin = Bc::compare($margin, '0') < 0 ? '0' : $margin;
                $applied = Bc::compare($element['bonus_awarded'], $margin) < 0 ? $element['bonus_awarded'] : $margin;
            }
        }

        $raw = Bc::add(Bc::add($element['normal_earned'], $applied), $element['deductions']);
        $floored = $element['has_deduction'] && $this->belowZeroFloor($raw);
        $numerator = $floored ? '0' : $raw;

        // What the rule took away from the plain sum of this element's included items
        // (≤ 0): the bonus beyond the margin, and the part of a deduction below zero. Readers
        // that rebuild a domain from its items add it once per element, so that their sum
        // still reproduces the engine's figure (EvaluationSheetElements, AccumulatedBreakdown).
        $plainSum = Bc::add(Bc::add($element['normal_earned'], $element['bonus_awarded']), $element['deductions']);

        return [$numerator, [
            'adjustment' => Bc::sub($numerator, $plainSum),
            'awarded' => Bc::truncate($element['bonus_awarded'], 4),
            'applied' => Bc::truncate($applied, 4),
            'status' => $element['has_bonus'] ? $status : 'none',
            'items' => $element['bonus_items'],
            'deductions' => Bc::truncate($element['deductions'], 4),
            'floored_at_zero' => $floored,
        ]];
    }

    /**
     * DEC-RESP-20261224-D, B1: «Uma penalização nunca pode originar uma classificação
     * inferior a zero.» Read as a floor per student × element × domain, symmetric with
     * the bonus ceiling. Isolated here so that another reading (a floor on the aggregated
     * domain only) changes this one point.
     */
    /**
     * @param  numeric-string  $elementNumerator
     */
    private function belowZeroFloor(string $elementNumerator): bool
    {
        return Bc::compare($elementNumerator, '0') < 0;
    }

    /**
     * @param  list<DomainOutcome>  $domains
     * @param  list<array<string, mixed>>  $domainExplanations
     * @param  list<ScaleBand>  $scaleBands
     */
    protected function combine(array $domains, array $domainExplanations, CalculationRule $rule, array $scaleBands): CalculationOutcome
    {
        $weightedSum = '0';
        $weightSum = '0';
        $contributing = 0;
        $coverageWarning = false;
        $droppedDomains = [];

        foreach ($domains as $domain) {
            if ($domain->coverageWarning) {
                $coverageWarning = true;
            }

            $weight = Bc::of($domain->weightPercent);

            if (! $domain->hasValue()) {
                // A domain with no value is dropped and the remaining weights
                // renormalize over the domains that do have one — a missing
                // domain must never act as a zero (§13.4).
                if (Bc::compare($weight, '0') > 0) {
                    $droppedDomains[] = $domain->domainId;
                    $coverageWarning = true;
                }

                continue;
            }

            $value = Bc::of($domain->normalizedValue ?? '0');
            $weightedSum = Bc::add($weightedSum, Bc::mul($value, $weight));
            $weightSum = Bc::add($weightSum, $weight);
            $contributing += $domain->contributingCount;
        }

        // Division by zero is a state: no domain had any element → no result.
        $normalized = Bc::isZero($weightSum)
            ? null
            : self::canonical(Bc::div($weightedSum, $weightSum));

        // The single rounding point (§9 rule 2): the proposal, with the frozen rule.
        $proposed = $normalized === null
            ? null
            : Bc::round(Bc::of($normalized), $rule->roundingScale, $rule->roundingMode);

        $scaleLevelId = null;
        if ($normalized !== null) {
            foreach ($scaleBands as $scaleBand) {
                if (Bc::compare($normalized, Bc::of($scaleBand->bandMin)) >= 0
                    && Bc::compare($normalized, Bc::of($scaleBand->bandMax)) <= 0) {
                    $scaleLevelId = $scaleBand->id;

                    break;
                }
            }
        }

        return new CalculationOutcome(
            domains: $domains,
            normalizedValue: $normalized,
            proposedValue: $proposed,
            resultState: $normalized === null ? ResultState::Pending->value : ResultState::Assessed->value,
            coverageWarning: $coverageWarning,
            contributingCount: $contributing,
            scaleLevelId: $scaleLevelId,
            explanation: [
                'domains' => $domainExplanations,
                'dropped_domains' => $droppedDomains,
                'weight_total_applied' => Bc::truncate($weightSum, 4),
                'normalized_value' => $normalized,
                // A fase relatada é a APLICADA, não a configurada: este motor
                // arredonda uma só vez, na proposta (§9 regra 2), e a explicação
                // vai congelada para o snapshot — é o registo que responde ao
                // professor «porque é que deu isto». Repetir aqui a coluna de
                // configuração fazia o histórico afirmar uma fase que nunca
                // correu. A ActivateProfileVersion recusa ativar perfis com
                // outra fase, para que as duas coisas nunca divirjam.
                'rounding' => ['mode' => $rule->roundingMode, 'scale' => $rule->roundingScale, 'stage' => self::ROUNDING_STAGE_APPLIED],
                'proposed_value' => $proposed,
                'coverage_warning' => $coverageWarning,
                'scale_level' => $scaleLevelId,
                'scale_level_note' => $scaleBands === []
                    ? 'Sem bandas de escala configuradas — o nível é atribuído pelo professor (Q1).'
                    : null,
            ],
        );
    }

    protected function allocationFor(ScoreInput $score, int $domainId): ?string
    {
        foreach ($score->allocations as $allocation) {
            if ($allocation['domain_id'] === $domainId) {
                return $allocation['allocation_percent'];
            }
        }

        return null;
    }

    /**
     * How a state's item is treated in the fraction: contribute its value, count
     * as zero, or be excluded from both sides. Absences defer to absence_mode
     * (§13.3), never assumed. Public so that the by-points figures of an element
     * (InstrumentPointsSummary) ask the same rule instead of copying it.
     *
     * @return 'value'|'zero'|'exclude'
     */
    public function treatmentFor(ResultState $state, string $absenceMode): string
    {
        if ($state === ResultState::Assessed) {
            return 'value';
        }

        if ($state === ResultState::Absent || $state === ResultState::AbsentJustified) {
            return match ($absenceMode) {
                'zero_all' => 'zero',
                'zero_unjustified_only' => $state === ResultState::Absent ? 'zero' : 'exclude',
                default => 'exclude', // exclude_all, exclude_all_warn
            };
        }

        // pending, exempt, not_applicable, annulled, under_review — out of the
        // fraction entirely (§5).
        return 'exclude';
    }

    protected function raisesCoverageWarning(ResultState $state, string $absenceMode): bool
    {
        if ($absenceMode === 'exclude_all_warn'
            && ($state === ResultState::Absent || $state === ResultState::AbsentJustified)) {
            return true;
        }

        return false;
    }
}
