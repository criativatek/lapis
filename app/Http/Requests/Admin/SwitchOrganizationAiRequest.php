<?php

namespace App\Http\Requests\Admin;

use App\Models\Organization;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Desligar ou voltar a ligar a IA de uma organização, no Backoffice.
 *
 * Um campo, obrigatório: o motivo, que fica só no trilho e no Backoffice (o dono
 * da conta lê uma indicação neutra). A autorização é a do Backoffice — o
 * middleware `platform-admin` na rota e a policy da organização aqui.
 */
class SwitchOrganizationAiRequest extends FormRequest
{
    public function authorize(): bool
    {
        $organization = $this->route('organization');

        return $organization instanceof Organization
            && $this->user()?->can('switchAi', $organization) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.required' => __('Indique o motivo (por exemplo, o pedido da organização).'),
            'reason.min' => __('Descreva o motivo com um mínimo de detalhe.'),
        ];
    }
}
