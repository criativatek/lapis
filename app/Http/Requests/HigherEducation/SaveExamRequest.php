<?php

namespace App\Http\Requests\HigherEducation;

use App\Http\Requests\HigherEducation\Concerns\ValidatesGradeDecimals;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveExamRequest extends FormRequest
{
    use ValidatesGradeDecimals;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['enrollment' => [$this->isMethod('post') ? 'required' : 'sometimes', 'string'], 'season' => [$this->isMethod('post') ? 'required' : 'sometimes', Rule::in(['normal', 'appeal', 'special'])], 'taken_on' => ['nullable', 'date'], 'score' => $this->gradeDecimal('9999.99'), 'status' => ['required', Rule::in(['recorded', 'absent'])], 'revision' => ['nullable', 'integer', 'min:1']];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return $this->gradeDecimalMessages();
    }
}
