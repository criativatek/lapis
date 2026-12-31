<?php

namespace App\Http\Controllers;

use App\Actions\Sharing\CrossAccountShares;
use App\Actions\Sharing\MaterialShareInvitations;
use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Models\CollaborationBlock;
use App\Models\CollaborationInvitationStatus;
use App\Models\CrossAccountShare;
use App\Models\PersonalCollaborationSetting;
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
 * convida e a validade, criar conta, entrar, recusar e opor-se. NÃO ACEITA NADA SOZINHO: a partilha só
 * aparece na conta criada e confirmada com o mesmo endereço.
 *
 * O TOKEN NÃO FICA NA SESSÃO NEM NA PÁGINA. A ligação do email (`partilhas/convite/{token}`) valida-o, guarda
 * na sessão só o HASH e redireciona para `partilhas/convite`, sem token (o fragmento — `#recusar`,
 * `#nao-receber` — acompanha o redirecionamento). O endereço anterior que a sessão guarda passa a ser esse.
 * A recusa (`POST partilhas/convite/recusar`) lê o hash da sessão.
 *
 *  - Token desconhecido, usado, expirado ou retirado: a mesma página, «já não está disponível».
 *  - Com os convites desligados (sem a data), um token que não serve dá 404, como se a rota não
 *    existisse; um que ainda sirva (convite enviado antes) continua a deixar recusar e opor-se.
 *  - Numa sessão de suporte: recusado (403, a recusa comum).
 *  - Com sessão na conta do endereço (confirmado, sem bloqueio, a receber convites): vai diretamente à
 *    partilha. Nos outros casos com sessão, a página diz porquê e o que fazer.
 */
class MaterialShareInvitationController extends Controller
{
    use RefusesDuringImpersonation;

    /** O hash do token do convite aberto nesta sessão (nunca o token). */
    private const SESSION_KEY = 'material_share_invitation';

    /** O pedido para não receber convites acabou de ficar registado (o token deixou de servir). */
    private const OPTED_OUT = 'material_share_invitation_opted_out';

    public function __construct(
        private readonly MaterialShareInvitations $invitations,
        private readonly CrossAccountShares $shares,
    ) {}

    /** A ligação do email: valida o token, guarda o hash e segue para o endereço sem token. */
    public function open(Request $request, string $token): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);

        $share = MaterialShareInvitations::validToken($token)
            ? $this->invitations->forTokenHash(MaterialShareInvitations::tokenHash($token))
            : null;

        if ($share === null) {
            $request->session()->forget(self::SESSION_KEY);
            abort_unless(MaterialSharing::invitationsEnabled(), 404);
        } else {
            $request->session()->put(self::SESSION_KEY, MaterialShareInvitations::tokenHash($token));
        }

        return redirect()->route('material-sharing.invitation.current');
    }

    public function show(Request $request): Response
    {
        $this->refuseDuringImpersonation($request);

        $share = $this->current($request);

        if ($share === null) {
            if ($request->session()->get(self::OPTED_OUT) === true) {
                return $this->render($request, ['state' => 'declined', 'optedOut' => true, 'canOptOut' => false]);
            }

            abort_unless(MaterialSharing::invitationsEnabled() || $request->session()->has(self::SESSION_KEY), 404);

            return $this->render($request, ['state' => 'invalid']);
        }

        if ($share->status === CollaborationInvitationStatus::Declined) {
            $optedOut = $this->invitations->optedOut($share);

            return $this->render($request, [
                'state' => 'declined',
                'optedOut' => $optedOut,
                'canOptOut' => ! $optedOut,
                'expiresOn' => $share->expires_at->copy()->timezone('Europe/Lisbon')->format('d/m/Y'),
            ]);
        }

        if (! $this->invitations->isOpen($share)) {
            return $this->render($request, ['state' => 'invalid']);
        }

        $user = $request->user();
        $viewer = 'guest';

        if ($user instanceof User) {
            if ($this->shares->pendingFor($user)->whereKey($share->getKey())->exists()) {
                return redirect()->route('material-sharing.show', $share);
            }

            $viewer = $this->viewerOf($user, $share);
        } else {
            // Para depois de criar conta (e de a confirmar) ou de entrar: o destino é a lista dos convites.
            // O endereço NÃO vem escrito no registo: a ligação pode ter sido reencaminhada.
            $request->session()->put('url.intended', route('material-sharing.index', ['separador' => 'convites'], false));
            $request->session()->flash('status', (string) __('Para ver o material partilhado consigo, use o endereço de e-mail para onde recebeu o convite.'));
        }

        return $this->render($request, [
            'state' => 'open',
            'senderName' => MaterialShareInvitations::displayName((string) $share->sender?->name),
            'expiresOn' => $share->expires_at->copy()->timezone('Europe/Lisbon')->format('d/m/Y'),
            // Criar conta e entrar só com os convites ligados; recusar e opor-se, sempre.
            'canJoin' => MaterialSharing::invitationsEnabled(),
            'viewer' => $viewer,
        ]);
    }

    public function decline(Request $request): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);

        $validated = $request->validate(['opt_out' => ['nullable', 'boolean']]);
        $hash = $request->session()->get(self::SESSION_KEY);

        if (! is_string($hash)) {
            abort_unless(MaterialSharing::invitationsEnabled(), 404);

            return redirect()->route('material-sharing.invitation.current', [], 303);
        }

        if ($this->invitations->respond($hash, (bool) ($validated['opt_out'] ?? false)) === 'opted_out') {
            $request->session()->flash(self::OPTED_OUT, true);
        }

        return redirect()->route('material-sharing.invitation.current', [], 303);
    }

    private function current(Request $request): ?CrossAccountShare
    {
        $hash = $request->session()->get(self::SESSION_KEY);

        return is_string($hash) ? $this->invitations->forTokenHash($hash) : null;
    }

    /**
     * Porque é que esta sessão não vê o convite: outra conta, o endereço por confirmar, quem enviou está
     * bloqueado, ou a receção de convites está desligada. Diz-se só a quem tem a sessão do endereço do
     * convite; a qualquer outra conta, só que é outra.
     *
     * @return 'other'|'unverified'|'blocked'|'not-accepting'
     */
    private function viewerOf(User $user, CrossAccountShare $share): string
    {
        if ($user->anonymized_at !== null || ! hash_equals((string) $share->email_hash, MaterialSharing::emailHash((string) $user->email))) {
            return 'other';
        }

        return match (true) {
            ! $user->hasVerifiedEmail() => 'unverified',
            CollaborationBlock::query()->where('blocker_id', $user->getKey())->where('blocked_id', $share->sender_id)->exists() => 'blocked',
            ! PersonalCollaborationSetting::acceptsInvitations($user) => 'not-accepting',
            default => 'other',
        };
    }

    /**
     * @param  array<string, mixed>  $props
     */
    private function render(Request $request, array $props): Response
    {
        // Nada desta página fica em cache nem passa o endereço a outro sítio.
        $response = Inertia::render('auth/MaterialShareInvitation', $props)->toResponse($request);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
