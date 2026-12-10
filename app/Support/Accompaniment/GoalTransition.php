<?php

namespace App\Support\Accompaniment;

use App\Models\Accompaniment;
use App\Models\GoalStatus;
use App\Models\StudentGoal;
use Carbon\CarbonInterface;

/**
 * «OBJETIVOS POR REVER» (E13, EE19; docs/domain-model.md §10.19) — a regra, num só sítio e sem
 * consultas, irmã de MeasureTransition.
 *
 * Um objetivo «Em curso» cuja âncora TERMINOU (pelo dia da organização) e que ninguém continuou
 * fica POR REVER. Não é um estado guardado: o estado do objetivo continua «Em curso», com a
 * autoria e a história de sempre — terminar um acompanhamento nunca conclui, nem dá por
 * alcançado, nenhum objetivo. A marca desaparece quando quem acompanha hoje o aluno o CONTINUA
 * (ContinueStudentGoal): o original fica como história, ligado ao novo.
 *
 * Quem chama já decidiu que o leitor pode ver o objetivo (GOALS_HISTORY); isto só diz se a
 * marca se mostra.
 */
final class GoalTransition
{
    /**
     * Por rever: «Em curso», da história (a âncora já não vigora) e sem continuação.
     *
     * @param  bool  $continued  se já existe um objetivo que o continua
     */
    public static function toReview(StudentGoal $goal, Accompaniment $anchor, bool $continued, ?CarbonInterface $on = null): bool
    {
        return $goal->status === GoalStatus::InProgress
            && ! $anchor->isCurrent($on)
            && ! $continued;
    }

    public static function label(): string
    {
        return (string) __('Por rever');
    }
}
