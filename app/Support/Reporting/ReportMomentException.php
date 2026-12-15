<?php

namespace App\Support\Reporting;

use RuntimeException;

/**
 * Um relatório sobre um momento consolidado que não se cria, atualiza ou finaliza, e o
 * motivo dito a quem o tentou — nunca «erro».
 */
class ReportMomentException extends RuntimeException
{
    public static function noStatistics(): self
    {
        return new self('Sem leitura estatística guardada: este momento foi consolidado antes desta versão.');
    }

    public static function notIntact(): self
    {
        return new self('A leitura guardada neste momento não passou na verificação de integridade, por isso não serve de base a um relatório.');
    }

    public static function annulled(): self
    {
        return new self('Este momento foi anulado e não pode servir de base a um relatório. Escolha outra base.');
    }

    public static function superseded(): self
    {
        return new self('Este momento foi retificado: escolha a versão em vigor.');
    }

    public static function studentNotInMoment(): self
    {
        return new self('Este aluno não consta do momento consolidado, por isso não há relatório histórico sobre ele.');
    }

    public static function interimHasItsOwnPath(): self
    {
        return new self('Um momento intercalar usa a avaliação intercalar que o guarda.');
    }

    public static function otherClass(): self
    {
        return new self('Este momento não pertence a esta turma.');
    }

    public static function withoutBase(): self
    {
        return new self('Este relatório já não tem o momento consolidado de onde partiu: escolha outra base ou elimine o rascunho.');
    }
}
