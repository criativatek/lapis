<?php

namespace App\Http\Requests;

use App\Models\SchoolClass;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * The justification and the express confirmation behind the two exceptional
 * authorizations on an enrollment (E09). The ability is `grantEnrollmentExceptions` on the class.
 */
class GrantEnrollmentExceptionRequest extends FormRequest
{
    /**
     * Asked here as well as in the controller: a teacher who may not grant the
     * exception must get a 403, not a validation error about a justification
     * they have no business writing.
     */
    public function authorize(): bool|Response
    {
        $class = $this->route('class');

        // `inspect` devolve a razão («turma arquivada…») que o 403 então mostra.
        return $class instanceof SchoolClass && $this->user() !== null
            ? Gate::forUser($this->user())->inspect('grantEnrollmentExceptions', $class)
            : false;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'confirmed' => ['required', 'accepted'],
        ];
    }

    protected function prepareForValidation(): void
    {
        // Trimmed BEFORE the length rules: ten spaces are not a justification.
        if (is_string($this->input('reason'))) {
            $this->merge(['reason' => trim($this->input('reason'))]);
        }
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.required' => 'Escreva a justificação.',
            'reason.min' => 'A justificação deve ter pelo menos 10 caracteres.',
            'reason.max' => 'A justificação não pode ter mais de 1000 caracteres.',
            'confirmed.required' => 'Confirme que a exceção é necessária e que é responsável por ela.',
            'confirmed.accepted' => 'Confirme que a exceção é necessária e que é responsável por ela.',
        ];
    }
}
