<?php

namespace App\Policies;

use App\Models\ClassroomItem;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Quem mexe num item da Sala de Aula (opção C): só o dono, em qualquer organização. Para
 * qualquer outra pessoa — o responsável da organização incluído — responde 404, como um item
 * que não existe: os itens não pertencem a uma organização, seguem a pessoa.
 */
class ClassroomItemPolicy
{
    public function update(User $user, ClassroomItem $item): Response
    {
        return $item->isOwnedBy($user) ? Response::allow() : Response::denyAsNotFound();
    }

    public function delete(User $user, ClassroomItem $item): Response
    {
        return $item->isOwnedBy($user) ? Response::allow() : Response::denyAsNotFound();
    }
}
