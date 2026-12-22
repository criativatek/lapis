<?php

namespace App\Domain\HigherEducation;

use InvalidArgumentException;

/**
 * Modelos de partida do regime de avaliação. São só pontos de partida: o docente ajusta tudo, e
 * nenhum modelo é uma regra geral.
 *
 *  - «Duas provas escritas» (genérico): duas provas de peso igual e o limiar de aprovação. Sem
 *    mínimos por prova, sem carteira e SEM acréscimo de melhoria — a ausência de configuração
 *    nunca traz uma regra especial de outras UC.
 *  - «Duas provas com mínimos e acréscimo de melhoria»: a configuração validada nas UC do piloto
 *    (mínimo 8 em cada prova, carteira até 5, acréscimo de melhoria até 1,5). Só se aplica quando
 *    o docente a escolhe expressamente.
 */
final class RegimeTemplate
{
    public const TWO_EXAMS = 'two_exams';

    public const TWO_EXAMS_WITH_MINIMUMS_AND_IMPROVEMENT = 'two_exams_minimums_improvement';

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return [self::TWO_EXAMS, self::TWO_EXAMS_WITH_MINIMUMS_AND_IMPROVEMENT];
    }

    /**
     * @return array<string, mixed>
     */
    public static function attributes(string $template = self::TWO_EXAMS): array
    {
        return match ($template) {
            self::TWO_EXAMS => [
                'global_minimum' => '9.50',
                'improvement_max' => '0.00',
                'exam_minimum' => '9.50',
                'exam_max_score' => '20.00',
                'portfolio_cap' => null,
                'criteria' => [],
                'components' => [self::component('Prova 1', null, false), self::component('Prova 2', null, false)],
            ],
            self::TWO_EXAMS_WITH_MINIMUMS_AND_IMPROVEMENT => [
                'global_minimum' => '9.50',
                'improvement_max' => '1.50',
                'exam_minimum' => '9.50',
                'exam_max_score' => '20.00',
                'portfolio_cap' => '5.00',
                'criteria' => [],
                'components' => [self::component('PE1', '8.00', true), self::component('PE2', '8.00', true)],
            ],
            default => throw new InvalidArgumentException("Modelo de regime desconhecido: {$template}"),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function component(string $label, ?string $minimum, bool $allowsPortfolio): array
    {
        return [
            'label' => $label,
            'weight' => '50.00',
            'minimum_value' => $minimum,
            'minimum_base' => '20.00',
            'max_score' => '20.00',
            'allows_portfolio' => $allowsPortfolio,
        ];
    }
}
