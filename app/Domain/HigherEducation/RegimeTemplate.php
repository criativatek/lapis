<?php

namespace App\Domain\HigherEducation;

/**
 * O regime de partida oferecido ao professor: duas provas de peso igual, com
 * os limiares habituais. É só um ponto de partida — o professor ajusta tudo.
 */
final class RegimeTemplate
{
    /**
     * @return array<string, mixed>
     */
    public static function attributes(): array
    {
        return [
            'global_minimum' => '9.50',
            'improvement_max' => '1.50',
            'exam_minimum' => '9.50',
            'exam_max_score' => '20.00',
            'portfolio_cap' => '5.00',
            'criteria' => [],
            'components' => [
                self::component('PE1'),
                self::component('PE2'),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function component(string $label): array
    {
        return [
            'label' => $label,
            'weight' => '50.00',
            'minimum_value' => '8.00',
            'minimum_base' => '20.00',
            'max_score' => '20.00',
            'allows_portfolio' => true,
        ];
    }
}
