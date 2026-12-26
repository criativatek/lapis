<?php

namespace App\Support\HigherEducation;

use Carbon\CarbonImmutable;

/**
 * O período oficial de experimentação do ensino superior, definido num só sítio
 * (`lapis.higher_education.experimental_until`, último dia incluído). Sem data, ou com uma data
 * passada ou ilegível, a ativação autónoma fica fechada: não se inventa uma validade.
 */
final class ExperimentalPeriod
{
    /**
     * A versão do aviso que se aceita ao ativar. PROPOSTA «a aprovar»
     * (textos-legais-F1-F4-20261226/AVISO-FASE-EXPERIMENTAL). Mudar o texto muda a versão.
     */
    public const CONDITIONS_VERSION = 'experimental-2026-12-26-a-aprovar';

    public static function endsAt(string $timezone): ?CarbonImmutable
    {
        $value = config('lapis.higher_education.experimental_until');

        if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts) !== 1
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        $end = CarbonImmutable::createFromFormat('!Y-m-d', $value, $timezone)?->endOfDay();

        return $end === null || $end->isPast() ? null : $end->setTimezone((string) config('app.timezone'));
    }
}
