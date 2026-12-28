<?php

namespace App\Http\Requests\HigherEducation;

use App\Models\HigherEducationGridCell;
use App\Models\HigherEducationGridStudent;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Só a forma do lote; a cotação e a versão verificam-se célula a célula (SaveGridCells). */
class SaveGridCellsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'cells' => ['present', 'array', 'max:3000'],
            'cells.*.enrollment' => ['required', 'string', 'max:26'],
            'cells.*.item' => ['required', 'string', 'max:26'],
            'cells.*.state' => ['required', Rule::in(HigherEducationGridCell::STATES)],
            'cells.*.points' => ['nullable', 'string', 'max:12'],
            'cells.*.version' => ['nullable', 'integer', 'min:0'],
            'students' => ['present', 'array', 'max:2000'],
            'students.*.enrollment' => ['required', 'string', 'max:26'],
            'students.*.status' => ['required', Rule::in(HigherEducationGridStudent::STATUSES)],
            'students.*.version' => ['nullable', 'integer', 'min:0'],
        ];
    }
}
