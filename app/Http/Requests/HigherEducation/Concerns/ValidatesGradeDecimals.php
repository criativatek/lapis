<?php

namespace App\Http\Requests\HigherEducation\Concerns;

/**
 * Um valor de classificação ou de regra: número, no máximo duas casas decimais, entre
 * zero e o que a coluna guarda. Mais casas são recusadas (422) em vez de arredondadas
 * pela base de dados, e um valor grande demais nunca chega à base de dados (500).
 */
trait ValidatesGradeDecimals
{
    /**
     * @return list<string>
     */
    protected function gradeDecimal(string $max, bool $required = false, string $min = '0'): array
    {
        return [$required ? 'required' : 'nullable', 'numeric', 'decimal:0,2', "min:{$min}", "max:{$max}"];
    }

    /**
     * @return array<string, string>
     */
    protected function gradeDecimalMessages(): array
    {
        return [
            '*.decimal' => __('Use no máximo duas casas decimais (por exemplo, 14,75).'),
            '*.*.decimal' => __('Use no máximo duas casas decimais (por exemplo, 14,75).'),
            '*.*.*.decimal' => __('Use no máximo duas casas decimais (por exemplo, 14,75).'),
            '*.max' => __('O valor é demasiado grande.'),
            '*.*.max' => __('O valor é demasiado grande.'),
            '*.*.*.max' => __('O valor é demasiado grande.'),
        ];
    }
}
