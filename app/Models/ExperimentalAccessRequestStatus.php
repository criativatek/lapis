<?php

namespace App\Models;

/** O estado de um pedido de acesso a uma área experimental. */
enum ExperimentalAccessRequestStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Declined = 'declined';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Pending => __('Pendente'),
            self::Approved => __('Aprovado'),
            self::Declined => __('Recusado'),
            self::Cancelled => __('Anulado'),
        };
    }
}
