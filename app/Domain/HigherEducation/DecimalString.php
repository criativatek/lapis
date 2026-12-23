<?php

namespace App\Domain\HigherEducation;

use InvalidArgumentException;

/**
 * Porta de entrada para a aritmética exata (`bcmath`) do motor: os valores que
 * chegam de formulários são números ou texto validado, e aqui passam a texto
 * numérico. Um valor que não seja numérico é recusado em vez de ser calculado.
 */
final class DecimalString
{
    /**
     * @return numeric-string
     */
    public static function from(int|float|string $value): string
    {
        $text = (string) $value;

        if (! is_numeric($text)) {
            throw new InvalidArgumentException("Valor não numérico: {$text}");
        }

        return $text;
    }

    /**
     * @return numeric-string|null
     */
    public static function nullable(int|float|string|null $value): ?string
    {
        return $value === null ? null : self::from($value);
    }
}
