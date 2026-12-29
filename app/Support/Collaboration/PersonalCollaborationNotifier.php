<?php

namespace App\Support\Collaboration;

use App\Mail\PersonalCollaborationNoticeMail;
use App\Models\PersonalCollaborationSetting;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Envia os avisos por email da colaboração direta entre contas pessoais — só a contas EXISTENTES,
 * com o endereço verificado e os avisos ligados, e nunca com a chave desligada. A aplicação não
 * escreve a endereços sem conta: o convite a quem ainda não tem conta é entregue por quem convida.
 *
 * DEPOIS DA RESPOSTA (`defer`): o tempo que quem convida espera é o mesmo exista ou não uma conta
 * com o endereço — o aviso não pode servir para enumerar contas. Uma falha de entrega fica no
 * registo técnico e não interrompe nada.
 */
final class PersonalCollaborationNotifier
{
    public function notify(?User $recipient, PersonalCollaborationNotice $notice): void
    {
        if (! $this->deliverable($recipient)) {
            return;
        }

        $address = (string) $recipient->email;

        defer(function () use ($address, $notice): void {
            $this->send($address, $notice);
        });
    }

    /**
     * O mesmo aviso, JÁ — para quem já está a correr depois da resposta (dentro de um `defer`), onde
     * um segundo `defer` não teria garantia de correr. As mesmas condições de `notify`.
     */
    public function notifyNow(?User $recipient, PersonalCollaborationNotice $notice): void
    {
        if ($this->deliverable($recipient)) {
            $this->send((string) $recipient->email, $notice);
        }
    }

    /**
     * @phpstan-assert-if-true User $recipient
     */
    private function deliverable(?User $recipient): bool
    {
        return $recipient !== null
            && PersonalCollaboration::enabled()
            && $recipient->anonymized_at === null
            && $recipient->hasVerifiedEmail()
            && PersonalCollaborationSetting::emailNoticesFor($recipient);
    }

    private function send(string $address, PersonalCollaborationNotice $notice): void
    {
        try {
            Mail::to($address)->send(new PersonalCollaborationNoticeMail($notice));
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
