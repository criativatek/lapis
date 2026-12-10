<?php

namespace App\Actions\Accompaniments;

use App\Models\Accompaniment;
use App\Models\Intervention;
use App\Models\InterventionAdequacy;
use App\Models\InterventionDecision;
use App\Models\InterventionImplementation;
use App\Models\InterventionReview;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Accompaniment\MeasureTransition;
use App\Support\Interventions\InterventionAuditProperties;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A DECISÃO DE TRANSIÇÃO sobre uma medida de um acompanhamento terminado (E13, EE19;
 * docs/domain-model.md §10.19). Quem chama já autorizou (StudentMeasureAccess::
 * mayDecideTransition) e validou o pedido.
 *
 * É a revisão de sempre (D11) — implementação, adequação, decisão e fundamento —, datada de
 * hoje na organização, com UMA de três decisões:
 *
 *  - MANTER: a medida continua no acompanhamento de quem decide (a mesma medida volta a
 *    ancorar-se, como em «Continuar esta medida»), e a revisão fica registada;
 *  - AJUSTAR (o código «reformular»): igual, com fundamento — quem decide ajusta-a depois no
 *    formulário de sempre;
 *  - TERMINAR (o código «cessar»): a medida fica na história, com a decisão e o fundamento.
 *    O estado não muda: nenhuma decisão muda o estado sozinha (InterventionDecision).
 *
 * UMA DECISÃO POR TRANSIÇÃO: um segundo pedido sobre a mesma medida é recusado (a linha da
 * medida fica bloqueada durante a decisão). Nada é automático.
 *
 * A AUDITORIA leva ids e códigos, nunca o fundamento nem nomes.
 */
class DecideMeasureTransition
{
    public function __construct(protected AuditLog $audit) {}

    /**
     * @param  array{decision: string, implementation?: string|null, adequacy?: string|null, notes?: string|null}  $data
     */
    public function decide(Intervention $measure, Accompaniment $current, User $by, array $data): InterventionReview
    {
        $decision = InterventionDecision::from($data['decision']);
        $notes = trim((string) ($data['notes'] ?? ''));

        if (! in_array($decision, MeasureTransition::DECISIONS, true)) {
            throw ValidationException::withMessages(['decision' => __('Escolha manter, ajustar ou terminar.')]);
        }

        if ($decision->requiresGrounds() && $notes === '') {
            throw ValidationException::withMessages([
                'notes' => __('Escreva o fundamento da decisão «:decision».', ['decision' => mb_strtolower(MeasureTransition::label($decision))]),
            ]);
        }

        [$review, $from] = DB::transaction(function () use ($measure, $current, $by, $data, $decision, $notes): array {
            /** @var Intervention $locked */
            $locked = Intervention::query()->whereKey($measure->getKey())->lockForUpdate()->firstOrFail();
            $locked->load(['reviews', 'accompaniment']);

            /** @var Accompaniment $anchor */
            $anchor = $locked->accompaniment;

            if (! MeasureTransition::needsDecision($locked, $anchor)) {
                throw ValidationException::withMessages(['decision' => __('Esta medida já não está por rever: a decisão de transição foi tomada.')]);
            }

            $from = (int) $locked->accompaniment_id;

            if ($decision !== InterventionDecision::Cease) {
                // A MESMA medida volta a ancorar-se no acompanhamento vigente de quem decide.
                $locked->forceFill(['accompaniment_id' => $current->getKey()])->save();
            }

            $review = $locked->reviews()->create([
                'reviewed_on' => Accompaniment::todayFor((int) $locked->organization_id)->toDateString(),
                'implementation' => isset($data['implementation']) && $data['implementation'] !== '' ? InterventionImplementation::from($data['implementation']) : null,
                'adequacy' => isset($data['adequacy']) && $data['adequacy'] !== '' ? InterventionAdequacy::from($data['adequacy']) : null,
                'decision' => $decision,
                'notes' => $notes === '' ? null : $notes,
                'reviewed_by' => $by->getKey(),
            ]);

            $measure->setRawAttributes($locked->getAttributes(), true);
            $measure->unsetRelation('accompaniment')->unsetRelation('reviews');

            return [$review, $from];
        });

        if ($decision !== InterventionDecision::Cease) {
            $this->record('intervention.continued', $measure, $by, ['from_accompaniment_id' => $from, 'via' => 'transition']);
        }

        $this->record('intervention.transition_decided', $measure, $by, [
            'decision' => $decision->value,
            'continued' => $decision !== InterventionDecision::Cease,
            'from_accompaniment_id' => $from,
            'implementation' => $review->implementation?->value,
            'adequacy' => $review->adequacy?->value,
            'has_note' => $review->notes !== null,
        ]);

        return $review;
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private function record(string $event, Intervention $measure, User $by, array $properties): void
    {
        $this->audit->record(
            $event,
            $measure,
            $by,
            summary: __('Medida do acompanhamento de um aluno.'),
            properties: [
                ...$properties,
                ...InterventionAuditProperties::base($measure),
            ],
        );
    }
}
