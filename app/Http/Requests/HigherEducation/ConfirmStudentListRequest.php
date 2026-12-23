<?php

namespace App\Http\Requests\HigherEducation;

use App\Http\Requests\HigherEducation\Concerns\ReadsPastedStudentList;
use Illuminate\Foundation\Http\FormRequest;

class ConfirmStudentListRequest extends FormRequest
{
    use ReadsPastedStudentList;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->listRules() + [
            'operation' => ['required', 'ulid'],
            'fingerprint' => ['required', 'string', 'size:64'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return $this->listMessages() + [
            'operation.required' => 'Falta o identificador da operação.',
            'operation.ulid' => 'O identificador da operação é inválido.',
            'fingerprint.required' => 'Veja primeiro a pré-visualização.',
            'fingerprint.size' => 'A pré-visualização é inválida; peça-a outra vez.',
        ];
    }
}
