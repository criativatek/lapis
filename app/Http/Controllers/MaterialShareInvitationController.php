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
use App\Support\Legal\LegalDocuments;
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
 * na sessão só o HASH, pelo ulid da partilha, e redireciona para `partilhas/convite?partilha=<ulid>`, sem
 * token (o fragmento — `#recusar`, `#nao-receber` — acompanha o redirecionamento). O endereço anterior que
 * a sessão guarda passa a ser esse. A recusa (`POST partilhas/convite/recusar`) traz o ulid da partilha
 * que a página mostrou e responde só a essa: com dois convites abertos, nunca se recusa o errado.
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

    /**
     * Os convites abertos nesta sessão, `ulid da partilha => hash do token` (nunca o token). Com dois
     * convites abertos em separadores diferentes, cada página responde só ao seu.
     */
    private const SESSION_KEY = 'material_share_invitations';

    /** Os convites (pelo ulid) cuja oposição acabou de ficar registada (o token deixou de servir). */
    private const OPTED_OUT = 'material_share_invitation_opted_out';

    /** Uma recusa chegou sem o convite na sessão: nada foi recusado. */
    private const NOTHING_DECLINED = 'material_share_invitation_nothing_declined';

    /** Um pedido para não receber mais chegou quando o convite já não servia: não ficou registado. */
    private const OPT_OUT_NOT_RECORDED = 'material_share_invitation_opt_out_not_recorded';

    /** Quantos convites a sessão lembra ao mesmo tempo. */
    private const REMEMBERED = 5;

    public function __construct(
        private readonly MaterialShareInvitations $invitations,
        private readonly CrossAccountShares $shares,
    ) {}

    /** A ligação do email: valida o token, guarda o hash e segue para o endereço sem token. */
    public function open(Request $request, string $token): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);

        $hash = MaterialShareInvitations::validToken($token) ? MaterialShareInvitations::tokenHash($token) : null;
        $share = $hash === null ? null : $this->invitations->forTokenHash($hash);

        if ($share === null) {
            abort_unless(MaterialSharing::invitationsEnabled(), 404);

            return redirect()->route('material-sharing.invitation.current');
        }

        $remembered = array_filter($this->remembered($request), fn (string $value, string $ulid): bool => $ulid !== $share->ulid, ARRAY_FILTER_USE_BOTH);
        $remembered[$share->ulid] = $hash;
        $request->session()->put(self::SESSION_KEY, array_slice($remembered, -self::REMEMBERED, null, true));

        return redirect()->route('material-sharing.invitation.current', ['partilha' => $share->ulid]);
    }

    public function show(Request $request): Response
    {
        $this->refuseDuringImpersonation($request);

        $ulid = $request->query('partilha');
        $ulid = is_string($ulid) ? $ulid : '';
        $share = $this->current($request, $ulid);

        if ($share === null) {
            $optedOut = $request->session()->get(self::OPTED_OUT);

            if (is_string($optedOut) && $optedOut !== '' && hash_equals($optedOut, $ulid)) {
                return $this->render($request, ['state' => 'declined', 'optedOut' => true, 'canOptOut' => false]);
            }

            abort_unless(MaterialSharing::invitationsEnabled() || $this->remembered($request) !== [], 404);

            // A sessão já não tem este convite (expirou, ou outro navegador): abre-se de novo pela ligação
            // do email. Não se diz que foi recusado, retirado ou aceite.
            if ($ulid !== '' && ! array_key_exists($ulid, $this->remembered($request))) {
                return $this->render($request, ['state' => 'reopen', 'nothingDeclined' => $request->session()->get(self::NOTHING_DECLINED) === true]);
            }

            return $this->render($request, ['state' => 'invalid']
                + ($request->session()->get(self::OPT_OUT_NOT_RECORDED) === true ? ['notRecorded' => true] : []));
        }

        if ($share->status === CollaborationInvitationStatus::Declined) {
            $optedOut = $this->invitations->optedOut($share);

            return $this->render($request, [
                'state' => 'declined',
                'share' => $share->ulid,
                'optedOut' => $optedOut,
                'canOptOut' => ! $optedOut,
                'expiresOn' => $share->expires_at->copy()->timezone('Europe/Lisbon')->format('d/m/Y'),
            ]);
        }

        // O token ainda serve mas a partilha já não se pode aceitar (quem enviou está a encerrar a conta):
        // a oposição continua à mão.
        if (! $this->invitations->isOpen($share)) {
            return $this->render($request, ['state' => 'invalid', 'share' => $share->ulid, 'canOptOut' => ! $this->invitations->optedOut($share)]);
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
            'share' => $share->ulid,
            'senderName' => MaterialShareInvitations::displayName((string) $share->sender?->name),
            'expiresOn' => $share->expires_at->copy()->timezone('Europe/Lisbon')->format('d/m/Y'),
            // Criar conta e entrar só com os convites ligados; recusar e opor-se, sempre.
            'canJoin' => MaterialSharing::invitationsEnabled(),
            'viewer' => $viewer,
            // «Reenviar a ligação de confirmação» acabou de enviar uma (Fortify volta aqui com este estado).
            'verificationSent' => $viewer === 'unverified' && $request->session()->get('status') === 'verification-link-sent',
        ]);
    }

    public function decline(Request $request): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);

        $validated = $request->validate([
            'opt_out' => ['nullable', 'boolean'],
            'share' => ['nullable', 'string', 'max:26'],
        ]);
        $ulid = (string) ($validated['share'] ?? '');
        $hash = $this->remembered($request)[$ulid] ?? null;

        if ($hash === null) {
            abort_unless(MaterialSharing::invitationsEnabled() || $this->remembered($request) !== [], 404);
            $request->session()->flash(self::NOTHING_DECLINED, true);

            return redirect()->route('material-sharing.invitation.current', $ulid === '' ? [] : ['partilha' => $ulid], 303);
        }

        $optOut = (bool) ($validated['opt_out'] ?? false);
        $result = $this->invitations->respond($hash, $ulid, $optOut);

        if ($result === 'opted_out') {
            $request->session()->flash(self::OPTED_OUT, $ulid);
        } elseif ($result === 'invalid' && $optOut) {
            $request->session()->flash(self::OPT_OUT_NOT_RECORDED, true);
        }

        return redirect()->route('material-sharing.invitation.current', ['partilha' => $ulid], 303);
    }

    /** @return array<string, string> */
    private function remembered(Request $request): array
    {
        $remembered = $request->session()->get(self::SESSION_KEY);

        return is_array($remembered)
            ? array_filter($remembered, fn (mixed $hash, mixed $ulid): bool => is_string($hash) && is_string($ulid), ARRAY_FILTER_USE_BOTH)
            : [];
    }

    private function current(Request $request, string $ulid): ?CrossAccountShare
    {
        $hash = $this->remembered($request)[$ulid] ?? null;
        $share = $hash === null ? null : $this->invitations->forTokenHash($hash);

        return $share !== null && hash_equals($share->ulid, $ulid) ? $share : null;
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
        // Quando o convite já não serve, a oposição faz-se pelo contacto de privacidade.
        if (in_array($props['state'], ['invalid', 'reopen'], true)) {
            $props['privacyEmail'] = LegalDocuments::controller()['privacy_email'];
        }

        // Nada desta página fica em cache nem passa o endereço a outro sítio.
        $response = Inertia::render('auth/MaterialShareInvitation', $props)->toResponse($request);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
