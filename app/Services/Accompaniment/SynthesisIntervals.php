<?php

namespace App\Services\Accompaniment;

use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use Carbon\CarbonImmutable;

/**
 * OS INTERVALOS DE UMA SÍNTESE DE AVALIAÇÃO (E13): três atalhos e o intervalo à escolha,
 * todos contados no DIA DA ORGANIZAÇÃO (o seu fuso, `Organization::today()`), e nunca
 * para lá de hoje — uma síntese descreve o que já aconteceu.
 *
 *  - `period`: o período letivo em curso, do início dele até hoje;
 *  - `last_30_days`: os últimos 30 dias, hoje incluído;
 *  - `school_year`: o ano letivo em curso, do início dele até hoje;
 *  - `custom`: duas datas, a primeira não depois da segunda, a segunda até hoje.
 *
 * Um atalho sem ano ou período no calendário da organização não se oferece.
 */
final class SynthesisIntervals
{
    public const PRESETS = ['period', 'last_30_days', 'school_year', 'custom'];

    /** O intervalo mais longo que uma síntese aceita (um ano letivo e uma margem). */
    public const MAX_DAYS = 400;

    /**
     * @return list<array{key: string, label: string, starts_on: string, ends_on: string}>
     */
    public function presets(CarbonImmutable $today): array
    {
        $presets = [];
        $day = $today->toDateString();
        $year = AcademicYear::containing($day);

        if ($year !== null) {
            $period = AcademicPeriod::query()
                ->where('academic_year_id', $year->getKey())
                ->whereDate('starts_on', '<=', $day)
                ->whereDate('ends_on', '>=', $day)
                ->orderBy('sequence')
                ->first();

            if ($period !== null) {
                $presets[] = ['key' => 'period', 'label' => (string) $period->label, 'starts_on' => $period->starts_on->toDateString(), 'ends_on' => $day];
            }
        }

        $presets[] = ['key' => 'last_30_days', 'label' => 'Últimos 30 dias', 'starts_on' => $today->subDays(29)->toDateString(), 'ends_on' => $day];

        if ($year !== null) {
            $presets[] = ['key' => 'school_year', 'label' => 'Ano letivo '.$year->label, 'starts_on' => $year->starts_on->toDateString(), 'ends_on' => $day];
        }

        return $presets;
    }

    /**
     * O intervalo pedido, ou a mensagem que diz porque não serve.
     *
     * @return array{starts_on: CarbonImmutable, ends_on: CarbonImmutable, label: string, preset: string}|string
     */
    public function resolve(string $preset, ?string $startsOn, ?string $endsOn, CarbonImmutable $today): array|string
    {
        if ($preset !== 'custom') {
            foreach ($this->presets($today) as $row) {
                if ($row['key'] === $preset) {
                    $from = CarbonImmutable::parse($row['starts_on']);
                    $to = CarbonImmutable::parse($row['ends_on']);

                    return ['starts_on' => $from, 'ends_on' => $to, 'label' => $row['label'].' · '.$this->range($from, $to), 'preset' => $preset];
                }
            }

            return (string) __('Este intervalo não está disponível no calendário da organização. Escolha outro.');
        }

        if ($startsOn === null || $endsOn === null) {
            return (string) __('Indique o início e o fim do intervalo.');
        }

        $from = CarbonImmutable::parse($startsOn)->startOfDay();
        $to = CarbonImmutable::parse($endsOn)->startOfDay();

        if ($from->greaterThan($to)) {
            return (string) __('O início do intervalo não pode ser depois do fim.');
        }

        if ($to->toDateString() > $today->toDateString()) {
            return (string) __('O intervalo termina, no máximo, hoje: uma síntese descreve o que já foi registado.');
        }

        if ($from->diffInDays($to) + 1 > self::MAX_DAYS) {
            return (string) __('O intervalo não pode ter mais de :days dias.', ['days' => self::MAX_DAYS]);
        }

        return ['starts_on' => $from, 'ends_on' => $to, 'label' => $this->range($from, $to), 'preset' => 'custom'];
    }

    private function range(CarbonImmutable $from, CarbonImmutable $to): string
    {
        return $from->format('d/m/Y').' a '.$to->format('d/m/Y');
    }
}
