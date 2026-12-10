<?php

namespace App\Support\Accompaniment;

use App\Models\Accompaniment;
use App\Models\Intervention;
use App\Models\Student;
use App\Models\User;

/**
 * QUEM ESCREVE E QUEM LÊ POR INTEIRO uma medida ancorada no aluno (E13,
 * incremento F). Uma só regra, sobre a de StudentAccess:
 *
 *  - CRIAR: quem tem hoje um acompanhamento vigente do aluno (pessoal ou
 *    atribuído pela instituição). A medida ancora-se nesse acompanhamento.
 *  - ESCREVER (editar, estado, revisão, eliminar): quem tem hoje um acompanhamento
 *    vigente do aluno, numa medida VIVA (o acompanhamento a que está ancorada
 *    continua em vigor). Como numa turma qualquer titular escreve em qualquer
 *    medida da turma, qualquer profissional que acompanha hoje o aluno escreve nas
 *    medidas vivas dele.
 *  - LER POR INTEIRO (motivo, descrição, objetivo, notas das revisões): quem tem
 *    hoje um acompanhamento vigente do aluno — também a história dos
 *    acompanhamentos terminados (D8, continuidade).
 *  - CONTINUAR: uma medida da história (acompanhamento terminado), ainda aberta,
 *    por quem acompanha hoje o aluno — só por um gesto expresso, nunca sozinha.
 *  - DECIDIR NA TRANSIÇÃO (manter, ajustar, terminar): a mesma porta de continuar; é a
 *    única escrita sobre uma medida da história, e só acrescenta uma revisão (§10.19).
 *
 * O QUE NÃO DÁ ACESSO: pertencer à organização, ser o seu responsável, ter
 * acompanhado o aluno no passado, ser o autor de uma medida cujo acompanhamento
 * terminou. Os professores das turmas do aluno leem a parte que lhes serve pela
 * turma (StudentAnchoredMeasures, StudentReadingTable), nunca por aqui.
 */
final class StudentMeasureAccess
{
    public function __construct(private readonly StudentAccess $access) {}

    /**
     * O acompanhamento em que uma medida nova deste utilizador se ancora.
     */
    public function anchorFor(User $user, Student $student): ?Accompaniment
    {
        return $this->access->currentAccompaniment($user, $student);
    }

    public function mayRead(User $user, Intervention $intervention): bool
    {
        $student = $this->studentOf($intervention);

        return $student !== null && $this->access->currentAccompaniment($user, $student) !== null;
    }

    public function isLive(Intervention $intervention): bool
    {
        $anchor = $intervention->accompaniment;

        return $intervention->isStudentAnchored() && $anchor instanceof Accompaniment && $anchor->isCurrent();
    }

    public function mayWrite(User $user, Intervention $intervention): bool
    {
        return $this->isLive($intervention) && $this->mayRead($user, $intervention);
    }

    public function mayContinue(User $user, Intervention $intervention): bool
    {
        return $intervention->isStudentAnchored()
            && ! $this->isLive($intervention)
            && $intervention->status->isOpen()
            && $this->mayRead($user, $intervention);
    }

    /**
     * DECIDIR NA TRANSIÇÃO (§10.19): manter, ajustar ou terminar uma medida da história ainda
     * aberta — a mesma porta de «continuar» (quem acompanha hoje o aluno, gesto expresso).
     * Se já há decisão depois do fim da âncora, decide-o MeasureTransition, não a porta.
     */
    public function mayDecideTransition(User $user, Intervention $intervention): bool
    {
        return $this->mayContinue($user, $intervention);
    }

    private function studentOf(Intervention $intervention): ?Student
    {
        if (! $intervention->isStudentAnchored()) {
            return null;
        }

        $student = $intervention->student;

        return $student instanceof Student ? $student : null;
    }
}
