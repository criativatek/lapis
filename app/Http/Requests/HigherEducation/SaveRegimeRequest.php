<?php

namespace App\Http\Requests\HigherEducation;

use App\Domain\HigherEducation\DecimalString;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class SaveRegimeRequest extends FormRequest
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
            'global_minimum' => ['required', 'numeric', 'between:0,20'],
            'improvement_max' => ['required', 'numeric', 'between:0,9.99'],
            'exam_minimum' => ['required', 'numeric', 'min:0'],
            'exam_max_score' => ['required', 'numeric', 'gt:0'],
            'portfolio_cap' => ['nullable', 'numeric', 'min:0'],
            'criteria' => ['array', 'max:10'],
            'criteria.*' => ['required', 'string', 'max:200'],
            'components' => ['required', 'array', 'min:1', 'max:6'],
            'components.*.ulid' => ['nullable', 'string'],
            'components.*.label' => ['required', 'string', 'max:120'],
            'components.*.weight' => ['required', 'numeric', 'gt:0'],
            'components.*.minimum_value' => ['nullable', 'numeric', 'min:0'],
            'components.*.minimum_base' => ['required', 'numeric', 'gt:0'],
            'components.*.max_score' => ['required', 'numeric', 'gt:0'],
            'components.*.allows_portfolio' => ['required', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            // Um peso que não é um número já tem o seu próprio erro; a soma só se faz com números.
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            if (bccomp($this->totalWeight(), '100.00', 2) !== 0) {
                $validator->errors()->add('components', __('A soma dos pesos das provas tem de ser 100 %.'));
            }
        });
    }

    /**
     * @return numeric-string
     */
    private function totalWeight(): string
    {
        $total = '0';
        foreach ($this->array('components') as $component) {
            $total = bcadd($total, DecimalString::from($component['weight'] ?? 0), 2);
        }

        return $total;
    }
}
