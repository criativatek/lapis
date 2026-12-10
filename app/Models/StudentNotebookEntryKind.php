<?php

namespace App\Models;

/**
 * O tipo de um registo da CADERNETA PEDAGÓGICA do aluno (docs/domain-model.md §10.22). Uma
 * lista fechada e curta, escolhida num toque: o que se anota rapidamente sobre o aluno para
 * quem trabalha com ele. Nenhum tipo é clínico, disciplinar nem de classificação — a
 * caderneta nunca entra no cálculo, nos relatórios da turma nem em contexto de IA.
 *
 * As designações são texto de apresentação; o valor guardado é o código (o CHECK da base em
 * MySQL fecha a lista).
 */
enum StudentNotebookEntryKind: string
{
    case Achievement = 'achievement';
    case Difficulty = 'difficulty';
    case UsefulStrategy = 'useful_strategy';
    case ObservedProgress = 'observed_progress';
    case Participation = 'participation';
    case Autonomy = 'autonomy';
    case OtherObservation = 'other_observation';

    public function label(): string
    {
        return match ($this) {
            self::Achievement => (string) __('Conquista'),
            self::Difficulty => (string) __('Dificuldade'),
            self::UsefulStrategy => (string) __('Estratégia útil'),
            self::ObservedProgress => (string) __('Evolução observada'),
            self::Participation => (string) __('Participação'),
            self::Autonomy => (string) __('Autonomia'),
            self::OtherObservation => (string) __('Outra observação pedagógica'),
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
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
