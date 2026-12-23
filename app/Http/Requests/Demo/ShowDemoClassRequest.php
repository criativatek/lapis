<?php

namespace App\Http\Requests\Demo;

use App\Support\Demo\DemoSnapshot;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * As páginas da turma de demonstração só aceitam escolher UMA das variações
 * pré-calculadas pelo gerador, pela chave. Uma lista fechada: nada do pedido
 * chega a um cálculo, porque aqui não há cálculo nenhum.
 */
class ShowDemoClassRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'variacao' => ['nullable', 'string', Rule::in(DemoSnapshot::variationKeys())],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'variacao.in' => 'Esta variação não existe na demonstração.',
        ];
    }

    public function variationKey(): ?string
    {
        $key = $this->validated('variacao');

        return is_string($key) ? $key : null;
    }
}
