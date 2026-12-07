<?php

namespace App\Support\Assessment;

use RuntimeException;

/**
 * A write of new assessment data aimed at a student who no longer attends the
 * class, without the exceptional authorization (E09). Always a readable
 * message for the teacher, never a 500.
 */
class EnrollmentNotAcceptingAssessmentsException extends RuntimeException
{
    public static function make(): self
    {
        return new self(__('Este aluno já não frequenta a turma: não é possível lançar novas avaliações sem uma autorização excecional, dada na página da turma.'));
    }

    public static function forStudents(int $count): self
    {
        return $count === 1
            ? self::make()
            : new self(__(':count alunos já não frequentam a turma: não é possível lançar novas avaliações sem uma autorização excecional, dada na página da turma.', ['count' => $count]));
    }
}
