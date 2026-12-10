<?php

namespace App\Models;

/**
 * A apreciação do desempenho numa observação: relativa ao que se esperava naquele
 * momento, nunca uma nota. Distinta da autonomia e do valor do indicador.
 */
enum GoalPerformance: string
{
    case BelowExpected = 'below_expected';
    case AsExpected = 'as_expected';
    case AboveExpected = 'above_expected';

    public function label(): string
    {
        return match ($this) {
            self::BelowExpected => __('Abaixo do esperado'),
            self::AsExpected => __('Dentro do esperado'),
            self::AboveExpected => __('Acima do esperado'),
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $case): array => ['value' => $case->value, 'label' => $case->label()], self::cases());
    }
}
