<?php

namespace App\Http\Controllers;

use App\Actions\Sharing\CrossAccountShares;
use App\Actions\Sharing\MaterialShareInvitations;
use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Models\User;
use App\Support\Sharing\MaterialSharing;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * A página pública do CONVITE DE PARTILHA A QUEM NÃO TEM CONTA (docs/partilha-de-materiais-entre-contas.md,
 * «Convites a quem não tem conta»), aberta a partir do email. Sem `auth`: quem lá chega é, quase sempre,
 * quem ainda não tem conta. O token (procurado pelo hash) é o controlo de acesso — e só deixa ver quem
 * convida e a validade, criar conta, entrar, ou recusar. NÃO ACEITA NADA SOZINHO: a partilha só aparece na
 * conta criada e confirmada com o mesmo endereço.
 *
 *  - Token desconhecido, usado, expirado ou retirado: a mesma página, «já não está disponível».
 *  - Com os convites desligados (sem a data), um token que não serve dá 404, como se a rota não
 *    existisse; um que ainda sirva (convite enviado antes) continua a deixar recusar.
 *  - Numa sessão de suporte: recusado (403, a recusa comum). O suporte não abre nem recusa convites em
 *    nome de ninguém.
 *  - Com sessão na conta do endereço (confirmado): vai diretamente à partilha, em «Colaboração › Materiais».
 */
class MaterialShareInvitationController extends Controller
{
    use RefusesDuringImpersonation;

    private const DECLINED = 'material_share_invitation_declined';

    public function __construct(
        private readonly MaterialShareInvitations $invitations,
        private readonly CrossAccountShares $shares,
    ) {}

    public function show(Request $request, string $token): Response
    {
        $this->refuseDuringImpersonation($request);

        $share = $this->invitations->find($token);

        if ($share === null) {
            $declined = $request->session()->get(self::DECLINED);

            if (is_array($declined)) {
                return $this->render($request, ['state' => 'declined', 'optedOut' => (bool) ($declined['opted_out'] ?? false)]);
            }

            abort_unless(MaterialSharing::invitationsEnabled(), 404);

            return $this->render($request, ['state' => 'invalid']);
        }

        $user = $request->user();

        if ($user instanceof User && $this->shares->pendingFor($user)->whereKey($share->getKey())->exists()) {
            return redirect()->route('material-sharing.show', $share);
        }

        if (! $user instanceof User) {
            // Para depois de criar conta (e de a confirmar) ou de entrar: o email já vem escrito no registo
            // (pode mudá-lo, mas então não vê o convite) e o destino é a lista dos convites.
            if (is_string($share->email) && $share->email !== '') {
                $request->session()->put('invitation_email', $share->email);
            }

            $request->session()->put('url.intended', route('material-sharing.index', ['separador' => 'convites'], false));
            $request->session()->flash('status', (string) __('Para ver o material partilhado consigo, use o endereço de e-mail para onde recebeu o convite.'));
        }

        return $this->render($request, [
            'state' => 'open',
            'senderName' => MaterialShareInvitations::displayName((string) $share->sender?->name),
            'expiresOn' => $share->expires_at->copy()->timezone('Europe/Lisbon')->format('d/m/Y'),
            // Criar conta e entrar só com os convites ligados; recusar, sempre.
            'canJoin' => MaterialSharing::invitationsEnabled(),
            'signedIn' => $user instanceof User,
            'declineUrl' => route('material-sharing.invitation.decline', ['token' => $token], false),
        ]);
    }

    public function decline(Request $request, string $token): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);

        $validated = $request->validate(['opt_out' => ['nullable', 'boolean']]);
        $optOut = (bool) ($validated['opt_out'] ?? false);

        if ($this->invitations->decline($token, $optOut)) {
            $request->session()->flash(self::DECLINED, ['opted_out' => $optOut]);
        } else {
            abort_unless(MaterialSharing::invitationsEnabled(), 404);
        }

        return redirect()->route('material-sharing.invitation.show', ['token' => $token], 303);
    }

    /**
     * @param  array<string, mixed>  $props
     */
    private function render(Request $request, array $props): Response
    {
        // O endereço tem o token: nada desta página fica em cache nem passa o endereço a outro sítio.
        $response = Inertia::render('auth/MaterialShareInvitation', $props)->toResponse($request);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
