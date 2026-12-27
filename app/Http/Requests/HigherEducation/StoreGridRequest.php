<?php

namespace App\Http\Requests\HigherEducation;

use App\Models\HigherEducationGrid;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreGridRequest extends FormRequest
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
            'component' => ['nullable', 'string', 'max:26', 'required_without:season', 'prohibits:season'],
            'season' => ['nullable', Rule::in(HigherEducationGrid::SEASONS)],
            'applied_on' => ['nullable', 'date'],
        ];
    }
}
