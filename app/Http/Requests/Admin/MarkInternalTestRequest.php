<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Marcar um pedido de transferência como teste interno.
 *
 * DOIS CAMPOS, OS DOIS OBRIGATÓRIOS. O motivo fica no pedido e no trilho, como
 * numa anulação, com o mesmo mínimo de detalhe; a confirmação é a declaração de
 * quem marca de que nenhum dinheiro entrou por este pedido — é ela que separa
 * «foi um teste» de «não encontrei a transferência».
 *
 * A AUTORIZAÇÃO É DO BACKOFFICE: o middleware `platform-admin` na rota, esta
 * verificação, e a policy do pagamento no controlador.
 */
class MarkInternalTestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isPlatformAdmin() === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'confirm_no_payment' => ['accepted'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.required' => __('Indique o motivo. Um pedido só é marcado como teste com justificação registada.'),
            'reason.min' => __('Descreva o motivo com um mínimo de detalhe.'),
            'confirm_no_payment.accepted' => __('Confirme que nenhum pagamento foi recebido por este pedido.'),
        ];
    }
}
