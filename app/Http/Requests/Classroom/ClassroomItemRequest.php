<?php

namespace App\Http\Requests\Classroom;

use App\Models\ClassroomAmbient;
use App\Models\ClassroomItem;
use App\Models\ClassroomItemKind;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Um item da Sala de Aula (opção C), para criar ou alterar. As regras dependem do tipo:
 *
 *  - `phrase`: `title` é a categoria (ClassroomItem::PHRASE_CATEGORIES) e `body` a frase (até 300);
 *    sem duração nem ambiente;
 *  - `activity`: `title` o nome (obrigatório), `body` as instruções (até 4000), duração e
 *    ambiente facultativos;
 *  - `reading`: `title` o nome, `body` o título discreto (facultativo, até 120), duração e
 *    ambiente obrigatórios;
 *  - `closing`: só `body`, a mensagem de fecho (até 200).
 *
 * Ao alterar, o item vem da rota: só o dono passa (404 para qualquer outra pessoa, ANTES da
 * validação), o tipo tem de ser o que já tem — nunca muda — e `revision` é obrigatória.
 */
class ClassroomItemRequest extends FormRequest
{
    public function authorize(): bool|Response
    {
        $user = $this->user();

        if ($user === null) {
            return false;
        }

        $item = $this->item();

        return $item === null ? true : Gate::forUser($user)->inspect('update', $item);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $item = $this->item();
        $kind = $item->kind ?? ClassroomItemKind::tryFrom(is_string($this->input('kind')) ? $this->input('kind') : '');

        $rules = [
            'kind' => $item === null
                ? ['required', Rule::enum(ClassroomItemKind::class)]
                : ['required', Rule::in([$item->kind->value])],
            'title' => ['nullable', 'string', 'max:120'],
            'body' => ['nullable', 'string', 'max:4000'],
            'duration_minutes' => ['nullable', 'integer', 'between:1,240'],
            'ambient' => ['nullable', Rule::enum(ClassroomAmbient::class)],
            'position' => ['nullable', 'integer', 'between:0,100000'],
        ];

        if ($item !== null) {
            $rules['revision'] = ['required', 'integer', 'min:1'];
        } else {
            // A chave de idempotência da criação (gerada no navegador, sem significado).
            $rules['client_key'] = ['nullable', 'string', 'uuid'];
        }

        return array_merge($rules, match ($kind) {
            ClassroomItemKind::Phrase => [
                'title' => ['required', 'string', Rule::in(ClassroomItem::PHRASE_CATEGORIES)],
                'body' => ['required', 'string', 'max:300'],
                'duration_minutes' => ['prohibited'],
                'ambient' => ['prohibited'],
            ],
            ClassroomItemKind::Activity => [
                'title' => ['required', 'string', 'max:120'],
            ],
            ClassroomItemKind::Reading => [
                'title' => ['required', 'string', 'max:120'],
                'body' => ['nullable', 'string', 'max:120'],
                'duration_minutes' => ['required', 'integer', 'between:1,240'],
                'ambient' => ['required', Rule::enum(ClassroomAmbient::class)],
            ],
            ClassroomItemKind::Closing => [
                'title' => ['prohibited'],
                'body' => ['required', 'string', 'max:200'],
                'duration_minutes' => ['prohibited'],
                'ambient' => ['prohibited'],
            ],
            null => [],
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $kind = $this->item()->kind ?? ClassroomItemKind::tryFrom(is_string($this->input('kind')) ? $this->input('kind') : '');

        return [
            'kind.required' => __('Falta o tipo do item.'),
            'kind.enum' => __('Este tipo de item não existe na Sala de Aula.'),
            'kind.in' => __('O tipo de um item não se altera: crie um item novo.'),
            'title.required' => $kind === ClassroomItemKind::Phrase ? __('Escolha a categoria da frase.') : __('Indique o nome.'),
            'title.in' => __('Esta categoria de frase não existe.'),
            'title.max' => __('O nome pode ter até :max carateres.'),
            'title.prohibited' => __('A mensagem de fecho não tem título.'),
            'body.required' => match ($kind) {
                ClassroomItemKind::Phrase => __('Escreva a frase.'),
                ClassroomItemKind::Closing => __('Escreva a mensagem de fecho.'),
                default => __('Escreva o texto.'),
            },
            'body.max' => __('O texto pode ter até :max carateres.'),
            'duration_minutes.required' => __('Indique a duração, em minutos.'),
            'duration_minutes.integer' => __('A duração tem de ser um número inteiro de minutos.'),
            'duration_minutes.between' => __('A duração tem de estar entre :min e :max minutos.'),
            'duration_minutes.prohibited' => __('Este tipo de item não tem duração.'),
            'ambient.required' => __('Escolha o ambiente.'),
            'ambient.enum' => __('Este ambiente não existe na Sala de Aula.'),
            'ambient.prohibited' => __('Este tipo de item não tem ambiente.'),
            'position.*' => __('A posição do item não é válida.'),
            'revision.*' => __('Falta a revisão do item que estava a ser alterado.'),
        ];
    }

    /** O item da rota, ao alterar; null ao criar. */
    public function item(): ?ClassroomItem
    {
        $item = $this->route('classroomItem');

        return $item instanceof ClassroomItem ? $item : null;
    }
}
