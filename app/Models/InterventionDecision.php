<?php

namespace App\Models;

/**
 * A decisão pedagógica fundamentada, tomada numa revisão (D11). O fundamento é
 * a nota da própria revisão, obrigatória para qualquer decisão que não seja
 * «manter».
 *
 * NENHUMA DECISÃO É AUTOMÁTICA nem tem efeito: escolher «cessar» não conclui,
 * suspende nem cancela a medida. O estado altera-se por uma ação própria e
 * explícita (`InterventionController::updateStatus`); aqui só se regista o que
 * o professor decidiu.
 */
enum InterventionDecision: string
{
    case Maintain = 'maintain';
    case Reformulate = 'reformulate';
    case Reinforce = 'reinforce';
    case Reduce = 'reduce';
    case Cease = 'cease';
    case ProposeAnother = 'propose_another';

    public function label(): string
    {
        return match ($this) {
            self::Maintain => __('Manter'),
            self::Reformulate => __('Reformular'),
            self::Reinforce => __('Reforçar'),
            self::Reduce => __('Reduzir'),
            self::Cease => __('Cessar'),
            self::ProposeAnother => __('Propor outra medida'),
        };
    }

    /**
     * Toda a decisão exceto «manter» exige o fundamento escrito.
     */
    public function requiresGrounds(): bool
    {
        return $this !== self::Maintain;
    }

    /**
     * @return list<array{value: string, label: string, requires_grounds: bool}>
     */
    public static function options(): array
    {
        return array_map(fn (self $case): array => [
            'value' => $case->value,
            'label' => $case->label(),
            'requires_grounds' => $case->requiresGrounds(),
        ], self::cases());
    }
}
