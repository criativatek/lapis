<?php

namespace App\Support\Classes;

use RuntimeException;

/**
 * Uma substituição que não se pode fazer, com a frase que o responsável lê.
 */
class ClassSubstitutionException extends RuntimeException
{
    public static function institutionalOnly(): self
    {
        return new self(__('As substituições só existem em organizações institucionais.'));
    }

    public static function classNotOpen(): self
    {
        return new self(__('Esta turma está arquivada ou encerrada: não aceita substituições.'));
    }

    public static function classWithoutTitular(): self
    {
        return new self(__('Esta turma não tem titular. Atribua-a em «Turmas a reatribuir» ou passe a titularidade a um membro.'));
    }

    public static function classWithoutTeacher(): self
    {
        return new self(__('Esta turma não tem professor. Atribua-a em «Turmas a reatribuir».'));
    }

    public static function notAMember(): self
    {
        return new self(__('A pessoa indicada não é membro desta organização.'));
    }

    public static function alreadyInClass(): self
    {
        return new self(__('Essa pessoa já está ligada a esta turma.'));
    }

    public static function alreadyTitular(): self
    {
        return new self(__('Essa pessoa já é titular desta turma.'));
    }

    public static function dateInThePast(): self
    {
        return new self(__('A data não pode ser anterior a hoje.'));
    }

    public static function handoverNeedsEnd(): self
    {
        return new self(__('O acesso para a passagem de testemunho precisa de uma data de fim.'));
    }

    public static function alreadyEnded(): self
    {
        return new self(__('Esta substituição já terminou.'));
    }
}
