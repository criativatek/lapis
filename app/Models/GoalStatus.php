<?php

namespace App\Models;

/**
 * O estado de um objetivo. Muda-se SEMPRE por decisão expressa de quem acompanha
 * (ChangeStudentGoalStatus) — nunca por uma observação, um prazo ou uma revisão.
 */
enum GoalStatus: string
{
    case InProgress = 'in_progress';
    case Achieved = 'achieved';
    case PartiallyAchieved = 'partially_achieved';
    case NotAchieved = 'not_achieved';
    case Suspended = 'suspended';
    case Replaced = 'replaced';

    public function label(): string
    {
        return match ($this) {
            self::InProgress => __('Em curso'),
            self::Achieved => __('Alcançado'),
            self::PartiallyAchieved => __('Parcialmente alcançado'),
            self::NotAchieved => __('Não alcançado'),
            self::Suspended => __('Suspenso'),
            self::Replaced => __('Revisto / substituído'),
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
