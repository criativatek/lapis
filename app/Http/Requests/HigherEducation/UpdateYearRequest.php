<?php

namespace App\Http\Requests\HigherEducation;

use App\Models\AcademicYear;
use Illuminate\Validation\Rules\Unique;

/**
 * Alterar um ano letivo do Ensino Superior (designação, instituição, datas).
 *
 * POLÍTICA DA INSTITUIÇÃO: a chave da instituição acompanha o nome. Ao mudar o nome, a chave
 * recalcula-se (`AcademicYear::booted`) e a unicidade (nível, instituição, designação) volta a
 * ser validada aqui: se o ano passasse a colidir com outro, a resposta é 422, nunca um erro de
 * base de dados. O nome tal como foi escrito é o que se mostra.
 */
class UpdateYearRequest extends StoreYearRequest
{
    protected function uniqueLabelRule(): Unique
    {
        $year = $this->route('year');

        return parent::uniqueLabelRule()->ignore($year instanceof AcademicYear ? $year->id : null);
    }
}
