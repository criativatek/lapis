<?php

namespace App\Http\Requests\HigherEducation;

use App\Http\Requests\HigherEducation\Concerns\ValidatesGradeDecimals;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Só as células alteradas, cada uma com a revisão que o docente via. Os valores têm no
 * máximo duas casas decimais: o servidor nunca arredonda em silêncio o que foi escrito.
 */
class SaveClassificationsRequest extends FormRequest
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
        return [
            'operation' => ['nullable', 'ulid'],
            'scores' => ['array', 'max:2000'],
            'scores.*.enrollment' => ['required', 'string'],
            'scores.*.component' => ['required', 'string'],
            'scores.*.score' => $this->gradeDecimal('9999.99'),
            'scores.*.status' => ['required', Rule::in(['recorded', 'absent', 'alternative'])],
            'scores.*.portfolio_points' => $this->gradeDecimal('999.99'),
            'scores.*.revision' => ['nullable', 'integer', 'min:1'],
            'improvements' => ['array', 'max:1000'],
            'improvements.*.enrollment' => ['required', 'string'],
            'improvements.*.value' => $this->gradeDecimal('99.99'),
            'improvements.*.justification' => ['nullable', 'string', 'max:2000'],
            'improvements.*.revision' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return $this->gradeDecimalMessages();
    }
}
