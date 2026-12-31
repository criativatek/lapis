<?php

namespace App\Models;

/**
 * O estado do email de uma etapa. Só existe nas etapas que levam email.
 *
 *  - `pending`: ainda por enviar.
 *  - `sending`: reclamado por uma passagem, que o está a enviar. Se o processo
 *    morrer a meio, fica assim e NÃO se reenvia: não se sabe se saiu, e um
 *    email duplicado é pior do que um em falta (o aviso continua na aplicação).
 *  - `sent`: o servidor de correio aceitou-o.
 *  - `failed`: o envio falhou; volta a tentar-se enquanto a etapa estiver em
 *    vigor e houver tentativas, com espaçamento (`trial.reminders.email_retry_hours`); esgotadas, fica `failed`.
 *  - `skipped`: não se envia — sem email confirmado, emails desligados, ou a
 *    etapa já tinha passado quando chegou a vez dela.
 */
enum TrialReminderEmailStatus: string
{
    case Pending = 'pending';
    case Sending = 'sending';
    case Sent = 'sent';
    case Failed = 'failed';
    case Skipped = 'skipped';

    public function label(): string
    {
        return match ($this) {
            self::Pending => __('Email por enviar'),
            self::Sending => __('Email em envio'),
            self::Sent => __('Email enviado'),
            self::Failed => __('Email falhou'),
            self::Skipped => __('Sem email'),
        };
    }
}
