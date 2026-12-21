<?php

namespace App\Http\Requests\HigherEducation;

use Illuminate\Foundation\Http\FormRequest;

class StoreYearRequest extends FormRequest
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
        return ['label' => ['required', 'string', 'max:64'], 'starts_on' => ['required', 'date'], 'ends_on' => ['required', 'date', 'after:starts_on'], 'institution_name' => ['nullable', 'string', 'max:160']];
    }
}
