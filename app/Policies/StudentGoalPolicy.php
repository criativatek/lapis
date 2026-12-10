<?php

namespace App\Policies;

use App\Models\Accompaniment;
use App\Models\Student;
use App\Models\StudentGoal;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Quem lê e escreve os objetivos individuais de um aluno (E13; D6, D7, D8;
 * docs/domain-model.md §10.15). A pergunta é sempre a mesma, lida da base de dados no
 * pedido: ESTE UTILIZADOR TEM HOJE UM ACOMPANHAMENTO VIGENTE DO ALUNO? Sem ele, 404 —
 * o professor da turma (que lê só o partilhado, pela «Evolução do aluno»), o responsável
 * da organização que não acompanha, um colega ou outra organização são indistinguíveis de
 * um objetivo que não existe.
 *
 *  - `create`: quem acompanha hoje o aluno (a âncora é o SEU acompanhamento vigente).
 *  - `view`: quem acompanha hoje o aluno — também um objetivo que já é história (o que se
 *    lê dele decide-o StudentGoalReader).
 *  - `write`: quem acompanha hoje o aluno, e só enquanto a âncora do objetivo está em
 *    vigor. Um objetivo de um acompanhamento terminado consulta-se, não se escreve (403
 *    com o motivo: quem pergunta já o pode ler).
 *  - `continue`: quem acompanha hoje o aluno, num objetivo que é história e cujo texto lê —
 *    cria um objetivo novo, nunca altera o original (continuidade, §10.19).
 */
class StudentGoalPolicy
{
    public function create(User $user, Student $student): Response
    {
        return $this->accompaniesToday($user, (int) $student->getKey())
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function view(User $user, StudentGoal $goal): Response
    {
        return $this->accompaniesToday($user, (int) $goal->student_id)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function write(User $user, StudentGoal $goal): Response
    {
        if (! $this->accompaniesToday($user, (int) $goal->student_id)) {
            return Response::denyAsNotFound();
        }

        return $goal->isActive()
            ? Response::allow()
            : Response::deny((string) __('Este objetivo pertence a um acompanhamento que já terminou: só se consulta.'));
    }

    /**
     * CONTINUAR um objetivo da história (§10.19): quem acompanha hoje o aluno, num objetivo
     * cuja âncora terminou e cujo texto pode ler (o próprio autor, ou o partilhado com a
     * turma — GOALS_HISTORY). Cria um objetivo NOVO; o original nunca se escreve. 404 a quem
     * não acompanha; 403 com o motivo a quem já o lê.
     */
    public function continue(User $user, StudentGoal $goal): Response
    {
        if (! $this->accompaniesToday($user, (int) $goal->student_id)) {
            return Response::denyAsNotFound();
        }

        if ($goal->isActive()) {
            return Response::deny((string) __('Este objetivo está em curso: continua-se nele próprio.'));
        }

        $legible = (int) $goal->created_by === (int) $user->getKey() || $goal->share_with_class_teachers;

        return $legible && trim((string) $goal->description) !== ''
            ? Response::allow()
            : Response::deny((string) __('Só se continua um objetivo cujo texto pode ler.'));
    }

    /**
     * A mesma regra de StudentAccess::currentAccompaniment, pelo id do aluno: não há
     * permissões em cache, terminar retira o acesso no pedido seguinte.
     */
    private function accompaniesToday(User $user, int $studentId): bool
    {
        return Accompaniment::query()
            ->current()
            ->forProfessional($user)
            ->where('student_id', $studentId)
            ->exists();
    }
}
