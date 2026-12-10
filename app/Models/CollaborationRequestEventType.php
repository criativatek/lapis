<?php

namespace App\Models;

/**
 * Cada transição de um pedido de colaboração é um evento, com autor, hora e uma nota
 * opcional cifrada. `follow_up` é a nota de seguimento de quem pede: não muda o estado.
 */
enum CollaborationRequestEventType: string
{
    case Created = 'created';
    case MarkedSent = 'marked_sent';
    case Accepted = 'accepted';
    case Unavailable = 'unavailable';
    case AlternativeProposed = 'alternative_proposed';
    case AlternativeAccepted = 'alternative_accepted';
    case Answered = 'answered';
    case Completed = 'completed';
    case Withdrawn = 'withdrawn';
    case FollowUp = 'follow_up';

    public function label(): string
    {
        return match ($this) {
            self::Created => __('Pedido criado'),
            self::MarkedSent => __('Marcado como enviado'),
            self::Accepted => __('Aceite'),
            self::Unavailable => __('Indisponibilidade indicada'),
            self::AlternativeProposed => __('Alternativa proposta'),
            self::AlternativeAccepted => __('Alternativa aceite'),
            self::Answered => __('Resposta registada'),
            self::Completed => __('Concluído'),
            self::Withdrawn => __('Retirado'),
            self::FollowUp => __('Nota de seguimento'),
        };
    }
}
