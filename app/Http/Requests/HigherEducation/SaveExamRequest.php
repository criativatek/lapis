<?php

namespace App\Http\Requests\HigherEducation;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveExamRequest extends FormRequest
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
        return ['enrollment' => [$this->isMethod('post') ? 'required' : 'sometimes', 'string'], 'season' => [$this->isMethod('post') ? 'required' : 'sometimes', Rule::in(['normal', 'appeal', 'special'])], 'taken_on' => ['nullable', 'date'], 'score' => ['nullable', 'numeric', 'min:0'], 'status' => ['required', Rule::in(['recorded', 'absent'])]];
    }
}
