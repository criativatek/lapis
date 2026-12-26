<?php

namespace App\Support\HigherEducation;

use App\Models\TeachingLevels;
use App\Models\User;
use App\Support\Navigation\HigherEducationContext;

/**
 * Por onde se entra, conforme a preferência. Só orientação: o contexto continua a ser o da
 * página (decisão de 23/12) e o acesso o da organização. Sem a chave, não diz nada.
 */
final class TeachingEntry
{
    /**
     * O contexto a assumir quando a sessão ainda não tem um: o último de quem leciona nos dois
     * níveis, ou o superior de quem só leciona no superior. `null` = sem opinião (escola; ou,
     * para quem tem «ambos» pela primeira vez, ainda por escolher).
     */
    public static function preferredContext(?User $user): ?string
    {
        if (! SelfService::enabled() || $user === null) {
            return null;
        }

        return match ($user->teaching_levels) {
            TeachingLevels::Higher => HigherEducationContext::HIGHER,
            TeachingLevels::Both => $user->last_teaching_context,
            default => null,
        };
    }

    /** Guarda o último contexto de quem tem «ambos», só quando muda. */
    public static function remember(?User $user, string $context): void
    {
        if (! SelfService::enabled() || $user === null || $user->teaching_levels !== TeachingLevels::Both) {
            return;
        }

        if ($user->last_teaching_context !== $context) {
            $user->forceFill(['last_teaching_context' => $context])->saveQuietly();
        }
    }
}
