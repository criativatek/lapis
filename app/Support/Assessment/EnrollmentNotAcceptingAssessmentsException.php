<?php

namespace App\Support\Assessment;

use App\Models\ScoreRefusal;
use RuntimeException;

/**
 * A write of scores aimed at a student who no longer attends the class, for an
 * instrument that is not provably older than their exit and without the
 * exceptional authorization (E09). Always a readable message for the teacher,
 * never a 500.
 *
 * The message says the case that actually applies and claims no more than is
 * true; it never tells the reader to «ask» anybody, because in a personal
 * account the teacher is the one who authorizes.
 */
class EnrollmentNotAcceptingAssessmentsException extends RuntimeException
{
    /**
     * @param  array<int, ScoreRefusal>  $refusals  one per refused enrollment
     */
    public static function forRefusals(array $refusals): self
    {
        $count = count($refusals);
        $distinct = array_unique(array_map(fn (ScoreRefusal $refusal): string => $refusal->value, $refusals));

        if ($count === 1 || count($distinct) === 1) {
            $case = $refusals[0] ?? ScoreRefusal::NoExitDate;

            if ($count === 1 && $case === ScoreRefusal::NoExitDate) {
                return new self(__('Este aluno já não frequenta a turma e não tem data de saída registada: indique a data de saída ou dê uma autorização excecional, na página da turma.'));
            }

            if ($count === 1 && $case === ScoreRefusal::AppliedAfterExit) {
                return new self(__('Este elemento foi aplicado depois da saída do aluno: lançar estas avaliações exige uma autorização excecional, na página da turma.'));
            }
        }

        return $count === 1
            ? new self(__('Este aluno já não frequenta a turma: lançar estas avaliações exige a data de saída ou uma autorização excecional, na página da turma.'))
            : new self(__(':count alunos já não frequentam a turma: lançar estas avaliações exige a data de saída ou uma autorização excecional, na página da turma.', ['count' => $count]));
    }
}
