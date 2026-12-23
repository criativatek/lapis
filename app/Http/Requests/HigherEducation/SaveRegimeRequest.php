<?php

namespace App\Http\Requests\HigherEducation;

use App\Domain\HigherEducation\DecimalString;
use App\Http\Requests\HigherEducation\Concerns\ValidatesGradeDecimals;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class SaveRegimeRequest extends FormRequest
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
            'revision' => ['nullable', 'integer', 'min:1'],
            'global_minimum' => $this->gradeDecimal('20', required: true),
            // Limite técnico (documentado): um acréscimo de melhoria nunca passa de 5 valores. O máximo
            // de cada UC é configuração do docente (nas UC do piloto, 1,5), nunca uma regra geral.
            'improvement_max' => $this->gradeDecimal('5', required: true),
            'exam_minimum' => $this->gradeDecimal('20', required: true),
            'exam_max_score' => [...$this->gradeDecimal('9999.99', required: true), 'gt:0'],
            'portfolio_cap' => $this->gradeDecimal('999.99'),
            'criteria' => ['array', 'max:10'],
            'criteria.*' => ['required', 'string', 'max:200'],
            'components' => ['required', 'array', 'min:1', 'max:6'],
            'components.*.ulid' => ['nullable', 'string'],
            'components.*.label' => ['required', 'string', 'max:120'],
            'components.*.weight' => [...$this->gradeDecimal('100', required: true), 'gt:0'],
            'components.*.minimum_value' => $this->gradeDecimal('9999.99'),
            'components.*.minimum_base' => [...$this->gradeDecimal('9999.99', required: true), 'gt:0'],
            'components.*.max_score' => [...$this->gradeDecimal('9999.99', required: true), 'gt:0'],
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
            if (bccomp($this->totalWeight(), '100.00', 10) !== 0) {
                $validator->errors()->add('components', __('A soma dos pesos das provas tem de ser 100 %.'));
            }
            foreach ($this->array('components') as $index => $component) {
                $minimum = $component['minimum_value'] ?? null;
                if ($minimum !== null && $minimum !== '' && bccomp(DecimalString::from($minimum), DecimalString::from($component['minimum_base']), 10) > 0) {
                    $validator->errors()->add("components.{$index}.minimum_value", __('O mínimo não pode ser maior do que a base em que se exprime (:base).', ['base' => str_replace('.', ',', (string) $component['minimum_base'])]));
                }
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
            $total = bcadd($total, DecimalString::from($component['weight'] ?? 0), 10);
        }

        return $total;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return $this->gradeDecimalMessages();
    }
}
