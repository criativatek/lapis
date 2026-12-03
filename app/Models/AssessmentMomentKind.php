<?php

namespace App\Models;

/**
 * QUE MOMENTO DA AVALIAÇÃO um momento de consolidação identifica.
 *
 * `YearFinal` nasce quando o professor guarda a Pauta da ÚLTIMA unidade temporal
 * do ano com o título estrutural do final de ano (ConsolidateAssessmentMoment::kindFor).
 * O «final de semestre» NÃO é um tipo à parte: é um
 * `PeriodFinal` cujo período é um semestre — o rótulo deriva do período a que
 * o momento pertence (`displayLabel`), nunca de uma palavra escrita aqui (§6).
 */
enum AssessmentMomentKind: string
{
    case Interim = 'interim';
    case PeriodFinal = 'period_final';
    case YearFinal = 'year_final';
    case Custom = 'custom';

    /** O tipo, sozinho: «Intercalar», «Final de período», … */
    public function label(): string
    {
        return match ($this) {
            self::Interim => 'Intercalar',
            self::PeriodFinal => 'Final de período',
            self::YearFinal => 'Final do ano letivo',
            self::Custom => 'Personalizado',
        };
    }

    /**
     * O tipo, dito com o nome que a escola deu ao período: «Final — 1.º
     * Semestre». O período vem do que ficou guardado no conteúdo congelado, e
     * nunca da configuração de hoje.
     */
    public function displayLabel(?string $periodLabel): string
    {
        return match ($this) {
            self::PeriodFinal => $periodLabel === null || $periodLabel === '' ? 'Final de período' : 'Final — '.$periodLabel,
            default => $this->label(),
        };
    }
}
