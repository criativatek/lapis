<?php

namespace App\Models;

/**
 * Os tipos de aprendizagem da biblioteca pedagógica. O valor é o `kind` da linha em
 * `report_library_entries`: os leitores que filtram pelos tipos antigos (dificuldades, estratégias,
 * descritores…) nunca veem estes.
 *
 * Uma entrada do professor é sempre dele, mesmo quando transcreve uma Aprendizagem Essencial: só uma
 * entrada do sistema, vinda de uma fonte curricular oficial registada (`curriculum_sources`), pode
 * apresentar uma referência oficial.
 */
enum LearningKind: string
{
    case Content = 'learning_content';
    case Competence = 'learning_competence';
    case Essential = 'learning_essential';

    public function label(): string
    {
        return match ($this) {
            self::Content => 'Conteúdo',
            self::Competence => 'Competência',
            self::Essential => 'Aprendizagem essencial',
        };
    }

    /**
     * @return list<string>
     */
    public static function kinds(): array
    {
        return array_map(fn (self $kind): string => $kind->value, self::cases());
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $kind): array => ['value' => $kind->value, 'label' => $kind->label()], self::cases());
    }
}
