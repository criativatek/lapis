<?php

namespace App\Listeners;

use App\Support\InternalDemo\InternalDemo;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Nenhum email sai para a conta de demonstração interna (`InternalDemo`).
 *
 * A ÚLTIMA PORTA, e não a única. Os avisos do período experimental excluem a
 * conta à partida (`TrialNotices::isTestOrInternal`), e a colaboração e a
 * partilha recusam-na antes de haver convite. Isto apanha o resto — lembretes,
 * encerramentos, suporte, reposição de palavra-passe, qualquer mailable ou
 * notificação, agendada ou não —, porque todos passam pelo `Mailer`, que
 * dispara `MessageSending` antes de entregar e cancela o envio quando um
 * ouvinte devolve `false`.
 *
 * O endereço da conta é de um domínio reservado que não entrega (`.invalid`).
 * Mesmo assim não se tenta: um envio recusado pelo fornecedor de email é um
 * ressalto que conta contra a reputação do remetente.
 *
 * UMA MENSAGEM COM VÁRIOS DESTINATÁRIOS em que algum seja da conta de
 * demonstração não sai para nenhum. Hoje nenhum email da aplicação mistura
 * destinatários; se algum vier a misturar, é melhor saber pelo registo do que
 * enviar a meio.
 *
 * O registo diz que houve um cancelamento e quantos destinatários tinha. Nunca
 * o endereço nem o assunto.
 */
class SuppressInternalDemoMail
{
    public function handle(MessageSending $event): ?bool
    {
        try {
            $recipients = [
                ...$event->message->getTo(),
                ...$event->message->getCc(),
                ...$event->message->getBcc(),
            ];

            foreach ($recipients as $recipient) {
                if (InternalDemo::involvesEmail($recipient->getAddress())) {
                    Log::info('demo_account.mail_suppressed', ['recipients' => count($recipients)]);

                    return false;
                }
            }
        } catch (Throwable $exception) {
            // Sem base de dados não se sabe quem é quem: na dúvida, o email segue, como antes desta porta.
            Log::warning('demo_account.mail_guard_failed', ['exception' => $exception::class]);
        }

        return null;
    }
}
