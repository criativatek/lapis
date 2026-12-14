<?php

namespace App\Support\Interventions;

use App\Models\Intervention;
use App\Models\InterventionSupportMeasure;
use App\Models\InterventionType;
use App\Models\SupportMeasureCode;

/**
 * O CONTEÚDO DE UMA ADAPTAÇÃO CURRICULAR (EE06, parte 1; docs/domain-model.md §10.14) — o ponto
 * único onde se pergunta «esta medida é uma adaptação curricular?» e «o que diz o bloco?».
 *
 * QUANDO SE APLICA: a medida é, ou inclui, uma adaptação curricular não significativa (artigo
 * 9.º, n.º 2, alínea b)) ou significativa (artigo 10.º, n.º 4, alínea b)) — pelo tipo ou pelas
 * medidas legais associadas. Os códigos são os mesmos nas redações de 2018 e de 2027.
 *
 * O QUE DIZ: quatro elementos curtos, todos opcionais. Três têm coluna própria, cifrada; o
 * quarto, «Estratégias e recursos», é a estratégia que a medida já tinha (`strategy_label`) —
 * nunca uma segunda cópia. Sem nenhum dos três elementos próprios não há bloco (null): a medida
 * lê-se como sempre se leu.
 *
 * PARA QUEM: quem chama já decidiu quem lê (StudentReadingTable::CURRICULAR_ADAPTATION). Nunca
 * no Mapa de Medidas, na Pauta, no pacote de reunião, na pesquisa, em emails ou títulos, nem em
 * contexto de IA.
 *
 * Quem chama em lista deve trazer `supportMeasures` carregado.
 */
final class CurricularAdaptationContent
{
    /** As colunas próprias do bloco, todas `encrypted` em Intervention. */
    public const COLUMNS = ['curricular_changes', 'curricular_expectations', 'curricular_assessment'];

    /** O máximo de carateres de cada elemento. */
    public const MAX_LENGTH = 1000;

    public static function appliesTo(Intervention $intervention): bool
    {
        return in_array($intervention->intervention_type, [
            InterventionType::NonSignificantCurricularAdaptation,
            InterventionType::SignificantCurricularAdaptation,
        ], true)
            || self::isAdaptationCode($intervention->support_measure_code)
            || $intervention->supportMeasures->contains(
                fn (InterventionSupportMeasure $measure): bool => self::isAdaptationCode($measure->support_measure_code),
            );
    }

    /**
     * Os quatro elementos, para ler; null quando não se aplica ou nada foi escrito no bloco.
     *
     * @return array{changes: string|null, expectations: string|null, strategies: string|null, assessment: string|null}|null
     */
    public static function for(Intervention $intervention): ?array
    {
        $changes = self::text($intervention->curricular_changes);
        $expectations = self::text($intervention->curricular_expectations);
        $assessment = self::text($intervention->curricular_assessment);

        if (($changes === null && $expectations === null && $assessment === null) || ! self::appliesTo($intervention)) {
            return null;
        }

        return [
            'changes' => $changes,
            'expectations' => $expectations,
            'strategies' => PedagogicalText::meaningful($intervention->strategy_label),
            'assessment' => $assessment,
        ];
    }

    /**
     * «Como se avalia» (critérios, tipo de tarefa, cotação): o que o professor lê ao preparar um
     * elemento de avaliação. Null quando não se aplica ou não foi escrito.
     */
    public static function assessmentFor(Intervention $intervention): ?string
    {
        $assessment = self::text($intervention->curricular_assessment);

        return $assessment !== null && self::appliesTo($intervention) ? $assessment : null;
    }

    private static function isAdaptationCode(?SupportMeasureCode $code): bool
    {
        return $code === SupportMeasureCode::NonSignificantCurricularAdaptation
            || $code === SupportMeasureCode::SignificantCurricularAdaptation;
    }

    private static function text(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
