<?php

namespace App\Services\Accompaniment;

use App\Models\Accompaniment;
use App\Models\Student;
use App\Models\User;

/**
 * O bloco discreto «Acompanhamento» que um professor da turma lê sobre um aluno
 * seu (E13, D7): QUE o aluno é acompanhado, por quem, com que responsabilidade,
 * desde quando — e a informação que quem acompanha partilhou expressamente.
 *
 * NUNCA A FINALIDADE, nunca nada registado sob o acompanhamento. Os observadores
 * da turma leem-no como os restantes professores. Só os acompanhamentos em vigor.
 * Quem chama já autorizou a leitura da turma; isto não decide acesso.
 */
class AccompanimentNotice
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function for(Student $student, User $viewer): array
    {
        return Accompaniment::query()
            ->current()
            ->where('student_id', $student->getKey())
            ->with('professional:id,name')
            ->orderBy('starts_on')
            ->orderBy('id')
            ->get()
            ->map(fn (Accompaniment $accompaniment): array => [
                'professional' => (int) $accompaniment->user_id === (int) $viewer->getKey() ? (string) __('Você') : $accompaniment->professional->name,
                'responsibility_label' => $accompaniment->responsibility->label(),
                'starts_on' => $accompaniment->starts_on->toDateString(),
                'shared_note' => $accompaniment->shared_note,
            ])
            ->values()
            ->all();
    }
}
