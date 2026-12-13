<?php

namespace App\Models;

/**
 * Cada transição de um pedido de colaboração é um evento, com autor, hora e uma nota
 * opcional cifrada. `follow_up` é a nota de seguimento de quem pede: não muda o estado.
 *
 * `commitment_cancelled` é quem assumiu a desistir do compromisso (aceite → indisponível,
 * com o motivo); `due_changed` é quem pede a alterar ou a retirar o prazo — não muda o
 * estado, e a nota é uma frase determinística com o prazo anterior e o novo.
 * `moment_changed` (E14-3) é o mesmo para o momento (dia e horas): sem texto livre.
 *
 * `student_changed` existe SÓ nos pedidos diretos entre contas pessoais: quem pede alterou,
 * acrescentou ou retirou a identificação mínima do aluno (sem texto livre na nota). Nunca é
 * escrito num pedido interno, e o restauro de um backup recusa-o lá
 * (ValidateCollaborationRequestRows).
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
    case CommitmentCancelled = 'commitment_cancelled';
    case DueChanged = 'due_changed';
    case MomentChanged = 'moment_changed';
    case StudentChanged = 'student_changed';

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
            self::CommitmentCancelled => __('Compromisso cancelado'),
            self::DueChanged => __('Prazo alterado'),
            self::MomentChanged => __('Momento alterado'),
            self::StudentChanged => __('Identificação do aluno alterada'),
        };
    }
}
