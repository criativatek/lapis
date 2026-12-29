<?php

namespace App\Http\Controllers;

use App\Actions\Collaboration\CollaborationInvitations;
use App\Actions\Collaboration\CollaborationRelationships;
use App\Actions\Collaboration\DirectCollaborationRequests;
use App\Actions\Collaboration\ReportCollaborationAbuse;
use App\Actions\Collaboration\SetColleagueDiscovery;
use App\Actions\Sharing\CrossAccountShares;
use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Models\CollaborationBlock;
use App\Models\CollaborationInvitation;
use App\Models\CollaborationInvitationChannel;
use App\Models\CollaborationInvitationStatus;
use App\Models\CollaborationRelationship;
use App\Models\CollaborationRequestKind;
use App\Models\DirectCollaborationRequest;
use App\Models\EnrollmentStatus;
use App\Models\Organization;
use App\Models\PersonalCollaborationSetting;
use App\Models\SchoolClass;
use App\Models\SupportRequest;
use App\Models\User;
use App\Services\Collaboration\DirectCollaborationReader;
use App\Support\Accompaniment\CollaborationMoment;
use App\Support\Collaboration\ColleagueSearch;
use App\Support\Collaboration\DirectCollaborationAccess;
use App\Support\Collaboration\PersonalCollaboration;
use App\Support\Privacy\BlindIndex;
use App\Support\Sharing\MaterialSharing;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A colaboração direta entre contas pessoais (docs/colaboracao-entre-contas-pessoais.md;
 * docs/domain-model.md §10.23). Atrás de `personal-collaboration`: 404 com a chave desligada.
 *
 * «Colegas» (`/colaboracao/colegas`): convites recebidos e enviados, relações, bloqueios e
 * preferências. Os pedidos diretos aparecem na lista «Colaboração» de sempre e abrem-se na mesma
 * página dos pedidos internos; criam-se a partir de uma relação, com a pré-visualização do que a
 * outra parte vai ler.
 *
 * SEM ENUMERAÇÃO: convidar responde sempre o mesmo; um convite ou um pedido que não é de quem lê
 * responde 404. Títulos de página genéricos; nada em emails com conteúdo, IA ou pesquisa.
 */
class PersonalCollaborationController extends Controller
{
    use RefusesDuringImpersonation;

    public function __construct(
        private readonly PersonalCollaboration $collaboration,
        private readonly DirectCollaborationAccess $access,
        private readonly DirectCollaborationReader $reader,
        private readonly CurrentOrganization $currentOrganization,
    ) {}

    // ------------------------------------------------------------ colegas

