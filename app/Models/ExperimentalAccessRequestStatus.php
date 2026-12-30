<?php

namespace App\Models;

/**
 * O estado de um pedido de acesso a uma área experimental. `cancelled` é o pedido encerrado pela
 * plataforma SEM decisão (um engano, um repetido, um que deixou de fazer sentido): não se chama
 * «anulado» para não se confundir com o «Anular» de desfazer (docs/usabilidade.md §8). `withdrawn` é
 * o pedido que o PRÓPRIO professor retirou enquanto estava pendente: não é uma decisão da plataforma.
 */
enum ExperimentalAccessRequestStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Declined = 'declined';
    case Cancelled = 'cancelled';
    case Withdrawn = 'withdrawn';

    public function label(): string
    {
        return match ($this) {
            self::Pending => __('Pendente'),
            self::Approved => __('Aprovado'),
            self::Declined => __('Recusado'),
            self::Cancelled => __('Encerrado sem decisão'),
            self::Withdrawn => __('Retirado pelo professor'),
        };
    }
}
