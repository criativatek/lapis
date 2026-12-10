<?php

namespace App\Policies;

use App\Models\PedagogicalResource;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Quem mexe num recurso do banco de recursos e estratégias (E13, EE17; §10.24). O âmbito global
 * já esconde os de outra organização.
 *
 *  - `use` (ler na biblioteca, marcar como favorito, referir num objetivo ou numa sessão): o dono,
 *    ou qualquer membro quando o dono o partilhou com a escola. Um recurso PRIVADO de outra pessoa
 *    responde 404 a todos — o responsável da organização incluído —, como um que não existe.
 *  - `update` (editar, arquivar, reativar, partilhar e deixar de partilhar): só o dono. A quem já o
 *    lê por estar partilhado responde 403 com o motivo; aos outros, 404.
 */
class PedagogicalResourcePolicy
{
    public function use(User $user, PedagogicalResource $resource): Response
    {
        return $resource->isOwnedBy($user) || $resource->isShared()
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function update(User $user, PedagogicalResource $resource): Response
    {
        if ($resource->isOwnedBy($user)) {
            return Response::allow();
        }

        return $resource->isShared()
            ? Response::deny((string) __('Este recurso foi partilhado por um colega: só quem o criou o altera.'))
            : Response::denyAsNotFound();
    }
}
