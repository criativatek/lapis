<?php

namespace App\Http\Requests\Classroom;

use App\Models\ClassroomAmbient;
use App\Models\ClassroomInitialActivity;
use App\Models\ClassroomMarkerClosing;
use App\Models\ClassroomSound;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * As preferências da Sala de Aula (opção C): uma lista FECHADA de chaves e de valores. Uma chave
 * desconhecida é recusada (422) — nada de texto livre nem de campos novos sem passar por aqui.
 * Todas as chaves são obrigatórias: o cliente envia sempre o conjunto inteiro.
 *
 * `revision` é a revisão que o cliente viu por último (0 se ainda não havia nenhuma).
 */
class UpdateClassroomSettingsRequest extends FormRequest
{
    /** O formato dos identificadores de frase (do sistema ou próprias). */
    private const PHRASE_ID = 'regex:/^[A-Za-z0-9_-]+$/';

    /** As chaves aceites em `preferences` — nenhuma outra. */
    public const KEYS = [
        'ambiente', 'som', 'inicial', 'marcadorFecho', 'mostrarHora', 'aviso30', 'inicialDestaque',
        'fraseModo', 'fraseFixa', 'fraseFimFixa', 'rotacao', 'depoisDoFim', 'genero', 'fav', 'ocultas',
    ];

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'preferences' => ['required', 'array:'.implode(',', self::KEYS)],
            'preferences.ambiente' => ['required', Rule::enum(ClassroomAmbient::class)],
            'preferences.som' => ['required', Rule::enum(ClassroomSound::class)],
            'preferences.inicial' => ['required', Rule::enum(ClassroomInitialActivity::class)],
            'preferences.marcadorFecho' => ['required', Rule::enum(ClassroomMarkerClosing::class)],
            'preferences.mostrarHora' => ['present', 'boolean:strict'],
            'preferences.aviso30' => ['present', 'boolean:strict'],
            'preferences.inicialDestaque' => ['present', 'boolean:strict'],
            'preferences.fraseModo' => ['required', 'string', Rule::in(['sessao', 'dia', 'favoritas', 'escolhida', 'nenhuma'])],
            'preferences.fraseFixa' => ['present', 'nullable', 'string', 'max:64', self::PHRASE_ID],
            'preferences.fraseFimFixa' => ['present', 'nullable', 'string', 'max:64', self::PHRASE_ID],
            'preferences.rotacao' => ['present', 'integer:strict', Rule::in([0, 5, 10])],
            'preferences.depoisDoFim' => ['required', 'string', Rule::in(['manter', 'sumario', 'neutro'])],
            'preferences.genero' => ['required', 'string', Rule::in(['o', 'a', 'neutro', 'propria', 'nenhuma'])],
            'preferences.fav' => ['present', 'list', 'max:500'],
            'preferences.fav.*' => ['required', 'string', 'max:64', self::PHRASE_ID],
            'preferences.ocultas' => ['present', 'list', 'max:500'],
            'preferences.ocultas.*' => ['required', 'string', 'max:64', self::PHRASE_ID],
            'revision' => ['required', 'integer', 'min:0'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        // Por ordem: a primeira chave que corresponde ganha, por isso as específicas vêm antes.
        return [
            'preferences.required' => __('Faltam as preferências da Sala de Aula.'),
            'preferences.array' => __('As preferências da Sala de Aula têm uma opção que não existe.'),
            'preferences.fav.max' => __('Há demasiadas frases favoritas (até :max).'),
            'preferences.ocultas.max' => __('Há demasiadas frases escondidas (até :max).'),
            'preferences.*.regex' => __('Uma das frases indicadas não é válida.'),
            'preferences.*.required' => __('Falta uma das preferências da Sala de Aula.'),
            'preferences.*.present' => __('Falta uma das preferências da Sala de Aula.'),
            'preferences.*.boolean' => __('Esta preferência só pode estar ligada ou desligada.'),
            'preferences.*' => __('Esta preferência tem um valor que não é válido.'),
            'revision.required' => __('Falta a revisão das preferências que estava a ser alterada.'),
            'revision.*' => __('A revisão das preferências não é válida.'),
        ];
    }
}