    public function colleagues(Request $request): Response
    {
        $user = $this->user($request);
        $limits = PersonalCollaboration::limits();

        $sent = CollaborationInvitation::query()
            ->where('inviter_id', $user->getKey())
            ->with('invitee:id,name')
            ->orderByDesc('created_at')
            ->limit(50)
            ->get();

        $blocks = CollaborationBlock::query()->where('blocker_id', $user->getKey())->with('blocked:id,name')->orderBy('created_at')->get();

        return Inertia::render('collaboration/Colleagues', [
            // A partilha de materiais entre contas: o separador «Materiais». Só com a funcionalidade ligada.
            ...(app(MaterialSharing::class)->participates($user) ? ['materialSharing' => ['awaiting' => app(CrossAccountShares::class)->awaitingCount($user)]] : []),
            'dataNotice' => PersonalCollaboration::DATA_NOTICE,
            'canInvite' => $this->collaboration->mayInitiate($user),
            'canAccept' => $this->collaboration->mayAccept($user),
            'verified' => $user->hasVerifiedEmail(),
            'institution' => $this->institutionContext(),
            'received' => $this->collaboration->invitationsFor($user)->map(fn (CollaborationInvitation $invitation): array => [
                'ulid' => $invitation->ulid,
                'inviter' => $invitation->inviter->name,
                'introduction' => $invitation->introduction,
                'expires_on' => $invitation->expires_at->timezone('Europe/Lisbon')->toDateString(),
            ])->values()->all(),
            'sent' => $sent->map(fn (CollaborationInvitation $invitation): array => [
                'ulid' => $invitation->ulid,
                'channel' => $invitation->channel->value,
                // O endereço só enquanto o convite espera; depois, o nome de quem aceitou, ou nada.
                // Quem foi encontrado pelo nome aparece sempre pelo nome: quem convidou não conhece o endereço.
                'label' => $invitation->status === CollaborationInvitationStatus::Accepted || $invitation->by_name
                    ? ($invitation->invitee->name ?? (string) __('Aceite'))
                    : ($invitation->channel === CollaborationInvitationChannel::Email ? ($invitation->email ?? (string) __('Convite por endereço')) : (string) __('Convite por código')),
                'status_label' => $invitation->status->labelForInviter($invitation->expires_at->isPast()),
                'expires_on' => $invitation->expires_at->timezone('Europe/Lisbon')->toDateString(),
                'can_revoke' => in_array($invitation->status, [CollaborationInvitationStatus::Pending, CollaborationInvitationStatus::Declined], true) && $invitation->expires_at->isFuture(),
            ])->values()->all(),
            'relationships' => $this->collaboration->activeRelationships($user)->map(fn (CollaborationRelationship $relationship): array => $this->relationshipRow($relationship, $user))->values()->all(),
            'blocks' => $blocks->map(fn (CollaborationBlock $block): array => ['ulid' => $block->ulid, 'name' => $block->blocked->name])->values()->all(),
            'settings' => [
                'email_notices' => PersonalCollaborationSetting::emailNoticesFor($user),
                'accepts_invitations' => PersonalCollaborationSetting::acceptsInvitations($user),
            ],
            'limits' => [
                'invitation_days' => $limits['invitation_days'],
                'invitations_per_day' => $limits['invitations_per_day'],
                'pending_invitations' => $limits['pending_invitations'],
                'repeat_after_days' => $limits['repeat_after_days'],
                'introduction_max' => $limits['introduction_max'],
            ],
            // O código de um convite acabado de criar: mostra-se UMA vez.
            'createdCode' => $request->session()->get('collaboration_code'),
            // Procurar pelo nome. A chave só existe com a pesquisa disponível nesta instalação.
            ...(ColleagueSearch::available() ? ['nameSearch' => $this->nameSearch($user)] : []),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function nameSearch(User $user): array
    {
        $setting = PersonalCollaborationSetting::query()->where('user_id', $user->getKey())->first();
        $limits = ColleagueSearch::limits();

        return [
            'name' => $user->name,
            'findable' => (bool) $setting?->findable_by_name,
            'professional_info' => $setting?->professional_info,
            'professional_info_max' => $limits['professional_info_max'],
            'min_letters' => $limits['min_letters'],
            // A sugestão para ligar a preferência dispensa-se neste dispositivo, por conta.
            'hint_key' => 'lapis.colleagues.findable-hint.'.substr(BlindIndex::of('colleague-search-hint:'.$user->getKey()), 0, 16),
        ];
    }

    /**
     * Procurar um colega pelo nome (secção 16). POST, para o nome procurado não ficar em endereços
     * nem em registos de acesso. Responde JSON e nada se guarda.
     */
    public function search(Request $request, ColleagueSearch $search): JsonResponse
    {
        $user = $this->user($request);
        $this->ensureNameSearch();
        $this->ensureMayInitiate($user);

        $validated = $request->validate(
            ['name' => ['required', 'string', 'max:100']],
            ['name.required' => __('Escreva o nome que quer procurar.'), 'name.max' => __('Escreva um nome mais curto.')],
        );

        return response()->json($search->search($user, (string) $validated['name']))
            ->header('Cache-Control', 'no-store, private');
    }

    /** Convidar alguém encontrado na pesquisa. A referência volta a ser verificada por inteiro. */
    public function inviteFound(Request $request, ColleagueSearch $search, CollaborationInvitations $invitations): RedirectResponse
    {
        $user = $this->user($request);
        $this->ensureNameSearch();
        $this->ensureMayInitiate($user);

        $validated = $request->validate([
            'reference' => ['required', 'string', 'max:1000'],
            'introduction' => ['nullable', 'string', 'max:1000'],
        ]);

        $invitee = $search->resolve($user, (string) $validated['reference']);

        if ($invitee === null) {
            throw ValidationException::withMessages(['reference' => (string) __('Não foi possível convidar a partir desta pesquisa. Procure de novo pelo nome.')]);
        }

        $invitations->inviteFound($user, $invitee, $validated['introduction'] ?? null);

        Inertia::flash('toast', ['type' => 'success', 'message' => (string) __('Convite enviado. A pessoa vê-o na sua entrada «Colaboração» e decide se aceita. É válido :days dias.', ['days' => PersonalCollaboration::limits()['invitation_days']])]);

        return to_route('personal-collaboration.colleagues');
    }

    /** «Permitir que outros professores me encontrem pelo nome». */
    public function discovery(Request $request, SetColleagueDiscovery $discovery): RedirectResponse
    {
        $user = $this->user($request);
        $this->ensureNameSearch();

        $validated = $request->validate([
            'findable_by_name' => ['required', 'boolean'],
            'professional_info' => ['nullable', 'string', 'max:1000'],
        ]);

        $discovery->handle($user, (bool) $validated['findable_by_name'], $validated['professional_info'] ?? null);

        Inertia::flash('toast', ['type' => 'success', 'message' => (string) __('Preferências guardadas.')]);

        return to_route('personal-collaboration.colleagues');
    }

    private function ensureNameSearch(): void
    {
        abort_unless(ColleagueSearch::available(), 404);
    }

    public function invite(Request $request, CollaborationInvitations $invitations): RedirectResponse
    {
        $user = $this->user($request);
        $this->ensureMayInitiate($user);

        $validated = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
            'introduction' => ['nullable', 'string', 'max:1000'],
        ]);

        $invitations->inviteByEmail($user, (string) $validated['email'], $validated['introduction'] ?? null);

        // A MESMA resposta, exista ou não uma conta com o endereço.
        Inertia::flash('toast', ['type' => 'success', 'message' => (string) __('Convite registado. Se o endereço for de uma conta Lapispro que aceite convites, a pessoa vê-o na sua entrada «Colaboração». É válido :days dias.', ['days' => PersonalCollaboration::limits()['invitation_days']])]);

        return to_route('personal-collaboration.colleagues');
    }

    public function inviteByCode(Request $request, CollaborationInvitations $invitations): RedirectResponse
    {
        $user = $this->user($request);
        $this->ensureMayInitiate($user);

        $validated = $request->validate(['introduction' => ['nullable', 'string', 'max:1000']]);

        [, $code] = $invitations->createCode($user, $validated['introduction'] ?? null);

        return to_route('personal-collaboration.colleagues')->with('collaboration_code', $code);
    }

    public function redeem(Request $request, CollaborationInvitations $invitations): RedirectResponse
    {
        $user = $this->user($request);
        $this->ensureMayAccept($user);

        $validated = $request->validate(['code' => ['required', 'string', 'max:40']]);

        $key = 'collaboration-code:'.$user->getKey();

        if (RateLimiter::tooManyAttempts($key, PersonalCollaboration::limits()['code_attempts_per_hour'])) {
            throw ValidationException::withMessages(['code' => (string) __('Demasiadas tentativas. Tente de novo mais tarde.')]);
        }

        RateLimiter::hit($key, 3600);

        $invitations->redeemCode($user, (string) $validated['code']);

        Inertia::flash('toast', ['type' => 'success', 'message' => (string) __('Convite aceite. Já podem trocar pedidos de colaboração.')]);

        return to_route('personal-collaboration.colleagues');
    }

    public function respond(Request $request, string $invitation, CollaborationInvitations $invitations): RedirectResponse
    {
        $user = $this->user($request);
        $this->ensureMayAccept($user);

        $validated = $request->validate(['response' => ['required', Rule::in(['accept', 'decline', 'block'])]]);
        $model = CollaborationInvitation::query()->where('ulid', $invitation)->firstOrFail();

        match ($validated['response']) {
            'accept' => $invitations->accept($model, $user),
            'decline' => $invitations->decline($model, $user),
            default => $invitations->decline($model, $user, block: true),
        };

        Inertia::flash('toast', ['type' => 'success', 'message' => (string) match ($validated['response']) {
            'accept' => __('Convite aceite. Já podem trocar pedidos de colaboração.'),
            'decline' => __('Convite recusado.'),
            default => __('Convite recusado e pessoa bloqueada.'),
        }]);

        return to_route('personal-collaboration.colleagues');
    }

    public function revoke(Request $request, string $invitation, CollaborationInvitations $invitations): RedirectResponse
    {
        $user = $this->user($request);
        $model = CollaborationInvitation::query()->where('ulid', $invitation)->where('inviter_id', $user->getKey())->firstOrFail();

        $invitations->revoke($model, $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => (string) __('Convite revogado.')]);

        return to_route('personal-collaboration.colleagues');
    }

