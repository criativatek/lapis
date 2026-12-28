<?php

namespace App\Policies;

use App\Models\AiPersonalConnection;
use App\Models\User;

/**
 * Só o próprio. Nem o dono da organização, nem um administrador, nem um colega:
 * a credencial é de uma pessoa e gasta o dinheiro dela (ADR-0024).
 */
class AiPersonalConnectionPolicy
{
    public function view(User $user, AiPersonalConnection $connection): bool
    {
        return $connection->user_id === $user->getKey();
    }

    public function update(User $user, AiPersonalConnection $connection): bool
    {
        return $connection->user_id === $user->getKey();
    }

    public function delete(User $user, AiPersonalConnection $connection): bool
    {
        return $connection->user_id === $user->getKey();
    }
}
