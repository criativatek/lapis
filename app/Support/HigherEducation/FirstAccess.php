<?php

namespace App\Support\HigherEducation;

use App\Models\OrganizationType;
use App\Models\User;

/**
 * A pergunta «Em que nível de ensino leciona?» do primeiro acesso: só para contas criadas com a
 * disponibilização ligada, uma vez. Quem pertence a uma instituição não é interrogado: ali é a
 * instituição que define o que há.
 */
final class FirstAccess
{
    /** Marca uma conta acabada de criar. Sem a chave, não faz nada. */
    public static function markNewAccount(User $user): void
    {
        if (SelfService::enabled()) {
            $user->forceFill(['teaching_levels_prompt' => true])->save();
        }
    }

    public static function isPending(User $user): bool
    {
        return SelfService::enabled()
            && $user->teaching_levels_prompt === true
            && ! $user->organizations()->where('type', OrganizationType::Institutional)->exists();
    }

    public static function answered(User $user): void
    {
        $user->forceFill(['teaching_levels_prompt' => false])->save();
    }
}
