<?php

namespace App\Mail;

use App\Models\TrialReminderStage;
use App\Support\Trial\TrialReminderMessages;
use Illuminate\Mail\Mailable;

/**
 * O email de fim do período experimental Pro: 7 dias antes e no fim.
 *
 * SÓ SERVIÇO, de propósito (docs/legal.md, «Avisos de fim do período
 * experimental»): diz quando termina, que a conta regressa ao Base e que os
 * registos ficam. O preço, a condição Membro Fundador e o convite a aderir
 * ficam na aplicação. O mailable nem recebe preços nem a conta: só a etapa e a
 * data — não há como lhe passar conteúdo promocional ou dados de alunos.
 *
 * A LIGAÇÃO VEM DE `config('app.url')`, nunca do `Host` do pedido: o comando
 * corre sem pedido, e um email nunca deve apontar para onde um cabeçalho
 * mandou. SEM `ShouldQueue` (não há worker em produção); quem envia é o
 * comando `trial:send-reminders`.
 */
class TrialReminderMail extends Mailable
{
    public function __construct(
        public TrialReminderStage $stage,
        public string $endDate,
    ) {}

    public function build(): self
    {
        $text = app(TrialReminderMessages::class)->email($this->stage, $this->endDate);

        return $this
            ->subject($text['subject'])
            ->view('emails.trial-reminder', [
                'title' => $text['title'],
                'paragraphs' => $text['paragraphs'],
                'url' => self::planUrl(),
                'appUrl' => rtrim((string) config('app.url'), '/'),
            ]);
    }

    public static function planUrl(): string
    {
        return rtrim((string) config('app.url'), '/').'/settings/plan';
    }
}
