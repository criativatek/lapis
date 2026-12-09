<?php

namespace App\Policies;

use App\Models\EnrollmentStatus;
use App\Models\Student;
use App\Models\User;
use App\Support\Accompaniment\StudentAccess;
use Illuminate\Auth\Access\Response;

/**
 * A student has no single "owning" class — they may be enrolled in several.
 * Viewing their photo is authorized if the teacher teaches at least one class
 * this student is currently, actively enrolled in. History is kept forever
 * (§ historical data is never deleted), so a student who transferred out or
 * left must not leave that teacher with indefinite access to their photo —
 * hence the Active filter, not just "some enrollment exists."
 *
 * A fotografia NÃO se abre por acompanhamento: a identificação necessária de
 * quem acompanha não inclui a imagem do aluno (E13, D6).
 */
class StudentPolicy
{
    public function viewPhoto(User $user, Student $student): bool
    {
        return $student->enrollments()
            ->where('status', EnrollmentStatus::Active)
            ->whereHas('schoolClass.teachers', fn ($query) => $query->whereKey($user->getKey()))
            ->exists();
    }

    /**
     * Abrir a ficha contextualizada de um aluno ACOMPANHADO: só com um
     * acompanhamento vigente. Quem não o tem recebe 404 — um professor da turma
     * (que lê o aluno pela «Evolução do aluno»), o responsável da organização, um
     * colega ou um aluno de outra organização são todos indistinguíveis de um
     * aluno que não existe. O acesso não se cacheia: terminar o acompanhamento, ou
     * o seu fim passar, retira-o no pedido seguinte.
     *
     * O que se LÊ depois, por tipo de informação, é a StudentReadingTable.
     */
    public function viewAccompanied(User $user, Student $student): Response
    {
        return app(StudentAccess::class)->currentAccompaniment($user, $student) !== null
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    /**
     * Pode ser objeto de um acompanhamento criado pelo próprio (conta pessoal):
     * um aluno de uma turma que o utilizador leciona. Numa instituição quem
     * escolhe o aluno é o responsável, que não passa por aqui.
     */
    public function accompany(User $user, Student $student): Response
    {
        return app(StudentAccess::class)->teaches($user, $student)
            ? Response::allow()
            : Response::denyAsNotFound();
    }
}
