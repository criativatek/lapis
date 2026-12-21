<?php

namespace App\Http\Requests\HigherEducation;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveClassificationsRequest extends FormRequest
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
        return ['scores' => ['array'], 'scores.*.enrollment' => ['required', 'string'], 'scores.*.component' => ['required', 'string'], 'scores.*.score' => ['nullable', 'numeric', 'min:0'], 'scores.*.status' => ['required', Rule::in(['recorded', 'absent', 'alternative'])], 'scores.*.portfolio_points' => ['nullable', 'numeric', 'min:0'], 'improvements' => ['array'], 'improvements.*.enrollment' => ['required', 'string'], 'improvements.*.value' => ['nullable', 'numeric', 'min:0'], 'improvements.*.justification' => ['nullable', 'string']];
    }
}
