<?php

namespace App\Support\Assessment;

use RuntimeException;

/**
 * A write of scores aimed at a student who no longer attends the class, for an
 * instrument that is not provably older than their exit and without the
 * exceptional authorization (E09). Always a readable message for the teacher,
 * never a 500.
 *
 * The message claims no more than is true: it does not say the student cannot
 * be assessed, only that nothing proves this instrument predates the exit.
 */
class EnrollmentNotAcceptingAssessmentsException extends RuntimeException
{
    public static function make(): self
    {
        return new self(__('Este aluno já não frequenta a turma e não está provado que este elemento tenha sido aplicado antes da saída: para lançar estas avaliações, registe a data de saída ou peça uma autorização excecional, na página da turma.'));
    }

    public static function forStudents(int $count): self
    {
        return $count === 1
            ? self::make()
            : new self(__(':count alunos já não frequentam a turma e não está provado que este elemento tenha sido aplicado antes da saída: para lançar estas avaliações, registe a data de saída ou peça uma autorização excecional, na página da turma.', ['count' => $count]));
    }
}
