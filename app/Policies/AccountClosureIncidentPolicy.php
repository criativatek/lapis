<?php

namespace App\Policies;

use App\Models\AccountClosureIncident;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Os encerramentos de conta pendentes no Backoffice. A fronteira de acesso continua a ser o
 * middleware `platform-admin` das rotas `/admin`; esta policy repete-a (só administradores da
 * plataforma). O ESTADO (só se tenta de novo um pendente, só se confirma um resolvido) verifica-se
 * nas ações, com uma mensagem de validação: uma página desatualizada recebe a explicação, não um 403.
 *
 * Sem organização: a fila atravessa todas as contas, e nenhum professor nem administrador de uma
 * escola a vê.
 */
class AccountClosureIncidentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isPlatformAdmin();
    }

    public function retry(User $user, AccountClosureIncident $incident): Response
    {
        return $user->isPlatformAdmin()
            ? Response::allow()
            : Response::deny(__('Acesso reservado a administradores da plataforma.'));
    }

    public function confirm(User $user, AccountClosureIncident $incident): Response
    {
        return $user->isPlatformAdmin()
            ? Response::allow()
            : Response::deny(__('Acesso reservado a administradores da plataforma.'));
    }
}
