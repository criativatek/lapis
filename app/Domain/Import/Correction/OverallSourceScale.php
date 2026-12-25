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
 * Nothing is inferred. The maximum is the one the file DECLARES in the Total
 * header («Total (Máximo: 50)»). The cotações the file declares question by
 * question are used only to check it: they could be told apart from the
 * maximum by a bonus or an optional question nobody has shown this reader, so
 * they never stand in for it — with one exception that needs no inference: a
 * header with no maximum over cotações that add up to exactly 100, where
 * points already ARE the percentage and nothing is converted. The scale is not known with confidence — and no
 * percentage is produced — when the header declares no maximum, when the
 * cotações add up to something else (beyond the one-cent tolerance the
 * reconciliation already uses), or when a student's total exceeds the maximum.
 * The import is then refused with a sentence that says why, never written in
 * silence.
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
     * Points, and some student's total is above the declared maximum — even
     * within the one-cent tolerance: a result over 100 % is not something to
     * round away, and RecordScores would refuse it anyway. Refused, never
     * capped.
     */
    public const EXCEEDED = 'exceeded';

    /** No student has a total at all (the file has no Total column): nothing to convert. */
    public const NONE = 'none';

    /** Same tolerance as BuildImportPreview::TOLERANCE: the precision Intuitivo writes. */
    private const TOLERANCE = '0.01';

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
        public int $studentsAboveMaximum = 0,
    ) {}

    /**
     * With a mapping, only rows it assigns to an enrolment are held against
     * the maximum: a test row, or a row left out, above it does not block the
     * class. On the very first preview no row is assigned yet, so none is held
     * against it until the rows are matched — the confirmation applies the same
     * rule to the same mapping, so the two never disagree. Without a mapping
     * at all (null), every row counts.
     */
    public static function of(CanonicalCorrectionGrid $grid, ?ImportMapping $mapping = null): self
    {
        if (! $grid->source->statesOverallScoreInPoints()) {
            return new self(self::PERCENT);
        }

        $scored = array_filter($grid->students, fn (CanonicalStudent $student): bool => $student->scorePercent() !== null);

        // «This file carries no classification» is the true sentence then, and
        // the simple mode already says it (noOverallResults).
        if ($scored === []) {
            return new self(self::NONE);
        }

        $declared = self::positive($grid->instrument->sourceTotal);
        $sum = self::sumOfQuestions($grid);

        // No maximum declared, and the cotações add up to exactly 100: points
        // and percentage are the same number, so there is nothing to convert
        // and nothing to guess. These files imported correctly before and keep
        // doing so. Any other sum is refused.
        if ($declared === null && $sum !== null && Bc::compare($sum, '100') === 0) {
            $declared = $sum;
        } elseif ($declared === null) {
            return new self(self::UNKNOWN, null, null, $sum);
        }

        if ($sum !== null && Bc::compare(self::absolute(Bc::sub($declared, $sum)), self::TOLERANCE) > 0) {
            return new self(self::AMBIGUOUS, null, $declared, $sum);
        }

        $above = 0;

        foreach ($grid->students as $student) {
            if ($mapping !== null && $mapping->enrollmentFor($student->sourceKey) === null) {
                continue; // Left out or not yet matched: never written, never blocks.
            }

            $points = $student->scorePercent();

            if ($points !== null && Bc::compare(Bc::of($points), $declared) > 0) {
                $above++;
            }
        }

        return $above > 0
            ? new self(self::EXCEEDED, null, $declared, $sum, $above)
            : new self(self::POINTS, $declared, $declared, $sum);
    }

    public function isKnown(): bool
    {
        return in_array($this->kind, [self::PERCENT, self::POINTS, self::NONE], true);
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
            self::UNKNOWN => (string) __('Esta ficha não declara o total máximo no cabeçalho «Total», por isso não é possível converter o total de cada aluno em percentagem com segurança. Nada foi importado. Escolha «Resultados por grupos» ou «Detalhe por perguntas».'),
            self::EXCEEDED => (string) trans_choice(
                '{1}1 aluno tem um total acima do máximo da ficha (:maximum pontos). Não é possível convertê-lo em percentagem com segurança. Nada foi importado. Confirme o ficheiro ou escolha «Detalhe por perguntas».'
                    .'|[2,*]:count alunos têm um total acima do máximo da ficha (:maximum pontos). Não é possível convertê-los em percentagem com segurança. Nada foi importado. Confirme o ficheiro ou escolha «Detalhe por perguntas».',
                $this->studentsAboveMaximum,
                ['count' => $this->studentsAboveMaximum, 'maximum' => self::display((string) $this->declaredMaximum)],
            ),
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

    /**
     * @param  numeric-string  $value
     * @return numeric-string
     */
    private static function absolute(string $value): string
    {
        return Bc::compare($value, '0') < 0 ? Bc::sub('0', $value) : $value;
    }

    private static function display(string $value): string
    {
        $value = str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;

        return str_replace('.', ',', $value);
    }
}
