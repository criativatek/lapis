<?php

namespace App\Http\Requests\Admin;

use App\Models\AccountClosureIncident;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * Pedir, no Backoffice, uma nova tentativa de concluir um encerramento pendente.
 *
 * `expected_attempts` é o número de tentativas que o operador tinha à vista: se mudou entretanto
 * (o agendamento ou outra pessoa tentou primeiro), não se tenta outra vez às cegas.
 */
class RetryAccountClosureIncidentRequest extends FormRequest
{
    public function authorize(): Response
    {
        return Gate::forUser($this->user())->inspect('retry', $this->incident());
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'expected_attempts' => ['required', 'integer', 'min:1', 'max:100000'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'expected_attempts' => __('número de tentativas'),
        ];
    }

    public function incident(): AccountClosureIncident
    {
        $incident = $this->route('incident');

        abort_unless($incident instanceof AccountClosureIncident, 404);

        return $incident;
    }
}
