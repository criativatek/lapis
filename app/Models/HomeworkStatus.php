<?php

namespace App\Models;

/**
 * How much of the assigned homework a student completed — the only detail
 * field for EvidenceKind::Homework.
 */
enum HomeworkStatus: string
{
    case Done = 'done';
    case PartiallyDone = 'partially_done';
    case NotDone = 'not_done';
    // Fase 1: o TPC não se aplicava a este aluno nesse dia. Nunca entra no denominador, nunca é
    // incumprimento e nunca conta para um alerta. «Não verificado» é a ausência de registo.
    case NotApplicable = 'not_applicable';

    public function label(): string
    {
        return match ($this) {
            self::Done => __('Realizado'),
            self::PartiallyDone => __('Parcialmente realizado'),
            self::NotDone => __('Não realizado'),
            self::NotApplicable => __('Não aplicável'),
        };
    }

    /** Se esta marcação é uma verificação que conta (o «não aplicável» não é). */
    public function isCheck(): bool
    {
        return $this !== self::NotApplicable;
    }
}
