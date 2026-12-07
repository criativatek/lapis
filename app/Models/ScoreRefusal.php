<?php

namespace App\Models;

use Carbon\CarbonInterface;

/**
 * Why a former student's enrollment does not accept the scores of a given
 * assessment instrument (E09). Closed vocabulary: the reasons are facts about
 * the enrollment and the instrument, never free text.
 */
enum ScoreRefusal: string
{
    /** The student left but nobody recorded WHEN: the instrument cannot be proven to predate the exit. */
    case NoExitDate = 'no_exit_date';

    /** The instrument was applied after the recorded exit date. */
    case AppliedAfterExit = 'applied_after_exit';

    /** There is an exit date but the instrument has no applied date yet to compare it with. */
    case AppliedDateUnknown = 'applied_date_unknown';

    /**
     * One sentence for the teacher, saying which case applies and nothing more.
     */
    public function explain(Enrollment $enrollment): string
    {
        return match ($this) {
            self::NoExitDate => __('Sem data de saída registada: indique-a na página da turma, ou dê uma autorização excecional, para lançar avaliações a este aluno.'),
            self::AppliedAfterExit => __('Este elemento foi aplicado depois da saída do aluno (:date): exige uma autorização excecional.', [
                'date' => $enrollment->left_on instanceof CarbonInterface ? $enrollment->left_on->format('d/m/Y') : '',
            ]),
            self::AppliedDateUnknown => __('Sem data de aplicação do elemento não é possível saber se foi aplicado antes da saída do aluno: exige uma autorização excecional.'),
        };
    }
}
