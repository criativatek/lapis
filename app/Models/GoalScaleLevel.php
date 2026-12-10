<?php

namespace App\Models;

/**
 * Os níveis da escala qualitativa de um objetivo (indicador «escala qualitativa»).
 * Descrevem o ponto em que a aprendizagem está — não são uma nota nem se somam.
 */
enum GoalScaleLevel: string
{
    case NotStarted = 'not_started';
    case Emerging = 'emerging';
    case Developing = 'developing';
    case Consolidated = 'consolidated';

    public function label(): string
    {
        return match ($this) {
            self::NotStarted => __('Ainda não iniciado'),
            self::Emerging => __('Emergente'),
            self::Developing => __('Em desenvolvimento'),
            self::Consolidated => __('Consolidado'),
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
