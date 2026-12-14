<?php

namespace App\Services\Reporting\Sections;

use App\Services\Reporting\Narrative\Phrase;
use App\Services\Reporting\Sections\Synthesis\SynthesisWriting as W;

/**
 * UMA MEDIDA EM TRÊS BLOCOS, SEMPRE SEPARADOS E PELA MESMA ORDEM (EE21; docs/domain-model.md
 * §10.17): o que estava PREVISTO, o que ficou REGISTADO SOBRE A APLICAÇÃO e a APRECIAÇÃO DA
 * EFICÁCIA. Serve a síntese de avaliação e o relatório individual.
 *
 * NENHUM BLOCO SE DEDUZ DE OUTRO. Sem exceções registadas não se escreve que a medida foi
 * aplicada: escreve-se que não há informação. Não há percentagens de aplicação, nem resultados de
 * elementos junto da apreciação — lado a lado sugeririam uma causa que ninguém registou.
 */
final class MeasureBlocks
{
    public const NOT_ASSESSED = 'Não avaliada.';

    public const NO_APPLICATION = 'Sem informação registada sobre a aplicação.';

    /** Para quem não leciona a turma: dita sempre, haja ou não alguma exceção registada. */
    public const WITHHELD = 'O que se regista sobre a aplicação em elementos de avaliação é de quem leciona a turma e não se inclui.';

    /**
     * @param  array<string, mixed>  $measure  MeasureFacts::row()
     */
    public static function title(array $measure): string
    {
        $name = W::cell($measure['designation'] ?? null);
        $adaptation = $measure['adaptation'] ?? null;

        return match (true) {
            $adaptation === null => $name,
            $name === '—' => 'Adaptação ao processo de avaliação: '.$adaptation,
            default => $name.' — adaptação ao processo de avaliação: '.$adaptation,
        };
    }

    /**
     * A medida inteira: a linha que a identifica e os três blocos, como uma lista.
     *
     * @param  array<string, mixed>  $measure
     */
    public static function write(array $measure, string $scope): string
    {
        $lead = self::title($measure).' ('.implode('; ', array_filter([$scope, W::cell($measure['status_label'] ?? null)], fn (string $part): bool => $part !== '')).')';

        return $lead."\n".implode("\n", array_map(fn (string $item): string => Phrase::ITEM_MARKER.self::oneLine($item), [
            'Previsto: '.self::planned($measure),
            'Registado sobre a aplicação: '.self::application($measure),
            'Apreciação da eficácia: '.self::assessment($measure),
        ]));
    }

    /**
     * @param  array<string, mixed>  $measure
     */
    private static function planned(array $measure): string
    {
        $sentences = ['Desde '.W::date($measure['started_on'] ?? null)
            .(($measure['expected_end_on'] ?? null) === null ? '' : ', vigência até '.W::date($measure['expected_end_on']))
            .(($measure['concluded_on'] ?? null) === null ? '' : ', concluída a '.W::date($measure['concluded_on'])).'.'];

        // A concretização da adaptação curricular, TAL COMO ESCRITA; o que não foi escrito omite-se.
        foreach (['changes' => 'O que se adapta', 'expectations' => 'O que se espera do aluno', 'assessment' => 'Como se avalia'] as $element => $label) {
            if (($measure['curricular_adaptation'][$element] ?? null) !== null) {
                $sentences[] = W::sentence($label.': '.W::quote((string) $measure['curricular_adaptation'][$element]));
            }
        }

        if (($measure['strategy'] ?? null) !== null) {
            $sentences[] = W::sentence('Estratégia registada: '.W::quote((string) $measure['strategy']));
        }

        return implode(' ', $sentences);
    }

    /**
     * @param  array<string, mixed>  $measure
     */
    private static function application(array $measure): string
    {
        if (! ($measure['detail'] ?? false)) {
            return 'É de quem leciona a turma e não se inclui.';
        }

        $sentences = [];

        foreach ((array) ($measure['reviews'] ?? []) as $review) {
            if (($review['implementation_label'] ?? null) !== null) {
                $sentences[] = W::sentence('Revisão de '.W::date($review['date'] ?? null).': implementação — '.$review['implementation_label']);
            }
        }

        $withheld = (bool) ($measure['exceptions_withheld'] ?? false);

        foreach ((array) ($measure['exceptions'] ?? []) as $exception) {
            $sentences[] = W::sentence(W::quote((string) $exception['element']).', de '.W::date($exception['date'] ?? null).': '.$exception['outcome_label']
                .(($exception['note'] ?? null) === null ? '' : '; nota: '.W::quote((string) $exception['note'])));
        }

        if ($sentences === []) {
            // Com informação que não se pode ler, «sem informação registada» seria falso.
            $sentences[] = $withheld ? 'Sem informação sobre a aplicação nas revisões.' : self::NO_APPLICATION;
        }

        if ($withheld) {
            $sentences[] = self::WITHHELD;
        }

        return implode(' ', $sentences);
    }

    /**
     * @param  array<string, mixed>  $measure
     */
    private static function assessment(array $measure): string
    {
        if (! ($measure['detail'] ?? false)) {
            return 'É de quem leciona a turma e não se inclui.';
        }

        $sentences = [];

        foreach ((array) ($measure['reviews'] ?? []) as $review) {
            $adequacy = $review['adequacy_label'] ?? null;
            $decision = $review['decision_label'] ?? null;
            $notes = $review['notes'] ?? null;

            // Uma revisão que só disse como a medida foi implementada não apreciou nada.
            if (($review['effectiveness_label'] ?? null) === null && $adequacy === null && $decision === null && $notes === null) {
                continue;
            }

            $sentences[] = W::sentence('Revisão de '.W::date($review['date'] ?? null).': '.implode('; ', array_filter([
                'apreciação — '.($review['effectiveness_label'] ?? 'Não avaliada'),
                $adequacy === null ? null : 'adequação — '.$adequacy,
                $decision === null ? null : 'decisão — '.$decision,
                $notes === null ? null : 'fundamento: '.W::quote((string) $notes),
            ])));
        }

        return $sentences === [] ? self::NOT_ASSESSED : implode(' ', $sentences);
    }

    /** Um item é uma linha: uma quebra no texto do profissional desfaria a lista. */
    private static function oneLine(string $text): string
    {
        return (string) preg_replace('/\s*\R\s*/u', ' ', $text);
    }
}
