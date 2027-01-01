<?php

namespace App\Models;

/**
 * As três dimensões de um descritor pedagógico da biblioteca pessoal (P8.2, D2). O valor é o
 * `kind` da linha em `report_library_entries`: os leitores que filtram pelos tipos antigos
 * (`difficulty`, `strategy`, …) nunca veem estes.
 */
enum DescriptorDimension: string
{
    case Consolidated = 'descriptor_consolidated';
    case Difficulty = 'descriptor_difficulty';
    case Guidance = 'descriptor_guidance';

    public function label(): string
    {
        return match ($this) {
            self::Consolidated => 'Aprendizagens consolidadas',
            self::Difficulty => 'Dificuldades',
            self::Guidance => 'Orientações',
        };
    }

    /**
     * @return list<string>
     */
    public static function kinds(): array
    {
        return array_map(fn (self $dimension): string => $dimension->value, self::cases());
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $dimension): array => ['value' => $dimension->value, 'label' => $dimension->label()], self::cases());
    }
}
