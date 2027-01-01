<?php

namespace App\Http\Requests\Admin;

use App\Models\AccountClosureIncident;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * Confirmar, no Backoffice, a resolução de um encerramento que esteve pendente. Sem campos: quem
 * confirmou e quando vêm da sessão e do relógio, nunca do formulário — e não há texto livre, que
 * poderia trazer dados pessoais.
 */
class ConfirmAccountClosureIncidentRequest extends FormRequest
{
    public function authorize(): Response
    {
        return Gate::forUser($this->user())->inspect('confirm', $this->incident());
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }

    public function incident(): AccountClosureIncident
    {
        $incident = $this->route('incident');

        abort_unless($incident instanceof AccountClosureIncident, 404);

        return $incident;
    }
}
