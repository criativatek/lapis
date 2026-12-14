<?php

namespace App\Models;

/**
 * O que correu de outra maneira do previsto com uma adaptação, num elemento de avaliação. SÓ
 * EXCEÇÕES: não há, nem pode vir a haver por omissão, um valor para «aplicada como previsto» — a
 * falta de registo não diz que a adaptação foi aplicada.
 */
enum AdaptationExceptionOutcome: string
{
    case NotApplied = 'not_applied';
    case AppliedDifferently = 'applied_differently';

    public function label(): string
    {
        return match ($this) {
            self::NotApplied => __('Não foi aplicada'),
            self::AppliedDifferently => __('Aplicada de outra forma'),
        };
    }
}
