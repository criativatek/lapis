<?php

namespace App\Models;

/**
 * O tipo de indicador de um objetivo (EE10): uma lista curta, que decide QUE valor uma
 * observação pode levar. Sem quantificação artificial — «narrativa» é o tipo por omissão
 * e não tem valor nenhum.
 *
 *  - narrativa: só observações em texto (e os níveis de autonomia e desempenho);
 *  - escala qualitativa: um nível de GoalScaleLevel;
 *  - frequência: um número inteiro de ocorrências (unidade opcional, p. ex. «por sessão»);
 *  - percentagem: 0 a 100;
 *  - duração: minutos;
 *  - nível de autonomia: o próprio nível de autonomia/necessidade de apoio é o indicador.
 */
enum GoalIndicatorType: string
{
    case Narrative = 'narrative';
    case QualitativeScale = 'qualitative_scale';
    case Frequency = 'frequency';
    case Percentage = 'percentage';
    case Duration = 'duration';
    case AutonomyLevel = 'autonomy_level';

    public function label(): string
    {
        return match ($this) {
            self::Narrative => __('Sem indicador (narrativa)'),
            self::QualitativeScale => __('Escala qualitativa'),
            self::Frequency => __('Frequência'),
            self::Percentage => __('Percentagem'),
            self::Duration => __('Duração (minutos)'),
            self::AutonomyLevel => __('Nível de autonomia'),
        };
    }

    /** O indicador leva um número na observação (e pode ter um valor-alvo). */
    public function isNumeric(): bool
    {
        return in_array($this, [self::Frequency, self::Percentage, self::Duration], true);
    }

    /**
     * Os limites do número aceite, por tipo — nunca um valor que o tipo não permite.
     *
     * @return array{min: int, max: int, integer: bool}|null
     */
    public function numericBounds(): ?array
    {
        return match ($this) {
            self::Frequency => ['min' => 0, 'max' => 9999, 'integer' => true],
            self::Percentage => ['min' => 0, 'max' => 100, 'integer' => false],
            self::Duration => ['min' => 0, 'max' => 1440, 'integer' => true],
            default => null,
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $case): array => ['value' => $case->value, 'label' => $case->label()], self::cases());
    }
}
