<?php

namespace App\Support\Accompaniment;

use App\Models\Accompaniment;
use App\Models\Intervention;
use App\Models\InterventionDecision;
use App\Models\InterventionReview;

/**
 * «MEDIDAS ANTERIORES POR REVER» (E13, EE19; docs/domain-model.md §10.19) — a regra, num só
 * sítio e sem consultas (trabalha sobre as revisões já carregadas, mais recentes primeiro).
 *
 * Uma medida ancorada no aluno num acompanhamento TERMINADO, ainda aberta («Planeada» ou «Em
 * curso»), está POR REVER NA TRANSIÇÃO enquanto não tiver uma revisão COM DECISÃO registada
 * depois do fim da sua âncora. Uma decisão só se regista por um gesto expresso de quem
 * acompanha hoje o aluno (AccompanimentContinuityController::decideMeasure): nada se renova
 * sozinho, e nenhum prazo ou estado a resolve por ele.
 *
 * «Depois do fim»: a revisão é de um dia posterior ao último dia da âncora; ou, se a âncora
 * foi terminada nesse mesmo dia (`ended_at`), foi gravada depois desse instante. Quem decide
 * «manter» ou «ajustar» continua a medida — ela volta a ser viva e sai da história; quem
 * decide «terminar» deixa-a na história com a decisão registada, sem lhe mudar o estado (uma
 * decisão nunca muda o estado sozinha — InterventionDecision).
 */
final class MeasureTransition
{
    /** As três decisões oferecidas na transição, pelos códigos de sempre (D11). */
    public const DECISIONS = [
        InterventionDecision::Maintain,
        InterventionDecision::Reformulate,
        InterventionDecision::Cease,
    ];

    /**
     * A decisão de transição já registada, se houver.
     */
    public static function decisionFor(Intervention $measure, Accompaniment $anchor): ?InterventionReview
    {
        $lastDay = $anchor->lastDay()?->toDateString();

        if ($lastDay === null) {
            return null;
        }

        foreach ($measure->reviews as $review) {
            if ($review->decision === null) {
                continue;
            }

            $reviewedOn = $review->reviewed_on->toDateString();

            if ($reviewedOn > $lastDay) {
                return $review;
            }

            if ($reviewedOn === $lastDay && $anchor->ended_at !== null && $review->created_at !== null && $review->created_at->greaterThanOrEqualTo($anchor->ended_at)) {
                return $review;
            }
        }

        return null;
    }

    /**
     * Por rever: aberta, da história (a âncora já não vigora) e sem decisão de transição.
     */
    public static function needsDecision(Intervention $measure, Accompaniment $anchor): bool
    {
        return $measure->status->isOpen()
            && ! $anchor->isCurrent()
            && self::decisionFor($measure, $anchor) === null;
    }

    /**
     * «Manter / Ajustar / Terminar»: a designação na transição de cada código guardado.
     */
    public static function label(InterventionDecision $decision): string
    {
        return match ($decision) {
            InterventionDecision::Maintain => __('Manter'),
            InterventionDecision::Reformulate => __('Ajustar'),
            InterventionDecision::Cease => __('Terminar'),
            default => $decision->label(),
        };
    }

    /**
     * @return list<array{value: string, label: string, requires_grounds: bool, continues: bool}>
     */
    public static function options(): array
    {
        return array_map(fn (InterventionDecision $decision): array => [
            'value' => $decision->value,
            'label' => self::label($decision),
            'requires_grounds' => $decision->requiresGrounds(),
            // Manter e ajustar continuam a medida no acompanhamento de quem decide.
            'continues' => $decision !== InterventionDecision::Cease,
        ], self::DECISIONS);
    }
}
