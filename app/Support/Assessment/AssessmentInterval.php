<?php

namespace App\Support\Assessment;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * O INTERVALO PRÓPRIO de um momento personalizado: «de 3 de novembro a 12 de
 * dezembro», as duas datas inclusivas.
 *
 * É só um par de datas e as duas leituras que dele nascem, ambas pelo MESMO
 * motor e pelo mesmo corte por data (AssessmentCutoff):
 *
 *  - a LEITURA CIRCUNSCRITA conta só os elementos aplicados DENTRO do
 *    intervalo (`window()`);
 *  - a LEITURA ACUMULADA vai do início do ano até à data final (`upTo()`).
 *
 * Qual unidade temporal responde pelo momento, e com que âmbito do motor se
 * lê a circunscrita, decide-se em CaptureEvaluationSheet — é onde estão o
 * calendário e a regra, documentada ali.
 */
final readonly class AssessmentInterval
{
    public CarbonImmutable $startsOn;

    public CarbonImmutable $endsOn;

    public function __construct(DateTimeInterface|string $startsOn, DateTimeInterface|string $endsOn)
    {
        $this->startsOn = CarbonImmutable::parse($startsOn)->startOfDay();
        $this->endsOn = CarbonImmutable::parse($endsOn)->startOfDay();
    }

    /** Só quando as duas datas existem; só uma delas nunca é um intervalo. */
    public static function maybe(DateTimeInterface|string|null $startsOn, DateTimeInterface|string|null $endsOn): ?self
    {
        return $startsOn === null || $endsOn === null ? null : new self($startsOn, $endsOn);
    }

    /** O corte que conta só o que foi aplicado entre as duas datas. */
    public function window(): AssessmentCutoff
    {
        return AssessmentCutoff::between($this->startsOn, $this->endsOn);
    }

    /** O corte que conta tudo até à data final, do início do ano. */
    public function upTo(): AssessmentCutoff
    {
        return AssessmentCutoff::on($this->endsOn);
    }

    private const array MONTHS = ['jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez'];

    /** «12 dez 2026» — o ano só quando se pede. */
    public static function dayLabel(DateTimeInterface|string $day, bool $withYear = true): string
    {
        $date = CarbonImmutable::parse($day);

        return $date->day.' '.self::MONTHS[$date->month - 1].($withYear ? ' '.$date->year : '');
    }

    /**
     * «3 nov – 12 dez 2026». O ano da data inicial só se diz quando difere do
     * da final (um ano letivo atravessa a viragem): «3 nov 2026 – 12 jan 2027».
     * Um intervalo de um só dia diz só esse dia.
     */
    public static function label(DateTimeInterface|string $startsOn, DateTimeInterface|string $endsOn): string
    {
        $start = CarbonImmutable::parse($startsOn);
        $end = CarbonImmutable::parse($endsOn);

        if ($start->isSameDay($end)) {
            return self::dayLabel($end);
        }

        return self::dayLabel($start, $start->year !== $end->year).' – '.self::dayLabel($end);
    }

    /** «Leitura acumulada do ano (até 12 dez 2026)». */
    public static function accumulatedReadingLabel(DateTimeInterface|string $endsOn): string
    {
        return 'Leitura acumulada do ano (até '.self::dayLabel($endsOn).')';
    }

    /**
     * As datas literais, como o conteúdo congelado as guarda.
     *
     * @return array{starts_on: string, ends_on: string}
     */
    public function toPayload(): array
    {
        return ['starts_on' => $this->startsOn->toDateString(), 'ends_on' => $this->endsOn->toDateString()];
    }
}
