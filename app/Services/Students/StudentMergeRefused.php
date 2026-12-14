<?php

namespace App\Services\Students;

use RuntimeException;

/**
 * A unificação não se faz — e nada foi alterado. A mensagem é para o professor: diz o que impede,
 * por palavras, nunca o nome de uma tabela nem texto escrito sobre o aluno.
 */
class StudentMergeRefused extends RuntimeException
{
    /**
     * @param  list<string>  $reasons
     */
    public function __construct(string $message, public readonly array $reasons = [], public readonly bool $stale = false)
    {
        parent::__construct($message);
    }

    /**
     * @param  list<string>  $reasons
     */
    public static function blocked(array $reasons): self
    {
        return new self(implode(' ', $reasons), $reasons);
    }

    /** O estado mudou desde que o utilizador reviu o impacto: tem de o rever outra vez. */
    public static function changed(): self
    {
        return new self((string) __('Os dados destes alunos mudaram desde que reviu a unificação. Reveja o impacto outra vez antes de unir.'), [], true);
    }
}
