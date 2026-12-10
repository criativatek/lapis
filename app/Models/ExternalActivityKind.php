<?php

namespace App\Models;

/**
 * O tipo de uma atividade externa do perfil pedagógico (E13, contributo 1, decisão 5;
 * docs/domain-model.md §10.20).
 *
 * HOJE SÓ UM VALOR: `extracurricular` — atividades extraescolares pedagogicamente relevantes
 * (desporto, música, escuteiros, explicações…). A coluna existe para que a representação
 * possa receber, um dia, o tipo RESERVADO `technical_intervention` (terapias e intervenções
 * técnicas descritas só pela finalidade e pelo horário). Esse tipo NÃO está aqui de propósito:
 * a validação recusa-o, e o CHECK da base também. Abri-lo exige as salvaguardas descritas no
 * domain-model (fundamento legal, quem lê, conservação, exportação) e uma decisão de produto.
 */
enum ExternalActivityKind: string
{
    case Extracurricular = 'extracurricular';

    public function label(): string
    {
        return match ($this) {
            self::Extracurricular => (string) __('Atividade extraescolar'),
        };
    }
}
