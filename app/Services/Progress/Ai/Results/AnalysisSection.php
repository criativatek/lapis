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
            self::CanDo => [ClaimTemplate::Strength, ClaimTemplate::Consolidated, ClaimTemplate::Stable],
            self::Progress => [ClaimTemplate::Progressed, ClaimTemplate::Recovery],
            self::Consolidate => [ClaimTemplate::Consolidate, ClaimTemplate::Regression, ClaimTemplate::Confirm, ClaimTemplate::Irregular],
            // Only what is still a difficulty: a recovered one is said as a recovery.
            self::Persisting => [ClaimTemplate::Persisting, ClaimTemplate::Current],
            self::Potential => [ClaimTemplate::Extend],
        };
    }

    /** What a section refuses even when the template holds. */
    public function admits(ClaimTemplate $template, string $subject, ResultsEvidence $evidence): bool
    {
        return match ($this) {
            // «O que sabe fazer»: the overall result is a figure, not something known how to do; and
            // a result that stays the same only counts when it stays at the positive level.
            self::CanDo => $subject !== BuildResultsEvidence::OVERALL
                && ($template !== ClaimTemplate::Stable || $evidence->latestSide($subject) === 'positive'),
            // «Em que progride»: a recovery still to be confirmed is not yet progress.
            self::Progress => $template !== ClaimTemplate::Recovery || in_array(
                $evidence->trajectory($subject)->recovery(),
                [LearningTrajectory::RECOVERY_PROGRESSIVE, LearningTrajectory::RECOVERY_OVERCOME],
                true,
            ),
            self::Consolidate => $evidence->inDifficulty($subject),
            default => true,
        };
    }

    /** Difficulties are never left out for want of room. */
    public function hasCeiling(): bool
    {
        return $this !== self::Consolidate && $this !== self::Persisting;
    }

    public function title(): string
    {
        return match ($this) {
            self::Synthesis => 'Síntese',
            self::CanDo => 'O que sabe fazer',
            self::Progress => 'Em que progride',
            self::Consolidate => 'O que consolidar',
            self::Persisting => 'Dificuldades atuais',
            self::Potential => 'Potencialidades e aprofundamento',
        };
    }
}
