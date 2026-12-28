<?php

namespace App\Domain\HigherEducation;

/**
 * As contas de um estudante numa grelha, sem float: pontos obtidos, cotação aplicável (a total
 * menos as questões não aplicáveis) e o que já está corrigido. Só uma grelha COMPLETA tem uma
 * classificação; o resto é provisório e nunca se transfere.
 */
final readonly class GridTally
{
    private const SCALE = 2;

    /**
     * @param  numeric-string  $obtained
     * @param  numeric-string  $applicable
     * @param  numeric-string  $corrected
     */
    private function __construct(
        public string $obtained,
        public string $applicable,
        public string $corrected,
    ) {}

    /**
     * @param  array<int|string, numeric-string>  $maxByItem
     * @param  array<int|string, array{state: string, points: numeric-string|null}>  $cellByItem
     */
    public static function of(array $maxByItem, array $cellByItem): self
    {
        $obtained = '0.00';
        $applicable = '0.00';
        $corrected = '0.00';

        foreach ($maxByItem as $item => $max) {
            $cell = $cellByItem[$item] ?? null;
            $state = $cell['state'] ?? 'pending';

            if ($state === 'not_applicable') {
                continue;
            }

            $applicable = bcadd($applicable, $max, self::SCALE);

            if ($state === 'scored' || $state === 'blank') {
                $corrected = bcadd($corrected, $max, self::SCALE);
                $obtained = bcadd($obtained, $state === 'scored' ? ($cell['points'] ?? '0') : '0', self::SCALE);
            }
        }

        return new self($obtained, $applicable, $corrected);
    }

    /** @return numeric-string */
    public function pending(): string
    {
        return bcsub($this->applicable, $this->corrected, self::SCALE);
    }

    public function isComplete(): bool
    {
        return bccomp($this->applicable, '0', self::SCALE) > 0 && bccomp($this->pending(), '0', self::SCALE) === 0;
    }

    public function isStarted(): bool
    {
        return bccomp($this->corrected, '0', self::SCALE) > 0;
    }

    /**
     * O valor na escala da prova (obtido × escala ÷ aplicável), truncado a duas casas: nunca
     * arredonda para cima. O cálculo do regime usa a fração exata, não este valor.
     *
     * @param  numeric-string  $scale
     * @return numeric-string
     */
    public function onScale(string $scale): string
    {
        return bcdiv(bcmul($this->obtained, $scale, 4), $this->applicable, self::SCALE);
    }

    /**
     * A percentagem sobre o que já está corrigido (uma casa, truncada), só para mostrar.
     *
     * @return numeric-string|null
     */
    public function provisionalPercent(): ?string
    {
        return $this->isStarted() ? bcdiv(bcmul($this->obtained, '100', 4), $this->corrected, 1) : null;
    }
}
