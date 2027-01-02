<?php

namespace App\Mail;

use App\Support\Legal\LegalDocuments;
use Carbon\CarbonInterface;
use Illuminate\Mail\Mailable;

/**
 * O CONVITE DE PARTILHA A QUEM NÃO TEM CONTA (docs/partilha-de-materiais-entre-contas.md; Política,
 * «Convites de partilha a quem não tem conta»). Um único email transacional por partilha.
 *
 * TEXTO FIXO, por desenho. O mailable só recebe o nome já limpo de quem convida
 * (MaterialShareInvitations::displayName), o token e a validade: não há como lhe passar a mensagem, o
 * título ou o conteúdo por engano. Presta a informação do artigo 14.º do RGPD: quem trata os dados,
 * porque recebe a mensagem e de onde veio o endereço, como recusar, a oposição e o contacto de
 * privacidade (num parágrafo próprio) e a ligação à Política. Sem conteúdo comercial.
 *
 * AS LIGAÇÕES VÊM DE `config('app.url')`, nunca do `Host` do pedido que a originou: um cabeçalho
 * forjado não pode pôr outro domínio num email que sai em nosso nome.
 *
 * SEM `ShouldQueue` (não há worker em produção); quem envia é MaterialShareInvitations, depois da resposta.
 */
class MaterialShareInvitationMail extends Mailable
{
    public function __construct(
        public string $senderName,
        public string $token,
        public CarbonInterface $expiresAt,
    ) {}

    public function build(): self
    {
        $base = rtrim((string) config('app.url'), '/');
        $invitation = $base.route('material-sharing.invitation.show', ['token' => $this->token], false);
        $controller = LegalDocuments::controller();

        return $this
            ->subject((string) __('Um material pedagógico partilhado consigo no Lapispro'))
            ->view('emails.material-share-invitation', [
                'senderName' => $this->senderName,
                'invitationUrl' => $invitation,
                'declineUrl' => $invitation.'#recusar',
                // Abre a página com «Não quero receber mais convites» já marcado.
                'optOutUrl' => $invitation.'#nao-receber',
                'privacyUrl' => $base.route('legal.privacy', [], false),
                'expiresOn' => $this->expiresAt->toImmutable()->setTimezone('Europe/Lisbon')->format('d/m/Y'),
                'controllerName' => $controller['name'] ?? (string) __('a entidade responsável indicada na Política de Privacidade'),
                'privacyEmail' => $controller['privacy_email'],
            ]);
    }
}
