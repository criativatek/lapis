<?php

namespace App\Support\Interventions;

use App\Models\EvaluationAdaptationCode;
use App\Models\Intervention;
use App\Models\MeasureGroup;
use App\Models\SupportMeasureCode;
use App\Models\SupportMeasureLevel;

/**
 * «GRUPO · DESIGNAÇÃO · REFERÊNCIA» de uma medida JÁ REGISTADA — a leitura única que
 * todas as áreas mostram (contributo 3, 2026-12-13): a lista e a página das Estratégias
 * e Medidas, a ficha do aluno e o separador «Medidas e adaptações», a Evolução do aluno,
 * o aviso de adaptações no elemento de avaliação e o Mapa de Medidas.
 *
 * SEGUNDO O REFERENCIAL DO REGISTO: o `$framework` é o da data de início da própria
 * medida (quem chama resolve-o), por isso uma medida de 2026 lê-se pela redação de 2018
 * e uma de 2027 pela de 2027 — com o nível que ficou ESTAMPADO, nunca recalculado.
 *
 * SÓ O CATÁLOGO, NUNCA TEXTO DO PROFESSOR: a concretização para o aluno (estratégia,
 * adaptações em aula, contexto) é outra coisa e cada área mostra-a à parte.
 */
final class MeasureReferences
{
    /**
     * @return array{kind: string, group: string, group_label: string, label: string, level_label: string|null, reference: string|null, wording: string|null}
     */
    public static function forMeasure(InterventionLegalFramework $framework, SupportMeasureCode $code, ?SupportMeasureLevel $storedLevel = null): array
    {
        $level = $storedLevel ?? $framework->levelFor($code);
        $group = $level === null ? MeasureGroup::Other : MeasureGroup::forLevel($level);
        $reference = $framework->legalReferenceFor($code);

        return [
            'kind' => 'measure',
            'group' => $group->value,
            'group_label' => $framework->groupLabel($group),
            'label' => $framework->measureLabel($code),
            'level_label' => $level?->label(),
            'reference' => $reference?->shortCitation(),
            'wording' => $framework->hasLegalTaxonomy() ? $framework->wording() : null,
        ];
    }

    /**
     * @return array{kind: string, group: string, group_label: string, label: string, level_label: string|null, reference: string|null, wording: string|null}
     */
    public static function forAdaptation(InterventionLegalFramework $framework, EvaluationAdaptationCode $code): array
    {
        $references = $framework->adaptationReferencesFor($code);
        $group = $references === [] ? MeasureGroup::Other : MeasureGroup::Assessment;

        return [
            'kind' => 'adaptation',
            'group' => $group->value,
            'group_label' => $framework->groupLabel($group),
            'label' => $framework->adaptationLabel($code),
            'level_label' => null,
            'reference' => ($references[0] ?? null)?->shortCitation(),
            'wording' => $references !== [] ? $framework->wording() : null,
        ];
    }

    /**
     * Every legal reading of one record: its measures (the stamped level) and its
     * adaptation. A record with neither reads as its catalogue type, in the fifth
     * group, with no reference — never with its title or free text.
     *
     * @return list<array{kind: string, group: string, group_label: string, label: string, level_label: string|null, reference: string|null, wording: string|null}>
     */
    public static function forIntervention(Intervention $intervention, InterventionLegalFramework $framework): array
    {
        $rows = [];

        foreach ($intervention->supportMeasures as $measure) {
            $rows[$measure->support_measure_code->value] = self::forMeasure($framework, $measure->support_measure_code, $measure->support_measure_level);
        }

        if ($intervention->support_measure_code !== null) {
            $rows[$intervention->support_measure_code->value] ??= self::forMeasure($framework, $intervention->support_measure_code, $intervention->support_measure_level);
        }

        if ($intervention->evaluation_adaptation_code !== null) {
            $rows['adaptation:'.$intervention->evaluation_adaptation_code->value] = self::forAdaptation($framework, $intervention->evaluation_adaptation_code);
        }

        if ($rows === []) {
            $rows['type'] = [
                'kind' => 'type',
                'group' => MeasureGroup::Other->value,
                'group_label' => $framework->groupLabel(MeasureGroup::Other),
                'label' => $intervention->typeLabel() ?? (string) __('Estratégia'),
                'level_label' => null,
                'reference' => null,
                'wording' => null,
            ];
        }

        return array_values($rows);
    }

    /**
     * The same reading as one line of text, for the places that carry plain strings
     * (the assessment-adaptation notice, the printed map): «designação · referência».
     *
     * @param  array{label: string, reference: string|null}  $row
     */
    public static function text(array $row): string
    {
        return $row['reference'] === null ? $row['label'] : $row['label'].' · '.$row['reference'];
    }
}
