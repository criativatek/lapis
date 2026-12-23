<?php

namespace App\Domain\Import\Correction;

use App\Domain\Assessment\Bc;

/**
 * What a source's own per-student total is measured against, for the simple
 * («resultado global») path.
 *
 * Plickers states a percentage, and `CanonicalStudent::scorePercent()` reads it
 * as one. Intuitivo states POINTS — «Total (Máximo: 50)» and 40 for a student
 * who got 80 % — so reading that 40 as a percentage records a different
 * classification than the one the student had. This is the one place that
 * knows the difference, so the preview, the confirmation and the provenance all
 * convert the same way.
 *
 * The conversion is a change of unit, not a pedagogical rule: it is the same
 * arithmetic the generic spreadsheet path already applies when the teacher
 * gives the column a maximum (`TabularCanonicaliser::sourceScoreFor`), with the
 * same rounding.
 *
 * Nothing is inferred. The maximum is the one the file declares in the Total
 * header, or — when the header declares none — the sum of the cotações the file
 * declares question by question. When neither is known, or the two disagree,
 * the scale is not known with confidence and no percentage is produced: the
 * import is refused with a sentence that says why, never written in silence.
 */
final readonly class OverallSourceScale
{
    /** The source already states a percentage. */
    public const PERCENT = 'percent';

    /** The source states points out of a maximum this class knows. */
    public const POINTS = 'points';

    /** Points, out of a maximum the file does not state. */
    public const UNKNOWN = 'unknown';

    /** Points, and the declared maximum contradicts the declared cotações. */
    public const AMBIGUOUS = 'ambiguous';

    /**
     * @param  numeric-string|null  $maximum
     * @param  numeric-string|null  $declaredMaximum
     * @param  numeric-string|null  $sumOfQuestions
     */
    private function __construct(
        public string $kind,
        public ?string $maximum = null,
        public ?string $declaredMaximum = null,
        public ?string $sumOfQuestions = null,
    ) {}

    public static function of(CanonicalCorrectionGrid $grid): self
    {
        if (! $grid->source->statesOverallScoreInPoints()) {
            return new self(self::PERCENT);
        }

        $declared = self::positive($grid->instrument->sourceTotal);
        $sum = self::sumOfQuestions($grid);

        if ($declared !== null && $sum !== null
            && Bc::compare(Bc::round(Bc::sub($declared, $sum), 4, 'half_up'), '0') !== 0) {
            return new self(self::AMBIGUOUS, null, $declared, $sum);
        }

        $maximum = $declared ?? $sum;

        return $maximum === null
            ? new self(self::UNKNOWN, null, $declared, $sum)
            : new self(self::POINTS, $maximum, $declared, $sum);
    }

    public function isKnown(): bool
    {
        return $this->kind === self::PERCENT || $this->kind === self::POINTS;
    }

    /**
     * Whether the source's number changes on the way in — points out of
     * something other than 100. Worth telling the teacher, so 40 in the file and
     * 80 % on the screen is explained rather than surprising.
     */
    public function converts(): bool
    {
        return $this->kind === self::POINTS
            && $this->maximum !== null
            && Bc::compare($this->maximum, '100') !== 0;
    }

    /**
     * The student's result as a plain number out of 100, or null.
     *
     * Null when the source states no score, when the score does not parse, and
     * whenever the scale is not known: a result that cannot be placed safely is
     * not a result, and certainly not a zero (§3, §5).
     */
    public function percentOf(CanonicalStudent $student): ?string
    {
        $value = $student->scorePercent();

        if ($value === null || $this->kind === self::PERCENT) {
            return $value;
        }

        if ($this->kind !== self::POINTS || $this->maximum === null) {
            return null;
        }

        return Bc::round(Bc::mul(Bc::div(Bc::of($value), $this->maximum), '100'), 4, 'half_up');
    }

    /**
     * The sentence the teacher reads when the scale is not known, or null when
     * it is.
     */
    public function refusal(): ?string
    {
        return match ($this->kind) {
            self::UNKNOWN => (string) __('Esta ficha não indica a cotação total, por isso não é possível converter o total de cada aluno em percentagem com segurança. Nada foi importado. Escolha «Resultados por grupos» ou «Detalhe por perguntas».'),
            self::AMBIGUOUS => (string) __('A ficha declara um total de :declared pontos, mas as cotações das perguntas somam :sum. Não é possível saber sobre quanto está o total de cada aluno. Nada foi importado. Escolha «Resultados por grupos» ou «Detalhe por perguntas».', [
                'declared' => self::display((string) $this->declaredMaximum),
                'sum' => self::display((string) $this->sumOfQuestions),
            ]),
            default => null,
        };
    }

    /**
     * Positive numeric-string, or null — a maximum of zero places nothing.
     *
     * @return numeric-string|null
     */
    private static function positive(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = str_replace([' ', ','], ['', '.'], trim($value));

        if (! is_numeric($value)) {
            return null;
        }

        $value = Bc::of($value);

        return Bc::compare($value, '0') > 0 ? $value : null;
    }

    /**
     * The sum of the cotações the file declares, or null when any question
     * declares none (a partial sum is not a maximum).
     *
     * @return numeric-string|null
     */
    private static function sumOfQuestions(CanonicalCorrectionGrid $grid): ?string
    {
        if ($grid->items === []) {
            return null;
        }

        $sum = '0';

        foreach ($grid->items as $item) {
            $points = self::positive($item->pointsPossible);

            if ($points === null) {
                return null;
            }

            $sum = Bc::add($sum, $points);
        }

        return $sum;
    }

    private static function display(string $value): string
    {
        $value = str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;

        return str_replace('.', ',', $value);
    }
}
