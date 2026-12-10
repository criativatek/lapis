<?php

namespace App\Policies;

use App\Models\DiaryTag;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Quem mexe numa etiqueta do diário (E13, contributo 1, decisão 4).
 *
 *  - Uma etiqueta PESSOAL é privada do seu dono: só ele a lê, edita, arquiva ou marca. Para
 *    qualquer outra pessoa — o responsável da organização incluído — responde 404, como uma
 *    etiqueta que não existe (o âmbito global já esconde as de outra organização).
 *  - Uma etiqueta DO SISTEMA lê-se por todos e marca-se (favorita, escondida) por cada um;
 *    nunca se edita nem se arquiva (403 com o motivo: quem pergunta já a vê).
 */
class DiaryTagPolicy
{
    public function use(User $user, DiaryTag $tag): Response
    {
        return $tag->isSystem() || $tag->isOwnedBy($user)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function update(User $user, DiaryTag $tag): Response
    {
        if ($tag->isSystem()) {
            return Response::deny((string) __('As etiquetas do sistema não se alteram: pode marcá-las como favoritas ou escondê-las.'));
        }

        return $tag->isOwnedBy($user) ? Response::allow() : Response::denyAsNotFound();
    }
}
