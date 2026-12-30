<?php

namespace App\Http\Controllers;

use App\Actions\Collaboration\ReportCollaborationAbuse;
use App\Actions\Sharing\CrossAccountShares;
use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Models\CrossAccountShare;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Collaboration\PersonalCollaboration;
use App\Support\Sharing\CrossAccountSharePresenter;
use App\Support\Sharing\MaterialSharing;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «Materiais» na entrada Colaboração (`/colaboracao/materiais`,
 * docs/partilha-de-materiais-entre-contas.md): o que outros utilizadores do Lapispro partilharam
 * comigo (à espera de resposta e aceites) e o que eu partilhei com outros.
 *
 * Só as duas partes leem uma partilha: o destinatário (pelo endereço confirmado enquanto espera,
 * pela conta depois de aceite) e quem a enviou. 404 a qualquer outra pessoa, ao suporte em sessão
 * de acompanhamento e com a chave desligada (RequireMaterialSharing). O destinatário lê só a
 * fotografia do envio e o nome da conta de quem enviou — nunca a escola.
 */
class MaterialSharingController extends Controller
{
    use RefusesDuringImpersonation;

    private const LIST_LIMIT = 200;

    /** @var list<string> */
    private const TABS = ['convites', 'comigo', 'por-mim'];

    public function __construct(
        private readonly CrossAccountShares $shares,
        private readonly CrossAccountSharePresenter $presenter,
        private readonly MaterialSharing $sharing,
        private readonly CurrentOrganization $tenancy,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->user($request);

        // Com a funcionalidade desligada, sem plano ou sem `collaboration`, quem já tem partilhas vê
        // só o que pode recusar e o que pode retirar (RequireMaterialSharing deixou passar só esse caso).
        $limited = ! $this->sharing->participates($user);

        $invitations = $this->shares->pendingFor($user)->with('sender:id,name')->orderByDesc('created_at')->limit(self::LIST_LIMIT)->get();
        $received = $limited ? collect() : $this->shares->acceptedFor($user)->with('sender:id,name')->orderByDesc('responded_at')->limit(self::LIST_LIMIT)->get();
        $sent = $this->shares->sentBy($user)->with('recipient:id,name')->orderByDesc('created_at')->limit(self::LIST_LIMIT)->get();

        // «Partilhados por mim» só se esconde a quem o PLANO não deixa partilhar e nunca partilhou: não
        // se mostra uma lista vazia com uma instrução que não pode seguir. Antes da data legal ou com o
        // email por confirmar, o separador fica: é lá que a página diz porquê (e o que fazer).
        $canInitiate = $this->sharing->mayInitiate($user);
        $blockedReason = $limited || $canInitiate ? null : $this->sharing->initiateBlockedReason($user);
        $sentTab = $blockedReason !== 'plan' || $sent->isNotEmpty();
        $allowed = array_filter($limited ? ['convites', 'por-mim'] : self::TABS, fn (string $key): bool => $key !== 'por-mim' || $sentTab);

        // Sem separador pedido, abre no que tem conteúdo; por omissão, «Partilhados comigo».
        $requested = (string) $request->query('separador', '');
        $tab = match (true) {
            in_array($requested, $allowed, true) => $requested,
            $invitations->isNotEmpty() => 'convites',
            $received->isNotEmpty() => 'comigo',
            $limited || $sent->isNotEmpty() => 'por-mim',
            default => 'comigo',
        };

        return Inertia::render('collaboration/Materials', [
            'tab' => $tab,
            'invitations' => $invitations->map(fn (CrossAccountShare $share): array => $this->presenter->forRecipientList($share))->values()->all(),
            'received' => $received->map(fn (CrossAccountShare $share): array => $this->presenter->forRecipientList($share))->values()->all(),
            'sent' => $sent->map(fn (CrossAccountShare $share): array => $this->presenter->forSenderList($share))->values()->all(),
            'canInitiate' => $canInitiate,
            // Porque não pode partilhar, para a página dizer a coisa certa (só quando não pode).
            'initiateBlocked' => $blockedReason,
            'sentTab' => $sentTab,
            // Numa conta pessoal com a colaboração direta, o separador «Colegas» também aparece.
            'colleagues' => app(PersonalCollaboration::class)->participates($user) && $this->tenancy->get()->isPersonal(),
            ...($limited ? ['limited' => true] : []),
        ]);
    }