    public function end(Request $request, string $relationship, CollaborationRelationships $relationships): RedirectResponse
    {
        $user = $this->user($request);
        $model = $this->relationshipOf($user, $relationship);

        $relationships->end($model, $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => (string) __('Relação de colaboração terminada. Os pedidos ficam como história.')]);

        return to_route('personal-collaboration.colleagues');
    }

    public function block(Request $request, string $relationship, CollaborationRelationships $relationships): RedirectResponse
    {
        $user = $this->user($request);
        $model = $this->relationshipOf($user, $relationship);

        $relationships->block($user, $model->otherId($user));

        Inertia::flash('toast', ['type' => 'success', 'message' => (string) __('Pessoa bloqueada. A relação terminou e os convites dela deixam de lhe aparecer.')]);

        return to_route('personal-collaboration.colleagues');
    }

    public function unblock(Request $request, string $block, CollaborationRelationships $relationships): RedirectResponse
    {
        $user = $this->user($request);
        $model = CollaborationBlock::query()->where('ulid', $block)->where('blocker_id', $user->getKey())->firstOrFail();

        $relationships->unblock($model, $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => (string) __('Bloqueio retirado.')]);

        return to_route('personal-collaboration.colleagues');
    }

    public function settings(Request $request): RedirectResponse
    {
        $user = $this->user($request);

        $validated = $request->validate([
            'email_notices' => ['required', 'boolean'],
            'accepts_invitations' => ['required', 'boolean'],
        ]);

        PersonalCollaborationSetting::query()->updateOrCreate(['user_id' => $user->getKey()], [
            'email_notices' => (bool) $validated['email_notices'],
            'accepts_invitations' => (bool) $validated['accepts_invitations'],
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => (string) __('Preferências guardadas.')]);

        return to_route('personal-collaboration.colleagues');
    }

    // ------------------------------------------------------------ pedidos diretos

    public function create(Request $request): Response
    {
        $user = $this->user($request);
        $this->ensureMayInitiate($user);

        $relationships = $this->collaboration->activeRelationships($user)
            ->reject(fn (CollaborationRelationship $relationship): bool => $relationship->other($user)->anonymized_at !== null);

        return Inertia::render('collaboration/DirectRequestForm', [
            'relationships' => $relationships->map(fn (CollaborationRelationship $relationship): array => $this->relationshipRow($relationship, $user))->values()->all(),
            'selected' => (string) $request->query('colega', ''),
            'kinds' => CollaborationRequestKind::options(),
            'today' => CarbonImmutable::now('Europe/Lisbon')->toDateString(),
            'studentLabelMax' => DirectCollaborationRequests::STUDENT_LABEL_MAX,
            'studentProposals' => $this->studentProposals($user),
            'institution' => $this->institutionContext(),
            'dataNotice' => PersonalCollaboration::DATA_NOTICE,
        ]);
    }

    public function store(Request $request, DirectCollaborationRequests $requests): RedirectResponse
    {
        $user = $this->user($request);
        $this->ensureMayInitiate($user);

        $relationship = $this->relationshipOf($user, (string) $request->input('relationship'), activeOnly: true);

        $validated = $request->validate([
            'kind' => ['required', 'string', Rule::in(CollaborationRequestKind::currentValues())],
            'kind_other' => ['nullable', 'required_if:kind,'.CollaborationRequestKind::Other->value, 'string', 'max:120'],
            'student_label' => ['nullable', 'string', 'max:'.DirectCollaborationRequests::STUDENT_LABEL_MAX],
            'purpose' => ['required', 'string', 'max:2000'],
            'observations' => ['nullable', 'string', 'max:2000'],
            'strategies_tried' => ['nullable', 'string', 'max:2000'],
            'due_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.CarbonImmutable::now('Europe/Lisbon')->toDateString()],
            ...CollaborationMoment::rules(CarbonImmutable::now('Europe/Lisbon')->toDateString()),
        ], [
            'kind_other.required_if' => __('Especifique o tipo de pedido.'),
            ...CollaborationMoment::messages(),
            'purpose.required' => __('Escreva a finalidade do pedido.'),
            'due_on.after_or_equal' => __('O prazo não pode ser anterior a hoje.'),
        ]);

        $created = $requests->create($user, $relationship, [
            'kind' => (string) $validated['kind'],
            'kind_other' => CollaborationRequestKind::specification((string) $validated['kind'], $validated['kind_other'] ?? null),
            'student_label' => $validated['student_label'] ?? null,
            'purpose' => (string) $validated['purpose'],
            'observations' => $validated['observations'] ?? null,
            'strategies_tried' => $validated['strategies_tried'] ?? null,
            'due_on' => $validated['due_on'] ?? null,
            'moment' => CollaborationMoment::from($validated),
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => (string) __('Pedido enviado.')]);

        return to_route('personal-collaboration.requests.show', $created->ulid);
    }

    public function show(Request $request, string $directRequest): Response
    {
        $user = $this->user($request);
        $model = $this->requestOf($user, $directRequest);

        return Inertia::render('collaboration/Request', [
            'request' => $this->reader->one($model, $user),
            'area' => ['organization' => false],
            'personal' => [
                'dataNotice' => PersonalCollaboration::DATA_NOTICE,
                'reportEndpoint' => route('personal-collaboration.requests.report', $model->ulid, false),
            ],
        ]);
    }

    public function transition(Request $request, string $directRequest, DirectCollaborationRequests $requests): RedirectResponse
    {
        $user = $this->user($request);
        $model = $this->requestOf($user, $directRequest);

        $validated = $request->validate([
            'action' => ['required', Rule::in(DirectCollaborationAccess::ACTIONS)],
            'note' => ['nullable', 'string', 'max:2000'],
            'due_on' => ['nullable', 'date_format:Y-m-d'],
            'student_label' => ['nullable', 'string', 'max:'.DirectCollaborationRequests::STUDENT_LABEL_MAX],
            'completed_on' => ['nullable', 'date_format:Y-m-d'],
            ...CollaborationMoment::rules(null),
        ], CollaborationMoment::messages());

        if (! $this->access->may($user, $model, $validated['action'])) {
            abort(403, __('Este pedido não permite essa ação agora.'));
        }

        $requests->apply(
            $model,
            $user,
            $validated['action'],
            $validated['note'] ?? null,
            dueOn: isset($validated['due_on']) ? CarbonImmutable::createFromFormat('!Y-m-d', $validated['due_on']) ?: null : null,
            studentLabel: $validated['student_label'] ?? null,
            completedOn: isset($validated['completed_on']) ? CarbonImmutable::createFromFormat('!Y-m-d', $validated['completed_on']) ?: null : null,
            moment: CollaborationMoment::from($validated),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => (string) __('Pedido atualizado.')]);

        return to_route('personal-collaboration.requests.show', $model->ulid);
    }

    // ------------------------------------------------------------ denúncia

    /**
     * Denunciar um convite RECEBIDO (dirigido ao endereço desta conta, ou que ela aceitou). Abre um
     * pedido de suporte com metadados opacos (ReportCollaborationAbuse). 404 a quem não o recebeu.
     */
    public function reportInvitation(Request $request, string $invitation, ReportCollaborationAbuse $reports): RedirectResponse
    {
        $user = $this->user($request);
        $this->refuseDuringImpersonation($request);

        /** @var CollaborationInvitation|null $model */
        $model = CollaborationInvitation::query()->where('ulid', $invitation)
            ->where('inviter_id', '!=', $user->getKey())
            ->where(fn (Builder $query) => $query
                ->where('invitee_id', $user->getKey())
                ->orWhere(fn (Builder $byAddress) => $byAddress
                    ->where('channel', CollaborationInvitationChannel::Email->value)
                    ->whereIn('email_hash', [PersonalCollaboration::emailHash((string) $user->email), PersonalCollaboration::personHash($user)])))
            ->first();

        if ($model === null) {
            abort(404);
        }

        return $this->reported($reports->report($user, $model, $this->reportNote($request)));
    }

    /** Denunciar um pedido direto de que é parte. 404 a quem não é parte. */
    public function reportRequest(Request $request, string $directRequest, ReportCollaborationAbuse $reports): RedirectResponse
    {
        $user = $this->user($request);
        $this->refuseDuringImpersonation($request);
        $model = $this->requestOf($user, $directRequest);

        return $this->reported($reports->report($user, $model, $this->reportNote($request)));
    }

    private function reportNote(Request $request): ?string
    {
        $validated = $request->validate(['note' => ['nullable', 'string', 'max:'.ReportCollaborationAbuse::NOTE_MAX]]);

        return $validated['note'] ?? null;
    }

    private function reported(SupportRequest $support): RedirectResponse
    {
        Inertia::flash('supportAcknowledgement', [
            'reference' => $support->reference,
            'emailDelivered' => $support->acknowledgementWasDelivered(),
        ]);

        return to_route('support.show', $support);
    }

    // ------------------------------------------------------------ internos

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    private function ensureMayInitiate(User $user): void
    {
        if (! $this->collaboration->mayInitiate($user)) {
            abort(403, $user->hasVerifiedEmail()
                ? __('O plano da sua conta pessoal permite receber e responder a pedidos, mas não convidar nem iniciar pedidos diretos.')
                : __('Confirme o seu endereço de email para convidar ou aceitar convites.'));
        }
    }

    private function ensureMayAccept(User $user): void
    {
        if (! $this->collaboration->mayAccept($user)) {
            abort(403, __('Confirme o seu endereço de email para aceitar convites.'));
        }
    }

    private function relationshipOf(User $user, string $ulid, bool $activeOnly = true): CollaborationRelationship
    {
        /** @var CollaborationRelationship|null $relationship */
        $relationship = CollaborationRelationship::query()->where('ulid', $ulid)->of($user)
            ->when($activeOnly, fn (Builder $query) => $query->whereNull('ended_at'))
            ->with(['userOne:id,name,anonymized_at', 'userTwo:id,name,anonymized_at'])
            ->first();

        if ($relationship === null) {
            abort(404);
        }

        return $relationship;
    }

    private function requestOf(User $user, string $ulid): DirectCollaborationRequest
    {
        /** @var DirectCollaborationRequest|null $request */
        $request = DirectCollaborationRequest::query()->where('ulid', $ulid)->first();

        if ($request === null || ! $this->access->mayView($user, $request)) {
            abort(404);
        }

        return $request;
    }

    /**
     * @return array<string, mixed>
     */
    private function relationshipRow(CollaborationRelationship $relationship, User $user): array
    {
        $other = $relationship->other($user);

        return [
            'ulid' => $relationship->ulid,
            'name' => $other->name,
            'since' => $relationship->started_at->timezone('Europe/Lisbon')->toDateString(),
            'closed_account' => $other->anonymized_at !== null,
            // Preferência institucional: as instituições de que AS DUAS pessoas são membros.
            'shared_institutions' => $this->collaboration->sharedInstitutions($user, $other)
                ->map(fn (Organization $organization): array => ['ulid' => $organization->ulid, 'name' => $organization->name])
                ->values()->all(),
        ];
    }

    /**
     * Quando a pessoa está a trabalhar numa instituição, a página di-lo e propõe o mecanismo
     * institucional (secção 2 do desenho).
     *
     * @return array{name: string}|null
     */
    private function institutionContext(): ?array
    {
        if (! $this->currentOrganization->isResolved()) {
            return null;
        }

        $organization = $this->currentOrganization->get();

        return $organization->isPersonal() ? null : ['name' => $organization->name];
    }

    /**
     * A IDENTIFICAÇÃO MÍNIMA que a aplicação PROPÕE para cada aluno das turmas da conta pessoal
     * de quem pede (só a trabalhar nela): as iniciais (ou o pseudónimo) e a turma. É só uma
     * proposta: o texto é de quem pede, que o altera, reduz ou retira antes de enviar. Nenhum
     * identificador de aluno vai para o pedido.
     *
     * @return list<array{label: string, proposal: string}>
     */
    private function studentProposals(User $user): array
    {
        if (! $this->currentOrganization->isResolved() || ! $this->currentOrganization->get()->isPersonal()) {
            return [];
        }

        $classes = SchoolClass::query()
            ->inSchool()
            ->whereNull('archived_at')
            ->whereHas('teachers', fn (Builder $teachers) => $teachers->whereKey($user->getKey())->where('class_teachers.role', '!=', 'observer'))
            ->with(['enrollments' => fn ($query) => $query->where('status', EnrollmentStatus::Active)->inClassOrder()->with('student.identity')])
            ->orderBy('label')
            ->get();

        $proposals = [];

        foreach ($classes as $class) {
            foreach ($class->enrollments as $enrollment) {
                $student = $enrollment->student;
                $name = $student->identity?->display_name;
                $short = $name !== null && trim($name) !== '' ? self::initials($name) : $student->pseudonym_code;

                $proposals[] = [
                    'label' => $student->identificationLabel().' · '.$class->label,
                    'proposal' => trim($short.' · '.$class->label),
                ];
            }
        }

        return $proposals;
    }

    /** «Ana Beatriz Costa» → «A. B. C.» */
    public static function initials(string $name): string
    {
        $parts = preg_split('/\s+/u', trim($name)) ?: [];

        return implode(' ', array_map(fn (string $part): string => Str::upper(mb_substr($part, 0, 1)).'.', array_filter($parts, fn (string $part): bool => $part !== '')));
    }
}
