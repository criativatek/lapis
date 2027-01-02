<?php

namespace App\Http\Requests\Learnings;

use App\Models\Instrument;
use App\Models\LearningLink;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * As aprendizagens de UMA questão da grelha: `entries` são as aprendizagens que a pessoa vê (as suas
 * e as do sistema) que a questão deve ter; `seen_links` as associações que a pessoa tinha no ecrã — só
 * essas podem sair por não estarem em `entries` (o que outro separador ou um colega acrescentou entretanto
 * fica); `remove_links` são associações que a pessoa não vê na sua biblioteca (de um colega da turma, ou
 * cuja entrada já não existe) e quer tirar de propósito.
 * Quem pode lançar notas na turma (`assess`) pode associar, como o «Conteúdo». Que cada ulid é uma
 * aprendizagem visível a esta pessoa verifica-o o controlador, pelo âmbito `learningsVisibleTo()`.
 */
class SyncItemLearningsRequest extends FormRequest
{
    public function authorize(): bool|Response
    {
        $instrument = $this->route('instrument');

        return $instrument instanceof Instrument
            ? Gate::inspect('assess', $instrument->schoolClass)
            : false;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'entries' => ['present', 'array', 'max:'.LearningLink::PER_ITEM_MAX],
            'entries.*' => ['string', 'ulid', 'distinct'],
            'seen_links' => ['sometimes', 'array', 'max:50'],
            'seen_links.*' => ['string', 'ulid', 'distinct'],
            'remove_links' => ['sometimes', 'array', 'max:50'],
            'remove_links.*' => ['string', 'ulid', 'distinct'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'entries.max' => __('Uma questão tem no máximo :max aprendizagens.', ['max' => LearningLink::PER_ITEM_MAX]),
            'entries.*' => __('Uma das aprendizagens escolhidas já não está disponível. Volte a abrir a lista.'),
        ];
    }
}
