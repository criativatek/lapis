<?php

namespace App\Policies;

use App\Models\ReportLibraryEntry;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Quem mexe num DESCRITOR da biblioteca pessoal (P8.2, D2). O âmbito global já esconde os de outra
 * organização. As outras entradas da biblioteca pedagógica (dificuldades, estratégias, objetivos e
 * frases do sistema ou da escola) não se alteram por aqui: respondem 404, como o que não existe.
 *
 *  - Ler e escolher no seletor passa pelo âmbito `descriptorsVisibleTo()` (os do próprio e os
 *    partilhados com a escola); o descritor privado de outra pessoa nunca aparece.
 *  - `updateDescriptor` (alterar, arquivar, reativar, partilhar): só o dono. A quem o lê por estar
 *    partilhado responde 403 com o motivo; aos outros, 404.
 *  - `updateLearning` (alterar, arquivar, reativar uma APRENDIZAGEM da biblioteca pessoal): só o dono.
 *    As aprendizagens não se partilham: a de outra pessoa, e as do sistema, respondem 404.
 */
class ReportLibraryEntryPolicy
{
    public function updateDescriptor(User $user, ReportLibraryEntry $entry): Response
    {
        if (! $entry->isDescriptor() || $entry->user_id === null) {
            return Response::denyAsNotFound();
        }

        if ($entry->isOwnedBy($user)) {
            return Response::allow();
        }

        return $entry->isShared()
            ? Response::deny((string) __('Este descritor foi partilhado por um colega: só quem o criou o altera.'))
            : Response::denyAsNotFound();
    }

    public function updateLearning(User $user, ReportLibraryEntry $entry): Response
    {
        if (! $entry->isLearning() || $entry->user_id === null || $entry->organization_id === null) {
            return Response::denyAsNotFound();
        }

        return $entry->isOwnedBy($user) ? Response::allow() : Response::denyAsNotFound();
    }
}
