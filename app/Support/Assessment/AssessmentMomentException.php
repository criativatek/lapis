<?php

namespace App\Support\Assessment;

use RuntimeException;

/**
 * Um momento de consolidação que não se pode criar, retificar, anular ou eliminar, e o
 * motivo dito a quem o tentou — nunca «erro».
 */
class AssessmentMomentException extends RuntimeException
{
    public static function alreadySuperseded(): self
    {
        return new self('Esta versão já foi substituída por uma retificação. Retifique a versão válida.');
    }

    public static function nothingChanged(): self
    {
        return new self('Nada mudou desde a consolidação deste momento, por isso não há nada a retificar.');
    }

    public static function inRectificationChain(): self
    {
        return new self('Esta avaliação intercalar pertence a um momento que foi retificado, e as versões preservam-se. Não pode ser eliminada: anule o momento, com motivo.');
    }

    public static function annulled(): self
    {
        return new self('Este momento foi anulado e não se retifica. Para voltar a consolidar, guarde a pauta de novo.');
    }

    public static function alreadyAnnulled(): self
    {
        return new self('Este momento já foi anulado.');
    }

    public static function notInForce(): self
    {
        return new self('Só se anula a versão em vigor do momento: esta versão já foi substituída ou anulada.');
    }

    public static function hasMoment(): self
    {
        return new self('Esta avaliação intercalar já foi consolidada num momento e as versões preservam-se. Não se elimina: anule o momento, com motivo.');
    }

    public static function invalidContent(): self
    {
        return new self('Um momento tem de apontar para as duas leituras da pauta ou para uma avaliação intercalar, e nunca para ambas.');
    }
}
