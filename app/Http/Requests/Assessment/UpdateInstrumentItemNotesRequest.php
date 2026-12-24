<?php

namespace App\Http\Requests\Assessment;

use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Rules\FitsStoredColumn;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * Os comentários sobre as questões de um elemento de avaliação (`instrument_items.criterion_note`).
 * Texto sobre a pergunta, em claro: o limite em bytes é o dos UTF-8, sem cifra.
 */
class UpdateInstrumentItemNotesRequest extends FormRequest
{
    public const int NOTE_MAX_LENGTH = InstrumentItem::NOTE_MAX_LENGTH;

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
        $notes = $this->input('notes');

        if (is_array($notes)) {
            $this->merge(['notes' => array_map(
                static fn (mixed $note): mixed => is_string($note) ? InstrumentItem::normalizeNote($note) : $note,
                $notes,
            )]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'notes' => ['required', 'array', 'min:1'],
            'notes.*' => ['nullable', 'string', 'max:'.self::NOTE_MAX_LENGTH, new FitsStoredColumn('O texto dos critérios de correção desta questão')],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'notes.*.max' => 'Os critérios de correção de uma questão não podem ter mais de 10 000 caracteres.',
        ];
    }
}
