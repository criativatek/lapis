<?php

namespace App\Policies;

use App\Models\StudentNotebookEntry;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Um registo da caderneta pedagógica (docs/domain-model.md §10.21) só o muda o seu AUTOR.
 * Ninguém edita nem elimina o registo de outra pessoa — nem quem o lê por partilha: a esses,
 * e a todos os outros, responde 404 (a existência do registo não se confirma por aqui).
 *
 * O que o autor pode mudar depois de deixar de trabalhar com o aluno (só estreitar a partilha
 * e eliminar) decide-o o controlador, que sabe o que mudou.
 */
class StudentNotebookEntryPolicy
{
    public function update(User $user, StudentNotebookEntry $entry): Response
    {
        return $this->authored($user, $entry);
    }

    public function delete(User $user, StudentNotebookEntry $entry): Response
    {
        return $this->authored($user, $entry);
    }

    protected function authored(User $user, StudentNotebookEntry $entry): Response
    {
        return (int) $entry->author_id === (int) $user->getKey()
            ? Response::allow()
            : Response::denyAsNotFound();
    }
}
