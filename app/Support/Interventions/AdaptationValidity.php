<?php

namespace App\Support\Interventions;

use App\Models\Intervention;
use App\Models\InterventionStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * A ÚNICA regra de vigência de uma adaptação, com a data de um elemento de avaliação
 * (docs/domain-model.md §10.1). Perguntam AQUI a leitura do elemento (AssessmentAdaptations:
 * formulário, grelha, folha de preparação), a contagem do Painel e a leitura «Desde o início
 * desta medida» — para nunca discordarem:
 *
 *  - o estado é, HOJE, «Planeada» ou «Em curso» (todos os caminhos de criação começam em
 *    «Planeada»); concluídas, suspensas e canceladas ficam de fora, porque a aplicação não
 *    guarda desde quando o estão;
 *  - a vigência (`expected_end_on`) não tinha terminado na data de referência;
 *  - com a data de um elemento (`$started`), a medida já tinha começado nessa data.
 *
 * Duas formas que dizem o mesmo, como em MeasuresReachingEnrollment: uma restrição de
 * consulta e uma pergunta em memória. Quem a medida ALCANÇA é outra regra (essa).
 */
final class AdaptationValidity
{
    /**
     * @param  Builder<Intervention>  $query
     */
    public static function constrain(Builder $query, CarbonInterface $reference, bool $started = true): void
    {
        $model = $query->getModel();
        $day = $reference->toDateString();

        $query->whereIn($model->qualifyColumn('status'), [InterventionStatus::New->value, InterventionStatus::InProgress->value])
            ->where(fn (Builder $validity) => $validity
                ->whereNull($model->qualifyColumn('expected_end_on'))
                ->orWhereDate($model->qualifyColumn('expected_end_on'), '>=', $day));

        if ($started) {
            $query->whereDate($model->qualifyColumn('started_on'), '<=', $day);
        }
    }

    public static function holds(Intervention $intervention, CarbonInterface $reference, bool $started = true): bool
    {
        $day = $reference->toDateString();

        return in_array($intervention->status, [InterventionStatus::New, InterventionStatus::InProgress], true)
            && ($intervention->expected_end_on === null || $intervention->expected_end_on->toDateString() >= $day)
            && (! $started || $intervention->started_on->toDateString() <= $day);
    }
}