    public function show(Request $request, string $share): Response
    {
        $user = $this->user($request);

        $limited = ! $this->sharing->participates($user);
        $pending = $this->shares->pendingFor($user)->with('sender:id,name')->where('ulid', $share)->first();
        $accepted = $pending === null && ! $limited ? $this->shares->acceptedFor($user)->with('sender:id,name')->where('ulid', $share)->first() : null;
        $sent = $pending === null && $accepted === null ? $this->shares->sentBy($user)->with('recipient:id,name')->where('ulid', $share)->first() : null;

        $record = $pending ?? $accepted ?? $sent;

        abort_if($record === null || ! is_array($record->snapshot), 404);

        $asRecipient = $sent === null;

        return Inertia::render('collaboration/Material', [
            'share' => [
                'ulid' => $record->ulid,
                'role' => $asRecipient ? 'recipient' : 'sender',
                'state' => $pending !== null ? 'pending' : ($accepted !== null ? 'accepted' : $this->presenter->forSenderList($record)['status']),
                'status_label' => $asRecipient ? null : $record->labelForSender(),
                'shared_by_name' => $asRecipient ? (string) $record->sender?->name : null,
                'recipient' => $asRecipient ? null : $this->presenter->forSenderList($record)['recipient'],
                'sent_on' => $record->created_at->toDateString(),
                'expires_on' => $pending !== null ? $record->expires_at->toDateString() : null,
                // Para as confirmações: quem enviou, até quando espera e até quando não pode voltar a
                // partilhar depois de retirar; quem recebe, até quando quem enviou não lhe pode voltar a
                // enviar este elemento depois de recusar.
                'waiting_until' => $asRecipient ? null : $this->presenter->forSenderList($record)['waiting_until'],
                'revoke_repeat_from' => $asRecipient ? null : $this->presenter->forSenderList($record)['revoke_repeat_from'],
                'decline_repeat_from' => $pending !== null ? CrossAccountSharePresenter::repeatFrom($record) : null,
                'message' => $record->message,
                'content' => $this->presenter->content($record->snapshot),
                // Sem a funcionalidade (ou sem plano), uma partilha à espera só se recusa.
                'can_accept' => ! $limited,
            ],
            // Para «Copiar para uma turma»: as turmas desta organização onde se pode criar um elemento.
            'classes' => $accepted === null ? [] : SchoolClass::query()
                ->writtenBy($user)->inSchool()
                ->notArchived()
                ->orderBy('label')
                ->get(['ulid', 'label'])
                ->map(fn (SchoolClass $class): array => ['ulid' => $class->ulid, 'label' => $class->label])
                ->values()
                ->all(),
        ]);
    }

    public function respond(Request $request, string $share): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        $user = $this->user($request);

        $validated = $request->validate([
            'decision' => ['required', 'in:accept,decline'],
            'block' => ['sometimes', 'boolean'],
        ]);

        $record = $this->pendingRecord($user, $share);

        if ($validated['decision'] === 'accept') {
            // Aceitar exige a funcionalidade ligada e `collaboration`; recusar e bloquear, nunca. Com a
            // conta (ou a organização) em encerramento só se recusa (EnsureAccountIsOperational deixa
            // passar esta rota por causa disso).
            abort_unless($this->sharing->participates($user), 404);
            abort_if($user->isClosureRequested() || $this->tenancy->get()->isClosureRequested(), 403, __('A sua conta está em processo de encerramento: pode recusar, mas não aceitar.'));

            $this->shares->accept($record, $user);
            Inertia::flash('toast', ['type' => 'success', 'message' => __('Aceite. O material está em «Partilhados comigo»; copie-o para uma turma quando quiser.')]);

            return to_route('material-sharing.show', $record->ulid);
        }

        $this->shares->decline($record, $user, (bool) ($validated['block'] ?? false));
        Inertia::flash('toast', ['type' => 'success', 'message' => ($validated['block'] ?? false)
            ? __('Recusado. Esta pessoa deixa de lhe poder partilhar materiais ou enviar convites. Pode desbloqueá-la em Colaboração › Colegas › Pessoas bloqueadas.')
            : __('Recusado.')]);

        return to_route('material-sharing.index', ['separador' => 'convites']);
    }

    /**
     * Retirar: só quem enviou, e em QUALQUER estado da conta e do plano — também só de consulta e com a
     * funcionalidade desligada (a rota não passa por `material-sharing` nem por `module:`).
     */
    public function revoke(Request $request, string $share): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        $user = $this->user($request);

        $record = $this->shares->sentBy($user)->where('ulid', $share)->first();
        abort_if($record === null, 404);

        $this->shares->revoke($record, $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Partilha retirada. As cópias que a pessoa já fez continuam a ser dela.')]);

        // Da página da própria partilha, que deixa de existir, volta-se à lista.
        return $request->boolean('to_list') ? to_route('material-sharing.index', ['separador' => 'por-mim']) : back();
    }

    public function dismiss(Request $request, string $share): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        $user = $this->user($request);

        $record = $this->shares->acceptedFor($user)->where('ulid', $share)->first();
        abort_if($record === null, 404);

        $this->shares->dismiss($record, $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Retirado da sua lista. As cópias que fez continuam nas suas turmas.')]);

        return to_route('material-sharing.index', ['separador' => 'comigo']);
    }

    /** Denunciar uma partilha recebida (à espera de resposta ou aceite). 404 a quem não a recebeu. */
    public function report(Request $request, string $share, ReportCollaborationAbuse $reports): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        $user = $this->user($request);

        $record = $this->shares->pendingFor($user)->where('ulid', $share)->first()
            ?? $this->shares->acceptedFor($user)->where('ulid', $share)->first();
        abort_if($record === null, 404);

        $validated = $request->validate(['note' => ['nullable', 'string', 'max:'.ReportCollaborationAbuse::NOTE_MAX]]);
        $support = $reports->report($user, $record, $validated['note'] ?? null);

        Inertia::flash('supportAcknowledgement', [
            'reference' => $support->reference,
            'emailDelivered' => $support->acknowledgementWasDelivered(),
        ]);

        return to_route('support.show', $support);
    }

    private function pendingRecord(User $user, string $share): CrossAccountShare
    {
        $record = $this->shares->pendingFor($user)->where('ulid', $share)->first();
        abort_if($record === null, 404);

        return $record;
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
