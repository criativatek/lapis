<?php

namespace App\Support\Interventions;

use App\Models\Intervention;

/**
 * As DESIGNAÇÕES de uma medida, como as lê quem não a escreveu: o código legal (e o
 * nível ESTAMPADO com ele) na redação da lei da data de início da própria medida, ou,
 * sem enquadramento legal, a designação do tipo do catálogo — nunca o título, a
 * descrição nem texto livre (D6, D7). Uma só leitura para a área do acompanhamento e
 * para as medidas ancoradas no aluno lidas do lado da turma.
 */
final class MeasureDesignations
{
    /**
     * @return list<array{level: string|null, label: string}>
     */
    public static function for(Intervention $intervention, InterventionLegalFramework $framework): array
    {
        $designations = [];

        if ($intervention->support_measure_code !== null) {
            $designations[$intervention->support_measure_code->value] = [
                'level' => $intervention->support_measure_level?->label(),
                'label' => $framework->measureLabel($intervention->support_measure_code),
            ];
        }

        foreach ($intervention->supportMeasures as $measure) {
            $designations[$measure->support_measure_code->value] ??= [
                'level' => $measure->support_measure_level->label(),
                'label' => $framework->measureLabel($measure->support_measure_code),
            ];
        }

        // UMA ESTRATÉGIA SEM ENQUADRAMENTO LEGAL TAMBÉM SE LÊ: fica com a designação do tipo
        // do catálogo (a que ficou estampada ao registar). Sem tipo, uma designação neutra.
        if ($designations === [] && $intervention->evaluation_adaptation_code === null) {
            $designations['type'] = ['level' => null, 'label' => $intervention->typeLabel() ?? (string) __('Estratégia')];
        }

        return array_values($designations);
    }
}
