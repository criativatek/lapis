<?php

namespace App\Console\Commands\Concerns;

use App\Models\Organization;
use App\Models\User;

/**
 * Quem executa e quem instruiu um apagamento. Só se exige com `--apply`: o operador tem de ser um
 * administrador da plataforma, e a instrução tem de vir do titular da conta.
 */
trait ResolvesErasureActors
{
    private function operator(): ?User
    {
        $operator = User::query()->find((int) $this->option('operator'));

        return $operator?->is_platform_admin === true ? $operator : null;
    }

    private function instructorId(Organization $organization, int $given): ?int
    {
        return $given !== 0 && $given === (int) $organization->owner_id ? $given : null;
    }

    /** Um prefixo curto e números (p. ex. REF-2027-001): assim uma referência nunca leva um nome. */
    private function validReference(string $reference): bool
    {
        return preg_match('/^[A-Z]{1,6}(-[0-9]{1,8}){1,3}$/', $reference) === 1;
    }
}
