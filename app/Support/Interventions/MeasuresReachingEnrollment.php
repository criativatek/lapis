<?php

namespace App\Support\Interventions;

use App\Models\Intervention;
use App\Models\InterventionTargetType;
use Illuminate\Database\Eloquent\Builder;

/**
 * A ÚNICA resposta a «que medidas chegam a esta inscrição?».
 *
 * Decide-se por `target_type`, NUNCA por um `enrollment_id` nulo: uma medida de
 * grupo também o tem nulo, e lê-lo como «turma inteira» fazia-a aparecer a
 * alunos que não pertencem ao grupo. As três regras:
 *
 *   - individual: a inscrição nomeada (a tabela `intervention_enrollment` e,
 *     nas linhas antigas sem pivô, a coluna `enrollment_id`);
 *   - grupo: só quem é participante;
 *   - turma: todas as inscrições da turma.
 *
 * O âmbito da turma (`class_id`) continua a ser do chamador, que já o aplica.
 * Este ficheiro responde só à pergunta «chega a esta inscrição?», num sítio, em
 * duas formas que dizem o mesmo: uma restrição de consulta e uma pergunta em
 * memória sobre medidas já carregadas.
 */
final class MeasuresReachingEnrollment
{
    /**
     * Restringe a consulta às medidas que chegam à inscrição.
     *
     * @param  Builder<Intervention>  $query
     * @param  bool  $includeClassWide  falso quando só interessam medidas que
     *                                  nomeiam alunos (por exemplo, na deteção de duplicados)
     */
    public static function constrain(Builder $query, int $enrollmentId, bool $includeClassWide = true): void
    {
        $query->where(function (Builder $reach) use ($enrollmentId, $includeClassWide): void {
            $reach
                ->whereHas('participants', fn (Builder $participants) => $participants->whereKey($enrollmentId))
                ->orWhere(fn (Builder $legacy) => $legacy
                    ->where('target_type', InterventionTargetType::Student->value)
                    ->where('enrollment_id', $enrollmentId));

            if ($includeClassWide) {
                $reach->orWhere('target_type', InterventionTargetType::SchoolClass->value);
            }
        });
    }

    /**
     * O mesmo critério, numa subconsulta ligada à tabela `enrollments` da consulta de fora:
     * as medidas que NOMEIAM essa inscrição (individuais e de grupo; nunca as da turma
     * inteira). Vai à tabela de ligação e não à relação `participants`, que traria uma
     * segunda `enrollments` para dentro da subconsulta.
     *
     * @param  Builder<Intervention>  $query
     */
    public static function constrainToOuterEnrollment(Builder $query): void
    {
        $query->where('interventions.target_type', '!=', InterventionTargetType::SchoolClass->value)
            ->where(fn (Builder $reach) => $reach
                ->whereExists(fn ($pivot) => $pivot->selectRaw('1')
                    ->from('intervention_enrollment')
                    ->whereColumn('intervention_enrollment.intervention_id', 'interventions.id')
                    ->whereColumn('intervention_enrollment.enrollment_id', 'enrollments.id'))
                ->orWhere(fn (Builder $legacy) => $legacy
                    ->where('interventions.target_type', InterventionTargetType::Student->value)
                    ->whereColumn('interventions.enrollment_id', 'enrollments.id')));
    }

    /**
     * O mesmo critério, em memória. Exige `participants` carregado (basta a
     * chave) para não haver uma consulta por medida.
     */
    public static function reaches(Intervention $intervention, int $enrollmentId): bool
    {
        if ($intervention->target_type === InterventionTargetType::SchoolClass) {
            return true;
        }

        return in_array($enrollmentId, self::participantIds($intervention), true);
    }

    /**
     * Quem a medida nomeia: o pivô e, numa medida individual antiga com o pivô
     * vazio, a coluna `enrollment_id`. Nunca deduzido de um NULL. Uma medida da
     * turma não nomeia ninguém.
     *
     * @return list<int>
     */
    public static function participantIds(Intervention $intervention): array
    {
        $ids = $intervention->participants
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        if (
            $ids === []
            && $intervention->target_type === InterventionTargetType::Student
            && $intervention->enrollment_id !== null
        ) {
            return [(int) $intervention->enrollment_id];
        }

        return array_values($ids);
    }
}
