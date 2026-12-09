<?php

namespace App\Models;

/**
 * Se a medida está a ser executada como foi planeada (D11) — um facto sobre a
 * execução, distinto de a medida resultar (a apreciação) e de ela continuar
 * adequada (a adequação).
 *
 * NADA AQUI É CALCULADO: só existe quando alguém o escolhe, e a ausência de
 * valor lê-se «não avaliada», nunca como «não foi implementada».
 */
enum InterventionImplementation: string
{
    case AsPlanned = 'as_planned';
    case Partially = 'partially';
    case NotImplemented = 'not_implemented';
    case Undetermined = 'undetermined';

    public function label(): string
    {
        return match ($this) {
            self::AsPlanned => __('Como previsto'),
            self::Partially => __('Parcialmente'),
            self::NotImplemented => __('Não foi implementada'),
            self::Undetermined => __('Ainda não é possível dizer'),
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $case): array => [
            'value' => $case->value,
            'label' => $case->label(),
        ], self::cases());
    }
}
