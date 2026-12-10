<?php

namespace App\Models;

/**
 * O estado de um pedido de colaboração (E14). Muda só por uma transição expressa
 * (TransitionCollaborationRequest), que fica como evento.
 *
 * Quatro coisas distintas (product-direction 1.3): a NOTIFICAÇÃO é só uma contagem; o
 * PEDIDO está pendente (`sent`, `alternative_proposed`); o COMPROMISSO é um pedido aceite
 * (`accepted`, `answered`); a INTERVENÇÃO CONCRETIZADA é `completed`.
 *
 * `prepared` existe só num pedido externo (conta pessoal): o texto está pronto e ainda não
 * foi enviado — por quem pede, por fora da aplicação.
 */
enum CollaborationRequestStatus: string
{
    case Prepared = 'prepared';
    case Sent = 'sent';
    case Accepted = 'accepted';
    case Unavailable = 'unavailable';
    case AlternativeProposed = 'alternative_proposed';
    case Answered = 'answered';
    case Completed = 'completed';
    case Withdrawn = 'withdrawn';

    public function label(): string
    {
        return match ($this) {
            self::Prepared => __('Preparado — por enviar'),
            self::Sent => __('Enviado — a aguardar resposta'),
            self::Accepted => __('Aceite — compromisso assumido'),
            self::Unavailable => __('Indisponível'),
            self::AlternativeProposed => __('Alternativa proposta'),
            self::Answered => __('Respondido'),
            self::Completed => __('Concluído — intervenção concretizada'),
            self::Withdrawn => __('Retirado'),
        };
    }

    /**
     * Fechado: nada mais acontece (a não ser ler a história).
     */
    public function isClosed(): bool
    {
        return in_array($this, [self::Completed, self::Withdrawn, self::Unavailable], true);
    }

    /**
     * A FASE, para a interface distinguir sem ambiguidade (product-direction 1.3):
     * `request` (pendente), `commitment` (assumido), `completed` (concretizado) ou
     * `closed` (sem seguimento: retirado ou indisponível).
     */
    public function phase(): string
    {
        return match ($this) {
            self::Prepared, self::Sent, self::AlternativeProposed => 'request',
            self::Accepted, self::Answered => 'commitment',
            self::Completed => 'completed',
            self::Unavailable, self::Withdrawn => 'closed',
        };
    }
}
