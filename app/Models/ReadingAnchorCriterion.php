<?php

namespace App\Models;

/**
 * Como se escolheram os alunos de uma medida que nasceu de uma leitura de resultados (E17, P1/P2).
 *
 * É a descrição do GESTO do professor, nunca um rótulo dos alunos: «abaixo do nível positivo»
 * diz como a lista foi pedida, não o que cada aluno «é». Os critérios que respeitam a escala só
 * se oferecem quando a escala do momento lido desenha a linha entre positivo e negativo; sem
 * ela só a escolha livre se aplica (nunca se empresta a linha de hoje).
 */
enum ReadingAnchorCriterion: string
{
    /** Abaixo do nível positivo no momento lido. */
    case BelowPositive = 'below_positive';

    /** Abaixo do nível positivo em momentos seguidos (a leitura persistente da Análise). */
    case PersistentBelowPositive = 'persistent_below_positive';

    /** No nível positivo ou acima: consolidação, aprofundamento, enriquecimento. */
    case AtOrAbovePositive = 'at_or_above_positive';

    /** Os alunos que o professor escolheu, sem critério de resultado. */
    case FreeSelection = 'free_selection';

    public function label(): string
    {
        return match ($this) {
            self::BelowPositive => __('Abaixo do nível positivo'),
            self::PersistentBelowPositive => __('Abaixo do nível positivo em momentos seguidos'),
            self::AtOrAbovePositive => __('No nível positivo ou acima'),
            self::FreeSelection => __('Escolha livre'),
        };
    }

    /** Se o critério depende de a escala do momento ter linha entre positivo e negativo. */
    public function needsNegativeLine(): bool
    {
        return $this !== self::FreeSelection;
    }
}
