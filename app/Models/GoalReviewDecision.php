<?php

namespace App\Models;

/**
 * A decisão de uma revisão de um objetivo. Fica REGISTADA com o seu fundamento e a data;
 * nunca muda o estado do objetivo sozinha — concluir ou suspender o objetivo é um ato
 * próprio (ChangeStudentGoalStatus).
 */
enum GoalReviewDecision: string
{
    case Keep = 'keep';
    case Reformulate = 'reformulate';
    case Conclude = 'conclude';
    case Suspend = 'suspend';

    public function label(): string
    {
        return match ($this) {
            self::Keep => __('Manter'),
            self::Reformulate => __('Reformular'),
            self::Conclude => __('Concluir'),
            self::Suspend => __('Suspender'),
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
