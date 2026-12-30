<?php

namespace App\Mail;

use Carbon\CarbonInterface;
use Illuminate\Mail\Mailable;

/**
 * O aviso de que o endereço de email da conta foi alterado, enviado para o
 * endereço ANTERIOR. Não leva o endereço novo nem nenhum outro dado da conta:
 * diz o que mudou, quando, e o que fazer se não foi a própria pessoa.
 *
 * A ligação é construída a partir de `app.url`, nunca do pedido que originou
 * o envio.
 *
 * SEM `ShouldQueue` (não há worker em produção), como os restantes avisos.
 */
class AccountEmailChangedMail extends Mailable
{
    public string $supportUrl;

    public function __construct(public CarbonInterface $changedAt)
    {
        $this->supportUrl = rtrim((string) config('app.url'), '/').route('support.public.create', [], false);
    }

    public function build(): self
    {
        $moment = $this->changedAt->copy()->timezone('Europe/Lisbon');

        return $this
            ->subject(__('O email da sua conta Lapispro foi alterado'))
            ->view('emails.account-email-changed', [
                'date' => $moment->format('d/m/Y'),
                'time' => $moment->format('H:i'),
                'supportUrl' => $this->supportUrl,
            ]);
    }
}
