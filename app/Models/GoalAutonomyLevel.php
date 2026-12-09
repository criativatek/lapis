<?php

namespace App\Models;

/**
 * Autonomia / necessidade de apoio numa observação de um objetivo. É DISTINTA da
 * apreciação do desempenho (GoalPerformance): um aluno pode fazer bem com apoio total.
 */
enum GoalAutonomyLevel: string
{
    case Independent = 'independent';
    case OccasionalSupport = 'occasional_support';
    case FrequentSupport = 'frequent_support';
    case FullSupport = 'full_support';

    public function label(): string
    {
        return match ($this) {
            self::Independent => __('Sem apoio'),
            self::OccasionalSupport => __('Apoio pontual'),
            self::FrequentSupport => __('Apoio frequente'),
            self::FullSupport => __('Apoio total'),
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
