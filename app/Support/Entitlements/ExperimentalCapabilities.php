<?php

namespace App\Support\Entitlements;

use App\Support\ExperimentalAreas\ExperimentalAreas;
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
     * experimental com fim marcado (`ExperimentalPeriod`), e uma área experimental pode ter a sua
     * (`ExperimentalArea::endsAt`): sugere-se chegar a esse dia. Sem data configurada, ou já
     * alcançada, e nas restantes capacidades, vale a indicativa. Numa atribuição que junta várias
     * capacidades experimentais, nenhuma recebe mais do que a sua: vale a menor.
     *
     * Sem nenhuma área experimental com data, o resultado é exatamente o de antes (o Superior com o
     * seu fim, as outras com a indicativa).
     *
     * @param  array<int, mixed>  $moduleKeys
     */
    public static function suggestedDays(array $moduleKeys, ?CarbonInterface $from = null): int
    {
        $present = array_values(array_intersect(self::KEYS, array_filter($moduleKeys, 'is_string')));

        if ($present === []) {
            return self::DEFAULT_DAYS;
        }

        return min(array_map(
            fn (string $key): int => self::daysToEnd(self::experimentEndOf($key), $from) ?? self::DEFAULT_DAYS,
            $present,
        ));
    }

    /**
     * A duração sugerida de cada capacidade experimental sozinha, para os formulários do Backoffice
     * combinarem como o servidor (a menor das escolhidas), sem repetir a regra no cliente.
     *
     * @return array<string, int>
     */
    public static function suggestedDaysByKey(?CarbonInterface $from = null): array
    {
        $days = [];

        foreach (self::KEYS as $key) {
            $days[$key] = self::suggestedDays([$key], $from);
        }

        return $days;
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
     * O termo de uma atribuição de $days dias a contar de $startsAt. Uma atribuição do Superior (ou de
     * uma área experimental com data) que acabe no último dia da experimentação vale até ao fim desse
     * dia, e não até à hora em que foi feita.
     *
     * @param  array<int, mixed>  $moduleKeys
     */
    public static function expiresAt(array $moduleKeys, CarbonInterface $startsAt, int $days): CarbonImmutable
    {
        $expires = CarbonImmutable::instance($startsAt)->addDays($days);
        $timezone = (string) config('app.timezone');

        foreach (array_intersect(self::KEYS, array_filter($moduleKeys, 'is_string')) as $key) {
            $end = self::experimentEndOf($key);

            if ($end !== null && $expires->setTimezone($timezone)->toDateString() === $end->toDateString()) {
                // Sem microssegundos: o MySQL arredondá-los-ia para o dia seguinte.
                return $end->startOfSecond();
            }
        }

        return $expires;
    }

    /**
     * O fim marcado da experimentação de uma capacidade, no fuso da aplicação: o Superior pela sua
     * fase experimental, uma área registada pela sua data. `null` = sem fim marcado.
     */
    private static function experimentEndOf(string $key): ?CarbonImmutable
    {
        $timezone = (string) config('app.timezone');

        if ($key === 'higher_education') {
            return ExperimentalPeriod::endsAt($timezone);
        }

        return ExperimentalAreas::find($key)?->endsAt($timezone);
    }

    private static function daysToEnd(?CarbonImmutable $end, ?CarbonInterface $from): ?int
    {
        if ($end === null) {
            return null;
        }

        $timezone = (string) config('app.timezone');
        $start = CarbonImmutable::instance($from ?? CarbonImmutable::now())->setTimezone($timezone)->startOfDay();
        $days = (int) round($start->diffInDays($end->startOfDay()));

        return $days >= 1 ? $days : null;
    }

    private static function daysToHigherEducationEnd(?CarbonInterface $from): ?int
    {
        return self::daysToEnd(ExperimentalPeriod::endsAt((string) config('app.timezone')), $from);
    }

    /**
     * @param  array<int, mixed>  $moduleKeys
     */
    public static function includesAny(array $moduleKeys): bool
    {
        return array_intersect(self::KEYS, array_filter($moduleKeys, 'is_string')) !== [];
    }
}
