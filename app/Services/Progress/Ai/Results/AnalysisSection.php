<?php

namespace App\Services\Progress\Ai\Results;

/** The dimensions the engine may fill, and the templates each one admits. */
enum AnalysisSection: string
{
    case Synthesis = 'sintese';
    case CanDo = 'sabe_fazer';
    case Progress = 'progressos';
    case Consolidate = 'consolidar';
    case Persisting = 'mantem';
    case Potential = 'potencialidades';

    public const MAX_CLAIMS = 3;

    /** @return list<ClaimTemplate> */
    public function templates(): array
    {
        return match ($this) {
            self::Synthesis => ClaimTemplate::cases(),
            self::CanDo => [ClaimTemplate::Strength, ClaimTemplate::Stable],
            self::Progress => [ClaimTemplate::Progressed],
            self::Consolidate => [ClaimTemplate::Consolidate, ClaimTemplate::Declined, ClaimTemplate::Confirm, ClaimTemplate::Irregular],
            self::Persisting => [ClaimTemplate::Persisting],
            self::Potential => [ClaimTemplate::Extend],
        };
    }

    public function title(): string
    {
        return match ($this) {
            self::Synthesis => 'Síntese',
            self::CanDo => 'O que sabe fazer',
            self::Progress => 'Em que progride',
            self::Consolidate => 'O que consolidar',
            self::Persisting => 'Dificuldades que se mantêm',
            self::Potential => 'Potencialidades e aprofundamento',
        };
    }
}
