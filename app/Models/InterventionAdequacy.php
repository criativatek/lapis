<?php

namespace App\Models;

/**
 * Se a medida continua a responder às necessidades do aluno (D11). Distinta da
 * implementação e da apreciação: uma medida pode estar a ser feita como previsto
 * e já não ser a adequada.
 *
 * A ausência de valor lê-se «não avaliada» e nunca como inadequação.
 */
enum InterventionAdequacy: string
{
    case Adequate = 'adequate';
    case PartlyAdequate = 'partly_adequate';
    case NoLongerAdequate = 'no_longer_adequate';
    case Undetermined = 'undetermined';

    public function label(): string
    {
        return match ($this) {
            self::Adequate => __('Continua adequada às necessidades'),
            self::PartlyAdequate => __('Adequada em parte'),
            self::NoLongerAdequate => __('Já não responde às necessidades'),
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
