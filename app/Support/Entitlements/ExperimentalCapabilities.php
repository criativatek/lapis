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
     * configurada, ou já alcançada, e nas restantes capacidades, vale a indicativa.
     *
     * @param  array<int, mixed>  $moduleKeys
     */
    public static function suggestedDays(array $moduleKeys, ?CarbonInterface $from = null): int
    {
        if (! in_array('higher_education', $moduleKeys, true)) {
            return self::DEFAULT_DAYS;
        }

        $timezone = (string) config('app.timezone');
        $end = ExperimentalPeriod::endsAt($timezone);

        if ($end === null) {
            return self::DEFAULT_DAYS;
        }

        $start = CarbonImmutable::instance($from ?? CarbonImmutable::now())->setTimezone($timezone)->startOfDay();
        $days = (int) round($start->diffInDays($end->setTimezone($timezone)->startOfDay()));

        return $days >= 1 ? $days : self::DEFAULT_DAYS;
    }

    /**
     * @param  array<int, mixed>  $moduleKeys
     */
    public static function includesAny(array $moduleKeys): bool
    {
        return array_intersect(self::KEYS, array_filter($moduleKeys, 'is_string')) !== [];
    }
}
