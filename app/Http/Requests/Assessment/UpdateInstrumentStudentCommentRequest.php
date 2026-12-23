<?php

namespace App\Http\Requests\Assessment;

use App\Models\Instrument;
use App\Models\InstrumentStudentComment;
use App\Rules\FitsStoredColumn;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * Gravar (ou apagar, com corpo vazio) o comentário de um aluno num elemento de avaliação.
 * O corpo normaliza-se ANTES de validar (CRLF → LF, pontas aparadas): o limite mede o que
 * se vai guardar.
 */
class UpdateInstrumentStudentCommentRequest extends FormRequest
{
    public function authorize(): bool|Response
    {
        $instrument = $this->route('instrument');

        // `inspect`, não `allows`: a política explica porque recusa (turma arquivada, etc.).
        return $instrument instanceof Instrument
            ? Gate::inspect('assess', $instrument->schoolClass)
            : false;
    }

    protected function prepareForValidation(): void
    {
        $body = $this->input('body');

        if (is_string($body)) {
            $this->merge(['body' => InstrumentStudentComment::normalizeBody($body)]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'body' => [
                'nullable',
                'string',
                'max:'.InstrumentStudentComment::BODY_MAX_LENGTH,
                FitsStoredColumn::encrypted('O comentário'),
            ],
            'lock_version' => ['required', 'integer', 'min:0'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'body.max' => 'O comentário não pode ter mais de 10 000 caracteres.',
        ];
    }
}
