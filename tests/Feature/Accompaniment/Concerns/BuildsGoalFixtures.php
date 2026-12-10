<?php

namespace Tests\Feature\Accompaniment\Concerns;

use App\Models\Accompaniment;
use App\Models\GoalIndicatorType;
use App\Models\GoalStatus;
use App\Models\Organization;
use App\Models\StudentGoal;
use App\Models\StudentGoalObservation;
use App\Models\StudentGoalReview;
use App\Models\User;

/**
 * Objetivos individuais fictícios (E13, EE10) sobre os acompanhamentos de
 * BuildsAccompanimentFixtures. Os textos levam marcas reconhecíveis para os testes de
 * fuga. SÓ DADOS FICTÍCIOS.
 */
trait BuildsGoalFixtures
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function goalOn(Organization $organization, Accompaniment $anchor, ?User $author = null, array $attributes = []): StudentGoal
    {
        return $this->inTenant($organization, function () use ($anchor, $author, $attributes): StudentGoal {
            $goal = new StudentGoal;
            $goal->forceFill($attributes + [
                'student_id' => $anchor->student_id,
                'accompaniment_id' => $anchor->getKey(),
                'created_by' => ($author ?? $anchor->professional)->getKey(),
                'area' => 'reading',
                'description' => 'DESCRICAO-DO-OBJETIVO',
                'initial_situation' => 'SITUACAO-INICIAL',
                'expected_outcome' => 'RESULTADO-PRETENDIDO',
                'strategies' => 'ESTRATEGIAS-DO-OBJETIVO',
                'monitoring_criteria' => 'CRITERIOS-DO-OBJETIVO',
                'starts_on' => '2026-09-20',
                'due_on' => null,
                'indicator_type' => GoalIndicatorType::Narrative,
                'status' => GoalStatus::InProgress,
                'share_with_class_teachers' => false,
            ])->save();

            return $goal;
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function observationOn(Organization $organization, StudentGoal $goal, User $author, array $attributes = []): StudentGoalObservation
    {
        return $this->inTenant($organization, function () use ($goal, $author, $attributes): StudentGoalObservation {
            $observation = new StudentGoalObservation;
            $observation->forceFill($attributes + [
                'student_goal_id' => $goal->getKey(),
                'observed_on' => '2026-10-01',
                'autonomy_level' => 'occasional_support',
                'note' => 'NOTA-DA-OBSERVACAO',
                'created_by' => $author->getKey(),
            ])->save();

            return $observation;
        });
    }

    protected function reviewOn(Organization $organization, StudentGoal $goal, User $author, string $decision = 'keep'): StudentGoalReview
    {
        return $this->inTenant($organization, function () use ($goal, $author, $decision): StudentGoalReview {
            $review = new StudentGoalReview;
            $review->forceFill([
                'student_goal_id' => $goal->getKey(),
                'reviewed_on' => '2026-10-05',
                'decision' => $decision,
                'grounds' => 'FUNDAMENTO-DA-REVISAO',
                'reviewed_by' => $author->getKey(),
            ])->save();

            return $review;
        });
    }
}
