<?php

namespace App\Support\Entitlements;

use App\Support\HigherEducation\ExperimentalPeriod;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * As capacidades em DISPONIBILIZAÇÃO EXPERIMENTAL (D12 da E13; decisão de
 * 2026-12-09): concedem-se pelos mecanismos de concessão existentes (atribuição
 * direta ou código, ADR-0015), com uma duração INDICATIVA de 90 dias, renovável e
 * revogável. Não estão em nenhum plano, e os planos não mudam.
 *
 * Quando a concessão termina (expira ou é revogada) NADA PEDAGÓGICO SE APAGA: a
 * capacidade volta à resposta do plano — `Locked`, a área fecha — e os dados
 * ficam sujeitos às regras normais de exportação, encerramento e conservação
 * (docs/backoffice.md, «Disponibilizar Acompanhamento»).
 */
final class ExperimentalCapabilities
{
    /**
     * @var list<string>
     */
    public const KEYS = [
        'accompaniment',
        'higher_education',
    ];

    /** A duração indicativa de uma concessão experimental, e de cada renovação. */
    public const DEFAULT_DAYS = 90;

    /**
     * A duração SUGERIDA no Backoffice, em dias a contar de $from. O Ensino Superior tem uma fase
     * experimental com fim marcado (`ExperimentalPeriod`): sugere-se chegar a esse dia. Sem data
     * configurada, ou já alcançada, e nas restantes capacidades, vale a indicativa. Numa atribuição
     * que junta o Superior a outra capacidade experimental, a outra nunca recebe mais do que a sua.
     *
     * @param  array<int, mixed>  $moduleKeys
     */
    public static function suggestedDays(array $moduleKeys, ?CarbonInterface $from = null): int
    {
        if (! in_array('higher_education', $moduleKeys, true)) {
            return self::DEFAULT_DAYS;
        }

        $days = self::daysToHigherEducationEnd($from);

        if ($days === null) {
            return self::DEFAULT_DAYS;
        }

        $others = array_diff(array_intersect(self::KEYS, array_filter($moduleKeys, 'is_string')), ['higher_education']);

        return $others === [] ? $days : min($days, self::DEFAULT_DAYS);
    }

    /**
     * O dia em que termina a fase experimental do Ensino Superior, só enquanto a sugestão pode lá
     * chegar (configurado e depois do dia de $from).
     */
    public static function higherEducationEndsOn(?CarbonInterface $from = null): ?CarbonImmutable
    {
        return self::daysToHigherEducationEnd($from) === null ? null : ExperimentalPeriod::endsAt((string) config('app.timezone'));
    }

    /**
     * O termo de uma atribuição de $days dias a contar de $startsAt. Uma atribuição do Superior que
     * acabe no último dia da fase experimental vale até ao fim desse dia, e não até à hora em que foi
     * feita.
     *
     * @param  array<int, mixed>  $moduleKeys
     */
    public static function expiresAt(array $moduleKeys, CarbonInterface $startsAt, int $days): CarbonImmutable
    {
        $expires = CarbonImmutable::instance($startsAt)->addDays($days);
        $timezone = (string) config('app.timezone');
        $end = in_array('higher_education', $moduleKeys, true) ? ExperimentalPeriod::endsAt($timezone) : null;

        if ($end === null || $expires->setTimezone($timezone)->toDateString() !== $end->toDateString()) {
            return $expires;
        }

        // Sem microssegundos: o MySQL arredondá-los-ia para o dia seguinte.
        return $end->startOfSecond();
    }

    private static function daysToHigherEducationEnd(?CarbonInterface $from): ?int
    {
        $timezone = (string) config('app.timezone');
        $end = ExperimentalPeriod::endsAt($timezone);

        if ($end === null) {
            return null;
        }

        $start = CarbonImmutable::instance($from ?? CarbonImmutable::now())->setTimezone($timezone)->startOfDay();
        $days = (int) round($start->diffInDays($end->startOfDay()));

        return $days >= 1 ? $days : null;
    }

    /**
     * @param  array<int, mixed>  $moduleKeys
     */
    public static function includesAny(array $moduleKeys): bool
    {
        return array_intersect(self::KEYS, array_filter($moduleKeys, 'is_string')) !== [];
    }
}
