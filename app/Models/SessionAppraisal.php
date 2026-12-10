<?php

namespace App\Models;

/**
 * A apreciação qualitativa de UMA sessão de apoio, por aluno (E13, contributo 1, decisão 4).
 * Lista FECHADA e curta, opcional, nunca uma nota nem uma pontuação: diz como correu a sessão
 * para aquele aluno, relativamente ao que se esperava naquele momento.
 *
 * REGISTAR NUM OBJETIVO (um toque, nunca automático) leva a apreciação para UMA só das leituras
 * separadas de uma observação (StudentGoalObservation) — autonomia e desempenho nunca se
 * misturam numa mesma frase:
 *
 *  - «Com dificuldade» → desempenho abaixo do esperado;
 *  - «Com algum apoio» → autonomia: apoio pontual (o desempenho fica por apreciar);
 *  - «Conforme esperado» → desempenho dentro do esperado;
 *  - «Acima do esperado» → desempenho acima do esperado.
 */
enum SessionAppraisal: string
{
    case WithDifficulty = 'with_difficulty';
    case WithSomeSupport = 'with_some_support';
    case AsExpected = 'as_expected';
    case AboveExpected = 'above_expected';

    public function label(): string
    {
        return match ($this) {
            self::WithDifficulty => __('Com dificuldade'),
            self::WithSomeSupport => __('Com algum apoio'),
            self::AsExpected => __('Conforme esperado'),
            self::AboveExpected => __('Acima do esperado'),
        };
    }

    /**
     * Os campos da observação de um objetivo que esta apreciação escreve — sempre UM.
     *
     * @return array{autonomy_level?: string, performance?: string}
     */
    public function goalObservationFields(): array
    {
        return match ($this) {
            self::WithDifficulty => ['performance' => GoalPerformance::BelowExpected->value],
            self::WithSomeSupport => ['autonomy_level' => GoalAutonomyLevel::OccasionalSupport->value],
            self::AsExpected => ['performance' => GoalPerformance::AsExpected->value],
            self::AboveExpected => ['performance' => GoalPerformance::AboveExpected->value],
        };
    }

    /**
     * O que fica escrito no objetivo, para o professor ver antes de tocar.
     */
    public function goalObservationLabel(): string
    {
        return match ($this) {
            self::WithSomeSupport => GoalAutonomyLevel::OccasionalSupport->label(),
            self::WithDifficulty => GoalPerformance::BelowExpected->label(),
            self::AsExpected => GoalPerformance::AsExpected->label(),
            self::AboveExpected => GoalPerformance::AboveExpected->label(),
        };
    }

    /**
     * @return list<array{value: string, label: string, goal_label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $case): array => [
            'value' => $case->value,
            'label' => $case->label(),
            'goal_label' => $case->goalObservationLabel(),
        ], self::cases());
    }
}
