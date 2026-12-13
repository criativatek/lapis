<?php

namespace App\Mail;

use App\Support\Collaboration\PersonalCollaborationNotice;
use Illuminate\Mail\Mailable;

/**
 * O AVISO POR EMAIL da colaboração direta entre contas pessoais
 * (docs/colaboracao-entre-contas-pessoais.md, secção 5).
 *
 * SEM CONTEÚDO, por desenho: nem o texto do pedido, nem o tipo, nem o prazo, nem a
 * identificação do aluno, nem o nome de quem convida ou pede, nem nenhuma nota. Diz só que há
 * um convite, um pedido ou uma resposta à espera e leva à entrada «Colaboração», onde o
 * conteúdo está protegido por autenticação. O mailable nem sequer recebe o pedido: só o TIPO
 * do aviso — não há como lhe passar conteúdo por engano.
 *
 * Assuntos fixos. O `From` é o da instalação, como em todos os outros avisos.
 * SEM `ShouldQueue` (não há worker em produção); quem envia é PersonalCollaborationNotifier.
 */
class PersonalCollaborationNoticeMail extends Mailable
{
    public function __construct(public PersonalCollaborationNotice $notice) {}

    public function build(): self
    {
        return $this
            ->subject($this->notice->subject())
            ->view('emails.personal-collaboration-notice', [
                'line' => $this->notice->line(),
                'action' => $this->notice->actionLabel(),
                'url' => url($this->notice->path()),
            ]);
    }
}
