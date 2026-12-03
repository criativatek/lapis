<?php

namespace App\Support\Assessment;

use RuntimeException;

/**
 * Um momento de consolidação que não se pode criar, retificar ou eliminar, e o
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
        return new self('Esta avaliação intercalar pertence a um momento que foi retificado, e as versões preservam-se. Não pode ser eliminada.');
    }

    public static function invalidContent(): self
    {
        return new self('Um momento tem de apontar para as duas leituras da pauta ou para uma avaliação intercalar, e nunca para ambas.');
    }
}
