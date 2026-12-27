<?php

namespace App\Domain\HigherEducation;

/**
 * A fração exata de uma grelha só vale enquanto for a da classificação registada: obtido × escala ÷
 * aplicável, truncado a duas casas, tem de dar o `score`. Uma alteração feita sem a tocar (uma versão
 * anterior da aplicação depois de uma reversão, um restauro incoerente) deixa de a usar.
 */
final class GridFraction
{
    /**
     * @param  numeric-string|null  $score
     * @param  numeric-string|null  $rawPoints
     * @param  numeric-string|null  $rawMax
     * @param  numeric-string  $scale
     */
    public static function applies(?string $score, ?string $rawPoints, ?string $rawMax, string $scale): bool
    {
        return $score !== null && $rawPoints !== null && $rawMax !== null && bccomp($rawMax, '0', 2) > 0
            && bccomp(bcdiv(bcmul($rawPoints, $scale, 4), $rawMax, 2), $score, 2) === 0;
    }
}
