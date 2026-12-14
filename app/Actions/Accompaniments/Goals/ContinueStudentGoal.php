<?php

namespace App\Actions\Accompaniments\Goals;

use App\Models\Accompaniment;
use App\Models\GoalIndicatorType;
use App\Models\GoalStatus;
use App\Models\InterventionStatus;
use App\Models\StudentGoal;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Support\Facades\DB;

/**
 * «CONTINUAR UM OBJETIVO» de um acompanhamento terminado (E13, EE19; docs/domain-model.md
 * §10.19). Quem chama já autorizou (StudentGoalPolicy::continue).
 *
 * CRIA UM OBJETIVO NOVO no acompanhamento vigente de quem continua, com o texto copiado, e
 * guarda de onde veio (`continued_from_goal_id`). O original NUNCA se move nem se altera:
 * as observações e as revisões ficam nele, com a autoria de sempre.
 *
 * COPIA SÓ O QUE QUEM CONTINUA PODE LER (GOALS_HISTORY / GOALS_HISTORY_DETAIL): o autor do
 * original copia a descrição, a área, o resultado pretendido, as estratégias e o indicador;
 * outro profissional, só o que foi partilhado com a turma — a descrição, a área e as
 * estratégias —, e o indicador começa em narrativa. O resto (prazo, situação inicial,
 * critérios, partilha) escreve-se de novo: é um objetivo novo, em curso desde hoje.
 *
 * UMA CONTINUAÇÃO POR OBJETIVO: se já foi continuado, devolve a continuação existente sem
 * criar outra (dois toques não duplicam). A auditoria leva ids e o tipo do indicador.
 */
class ContinueStudentGoal
{
    public function __construct(protected AuditLog $audit) {}

    /**
     * @return array{0: StudentGoal, 1: bool} o objetivo novo (ou o já existente) e se foi criado agora
     */
    public function continue(StudentGoal $origin, Accompaniment $anchor, User $by): array
    {
        return DB::transaction(function () use ($origin, $anchor, $by): array {
            /** @var StudentGoal $locked */
            $locked = StudentGoal::query()->whereKey($origin->getKey())->lockForUpdate()->firstOrFail();

            $existing = StudentGoal::query()->where('continued_from_goal_id', $locked->getKey())->orderByDesc('id')->first();

            if ($existing instanceof StudentGoal) {
                return [$existing, false];
            }

            $full = (int) $locked->created_by === (int) $by->getKey();
            $type = $full ? $locked->indicator_type : GoalIndicatorType::Narrative;

            $goal = new StudentGoal;
            $goal->forceFill([
                'student_id' => $locked->student_id,
                'accompaniment_id' => $anchor->getKey(),
                'continued_from_goal_id' => $locked->getKey(),
                'created_by' => $by->getKey(),
                'area' => $locked->area,
                'description' => $locked->description,
                'expected_outcome' => $full ? $locked->expected_outcome : null,
                'strategies' => $locked->strategies,
                'indicator_type' => $type,
                'indicator_unit' => $full ? $locked->indicator_unit : null,
                'indicator_target' => $full ? $locked->indicator_target : null,
                'starts_on' => Accompaniment::todayFor((int) $anchor->organization_id)->toDateString(),
                'due_on' => null,
                'status' => GoalStatus::InProgress,
                'share_with_class_teachers' => false,
            ])->save();

            $goal->responsibles()->sync([(int) $by->getKey()]);

            // As medidas ainda abertas que serviam o original passam a servir também a
            // continuação (EE06): é o mesmo objetivo, noutro acompanhamento. O original conserva
            // as suas ligações.
            $goal->measures()->sync($locked->measures()
                ->whereIn('interventions.status', [InterventionStatus::New->value, InterventionStatus::InProgress->value])
                ->pluck('interventions.id')
                ->all());

            $this->audit->record(
                'student_goal.continued',
                $goal,
                causer: $by,
                summary: __('Objetivo individual continuado de um acompanhamento anterior.'),
                properties: [
                    'from_goal_id' => (int) $locked->getKey(),
                    'from_accompaniment_id' => (int) $locked->accompaniment_id,
                    'indicator_type' => $type->value,
                    'copied' => $full ? 'full' : 'shared',
                ],
            );

            return [$goal, true];
        });
    }
}
