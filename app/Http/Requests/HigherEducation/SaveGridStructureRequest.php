<?php

namespace App\Http\Requests\HigherEducation;

use App\Domain\HigherEducation\DecimalString;
use App\Http\Requests\HigherEducation\Concerns\ValidatesGradeDecimals;
use App\Models\InstrumentItem;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * As questões de uma grelha. A cotação total é livre (10, 20, 30, 100…); quando o docente a
 * declara, a soma das questões tem de coincidir.
 */
class SaveGridStructureRequest extends FormRequest
{
    use ValidatesGradeDecimals;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $comma = fn (mixed $value): mixed => is_string($value) ? str_replace(',', '.', trim($value)) : $value;
        $items = $this->input('items');

        if (is_array($items)) {
            $this->merge(['items' => array_map(
                fn (mixed $item): mixed => is_array($item) ? [...$item, 'max_points' => $comma($item['max_points'] ?? null)] : $item,
                $items,
            )]);
        }
        $this->merge(['expected_total' => $comma($this->input('expected_total'))]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'revision' => ['required', 'integer', 'min:1'],
            'applied_on' => ['nullable', 'date'],
            'expected_total' => $this->gradeDecimal('999999', min: '0.01'),
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.ulid' => ['nullable', 'string', 'max:26', 'distinct'],
            'items.*.group' => ['nullable', 'string', 'max:60'],
            'items.*.label' => ['required', 'string', 'max:60'],
            'items.*.max_points' => $this->gradeDecimal('9999.99', required: true, min: '0.01'),
            'items.*.criterion' => ['sometimes', 'nullable', 'string', 'max:'.InstrumentItem::NOTE_MAX_LENGTH],
        ];
    }

    /**
     * @return list<\Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            // A designação repete-se entre grupos («Grupo I · 1» e «Grupo II · 1»), nunca no mesmo.
            $seen = [];
            foreach ((array) $this->input('items') as $index => $item) {
                if (! is_array($item) || ! is_string($item['label'] ?? null)) {
                    continue;
                }
                $name = mb_strtolower(trim((string) ($item['group'] ?? '')).'|'.trim($item['label']));
                if (isset($seen[$name])) {
                    $validator->errors()->add("items.{$index}.label", __('Há duas questões com a mesma designação no mesmo grupo.'));
                }
                $seen[$name] = true;
            }
        }, function (Validator $validator): void {
            $expected = $this->input('expected_total');
            if ($validator->errors()->isNotEmpty() || $expected === null || $expected === '') {
                return;
            }
            $sum = '0';
            foreach ($this->input('items') as $item) {
                $sum = bcadd($sum, DecimalString::from((string) $item['max_points']), 2);
            }
            if (bccomp($sum, DecimalString::from((string) $expected), 2) !== 0) {
                $validator->errors()->add('expected_total', __('A soma das cotações é :sum e a cotação total indicada é :expected.', [
                    'sum' => str_replace('.', ',', $sum), 'expected' => str_replace('.', ',', (string) $expected),
                ]));
            }
        }];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...$this->gradeDecimalMessages(),
            'items.required' => __('Junte pelo menos uma questão.'),
            'items.*.label.required' => __('Indique a designação da questão.'),
            'items.*.max_points.required' => __('Indique a cotação.'),
            'items.*.max_points.min' => __('A cotação tem de ser maior do que zero.'),
            'items.*.criterion.max' => __('O critério é demasiado longo.'),
        ];
    }
}
