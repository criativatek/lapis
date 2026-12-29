<?php

namespace App\Http\Controllers;

use App\Actions\Accompaniments\Requests\CreateCollaborationRequest;
use App\Actions\Accompaniments\Requests\TransitionCollaborationRequest;
use App\Actions\Collaboration\DirectCollaborationRequests;
use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Models\Accompaniment;
use App\Models\AccompanimentResponsibility;
use App\Models\CollaborationRecipientType;
use App\Models\CollaborationRelationship;
use App\Models\CollaborationRequest;
use App\Models\CollaborationRequestKind;
use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\Instrument;
use App\Models\InstrumentStatus;
use App\Models\Intervention;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\TimetableActivitySession;
use App\Models\User;
use App\Services\Accompaniment\CollaborationMomentSchedule;
use App\Services\Accompaniment\CollaborationRequestReader;
use App\Services\Collaboration\DirectCollaborationReader;
use App\Services\Interventions\AssessmentAdaptations;
use App\Support\Accompaniment\CollaborationMoment;
use App\Support\Accompaniment\CollaborationRequestAccess;
use App\Support\Collaboration\PersonalCollaboration;
use App\Support\Entitlements\Entitlements;
use App\Support\Privacy\MeasureDisclosure;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «Colaboração» (E14; docs/domain-model.md §10.23) — desde a 0.242.0 uma entrada própria,
 * atrás da capacidade `collaboration`, e já não dentro da área «Educação Especial e
 * Inclusão» (que continua a mostrá-la no seu separador «Pedidos»). O contexto «turma» de um
 * pedido não exige a área; o contexto «acompanhamento» e os pedidos dirigidos a quem
 * acompanha o aluno continuam a exigi-la. Iniciar pedidos numa instituição exige
 * `collaboration_initiate`; numa conta pessoal o pedido é externo e basta `collaboration`.
 *
 * DESDE A 0.260.0, NUMA CONTA PESSOAL o mesmo formulário pode dirigir o pedido a um COLEGA NO
 * LAPISPRO (colaboração direta entre contas, com a chave ligada e `collaboration_initiate` na
 * conta pessoal): `store` cria então o pedido direto (DirectCollaborationRequests) com a ligação
 * local ao aluno, à medida e ao elemento — nada de novo nos pedidos internos.
 *
 * Os
 * pedidos de colaboração RECEBIDOS e ENVIADOS, a criação a partir da ficha do aluno, da
 * «Evolução do aluno», de uma medida ou do aviso de adaptações de um elemento de avaliação,
 * e as transições (sem conversa livre).
 *
 * AUTORIZAÇÃO NO SERVIDOR, ANTES DA VALIDAÇÃO: quem não alcança o aluno (ou não é parte do
 * pedido) recebe 404 — nunca um 422 que confirme que existe. Um pedido não dá acesso novo
 * ao aluno (CollaborationRequestAccess, StudentReadingTable::COLLABORATION_*).
 *
 * O TÍTULO DAS PÁGINAS É GENÉRICO: nem o nome do aluno nem o texto do pedido vão para o
 * título. Nada daqui entra em emails, notificações (a navegação mostra só uma contagem),
 * pesquisa global, auditoria (só ids e códigos) ou IA.
 */
class CollaborationRequestController extends Controller
{
    use RefusesDuringImpersonation;

    public function __construct(
        protected CollaborationRequestAccess $access,
        protected CollaborationRequestReader $reader,
        protected CurrentOrganization $currentOrganization,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->user($request);
        $personal = $this->currentOrganization->get()->isPersonal();

        // Colaboração direta entre contas pessoais (desligada por chave): numa conta pessoal, a
        // lista passa a ter «Recebidos» e «Enviados», com os pedidos diretos ao lado dos
        // externos. Desligada — ou numa instituição, onde se prefere o mecanismo institucional
        // —, a página fica exatamente como era.
        $collaboration = app(PersonalCollaboration::class);
        $direct = $personal && $collaboration->participates($user);

        $tab = ($personal && ! $direct) || $request->query('separador') === 'enviados' ? 'sent' : 'received';

        $requests = $tab === 'sent' ? $this->reader->sent($user) : ($personal ? [] : $this->reader->received($user));

        if ($direct) {
            $reader = app(DirectCollaborationReader::class);
            $requests = self::merged($requests, $tab === 'sent' ? $reader->sent($user) : $reader->received($user));
        }

        return Inertia::render('collaboration/Requests', [
            'tab' => $tab,
            'personal' => $personal,
            'requests' => $requests,
            'awaiting' => $this->access->awaitingCount($user) + ($direct ? $collaboration->awaitingCount($user) : 0),
            // «Novo pedido» só para quem pode criar pedidos nesta organização (o servidor
            // volta a decidir em cada rota de criação).
            'canCreate' => $this->access->mayCreateRequests(),
            'area' => $this->area($user),
            ...($direct ? ['direct' => ['canInitiate' => $collaboration->mayInitiate($user)]] : []),
        ]);
    }

    /**
     * Junta as duas listas: os pedidos com o prazo a chegar ou ultrapassado sobem ao topo (o mais
     * antigo primeiro); os restantes ficam por ordem de criação, os mais recentes primeiro.
     *
     * @param  list<array<string, mixed>>  $one
     * @param  list<array<string, mixed>>  $two
     * @return list<array<string, mixed>>
     */
    private static function merged(array $one, array $two): array
    {
        $all = [...$one, ...$two];

        usort($all, function (array $a, array $b): int {
            $dueA = $a['deadline'] === null ? '9999-99-99' : (string) $a['due_on'];
            $dueB = $b['deadline'] === null ? '9999-99-99' : (string) $b['due_on'];

            return [$dueA, $b['created_on']] <=> [$dueB, $a['created_on']];
        });

        return $all;
    }

    /**
     * Os endereços antigos (`/acompanhamento/pedidos…`, 0.238.0–0.241.0) reencaminham para
     * o equivalente em `/colaboracao`, com a mesma query. Um pedido que não seja de leitura
     * segue com 307, que mantém o método e o corpo. Nada se decide aqui: a rota de destino
     * tem a sua capacidade e as suas regras.
     */
    public function legacy(Request $request): RedirectResponse
    {
        $path = (string) preg_replace('#^acompanhamento/#', 'colaboracao/', $request->path());
        $query = $request->getQueryString();

        return redirect('/'.$path.($query === null ? '' : '?'.$query), $request->isMethodSafe() ? 302 : 307);
    }

    /**
     * «Novo pedido» sem aluno escolhido: os alunos a que o utilizador JÁ chega como quem pode
     * pedir — das turmas que leciona sem ser observador (inscrição ativa) e dos que acompanha
     * hoje. Nenhum aluno novo: é a mesma lista que estas pessoas já leem.
     */
    public function pick(Request $request): Response
    {
        $this->ensureMayCreate();

        $user = $this->user($request);

        $classes = SchoolClass::query()
            ->inSchool()
            ->whereNull('archived_at')
            ->whereHas('teachers', fn (Builder $teachers) => $teachers->whereKey($user->getKey())->where('class_teachers.role', '!=', 'observer'))
            ->with(['subject:id,name', 'enrollments' => fn ($query) => $query->where('status', EnrollmentStatus::Active)->inClassOrder()->with('student.identity')])
            ->orderBy('label')
            ->get();

        // Os alunos que acompanha só entram com a área «Educação Especial e Inclusão»: o
        // contexto «acompanhamento» continua a exigi-la.
        $accompanied = $this->access->areaGranted()
            ? Accompaniment::query()->current()->forProfessional($user)->with('student.identity')->orderBy('id')->get()
            : new \Illuminate\Database\Eloquent\Collection;

        return Inertia::render('collaboration/RequestPick', [
            'groups' => [
                ...($accompanied->isEmpty() ? [] : [[
                    'label' => (string) __('Alunos que acompanho'),
                    'students' => $accompanied->unique('student_id')->map(fn (Accompaniment $accompaniment): array => [
                        'ulid' => $accompaniment->student->ulid,
                        'identification' => $accompaniment->student->identificationLabel(),
                        'href' => route('collaboration.requests.create', ['student' => $accompaniment->student->ulid, 'acompanhamento' => $accompaniment->ulid]),
                    ])->values()->all(),
                ]]),
                ...$classes->filter(fn (SchoolClass $class): bool => $class->enrollments->isNotEmpty())->map(fn (SchoolClass $class): array => [
                    'label' => trim($class->label.' · '.($class->subject->name ?? ''), ' ·'),
                    'students' => $class->enrollments->map(fn (Enrollment $enrollment): array => [
                        'ulid' => $enrollment->student->ulid,
                        'identification' => $enrollment->student->identificationLabel(),
                        'href' => route('collaboration.requests.create', ['student' => $enrollment->student->ulid, 'turma' => $class->ulid]),
                    ])->values()->all(),
                ])->values()->all(),
            ],
            'area' => $this->area($user),
        ]);
    }

    public function create(Request $request, Student $student): Response
    {
        $this->ensureMayCreate();

        $user = $this->user($request);
        $classes = $this->access->contextClasses($user, $student);
        $accompaniments = $this->access->contextAccompaniments($user, $student);

        abort_if($classes->isEmpty() && $accompaniments->isEmpty(), 404);

        $student->loadMissing('identity');
        $organization = $this->currentOrganization->get();
        $contexts = $this->contexts($classes, $accompaniments);
        $values = array_column($contexts, 'value');

        $wanted = match (true) {
            is_string($request->query('turma')) => 'class:'.$request->query('turma'),
            is_string($request->query('acompanhamento')) => 'accompaniment:'.$request->query('acompanhamento'),
            default => null,
        };

        $measure = $this->measureFor($request->query('medida'), $student, $user, $classes, $accompaniments);

        if ($measure !== null && $measure->class_id === null && $accompaniments->isNotEmpty()) {
            $wanted = 'accompaniment:'.$accompaniments->first()->ulid;
        }

        // O elemento de avaliação de onde o pedido parte (`elemento`): só o da turma pedida
        // em `turma`, que quem pede leciona. Qualquer outro é ignorado, como uma medida alheia.
        $instrument = is_string($request->query('turma'))
            ? $this->instrumentFor($request->query('elemento'), $user, $classes->where('ulid', $request->query('turma'))->values())
            : null;
        $today = $organization->today();
        // O momento proposto (E14-3) é o dia do elemento, quando ainda não passou, com as horas
        // da aula dessa turma nesse dia, se houver (o horário de quem pede, que a leciona).
        $momentOn = $instrument !== null && $instrument->applied_on->toDateString() >= $today->toDateString()
            ? $instrument->applied_on->toDateString()
            : null;
        $momentTime = $momentOn === null ? null : app(CollaborationMomentSchedule::class)->classTimeOn($instrument->schoolClass, $momentOn);

        return Inertia::render('collaboration/RequestForm', [
            'student' => ['ulid' => $student->ulid, 'identification' => $student->identificationLabel()],
            'personal' => $organization->isPersonal(),
            'contexts' => $contexts,
            'defaults' => [
                'context' => in_array($wanted, $values, true) ? $wanted : ($values[0] ?? null),
                'kind' => match (true) {
                    $instrument !== null => CollaborationRequestKind::AssessmentAdaptations->value,
                    $measure === null => null,
                    // Sem correspondência inventada: só a adaptação à avaliação sugere um tipo.
                    default => $measure->evaluation_adaptation_code !== null ? CollaborationRequestKind::AssessmentAdaptations->value : null,
                },
                'purpose' => match (true) {
                    $instrument !== null => $this->instrumentPurpose($instrument, $student),
                    $measure === null => '',
                    // Uma medida reservada não se nomeia no texto do pedido, que outros leem.
                    $this->measureMayBeNamed($measure) => (string) __('A propósito da medida «:measure»: ', ['measure' => $measure->displayTitle()]),
                    default => (string) __('A propósito de uma medida: '),
                },
                'intervention_ulid' => $instrument === null ? $measure?->ulid : null,
                'instrument_ulid' => $instrument?->ulid,
                // O prazo proposto é a data do elemento, quando ainda não passou (dia da organização).
                'due_on' => $instrument !== null && $instrument->applied_on->toDateString() >= $today->toDateString()
                    ? $instrument->applied_on->toDateString()
                    : null,
                'moment_on' => $momentOn,
                'moment_starts_at' => $momentTime['starts_at'] ?? null,
                'moment_ends_at' => $momentTime['ends_at'] ?? null,
            ],
            // O elemento de onde o pedido parte: só o título e a data, para quem pede se orientar.
            'instrument' => $instrument === null ? null : [
                'title' => $instrument->title,
                'applied_on' => $instrument->applied_on->toDateString(),
            ],
            'kinds' => CollaborationRequestKind::options(),
            'responsibilities' => AccompanimentResponsibility::options(),
            // Quem acompanha hoje o aluno (o que quem pede já lê: OTHER_ASSIGNMENTS) — para
            // saber a quem chega um pedido à «responsabilidade competente».
            'holders' => $organization->isPersonal() ? [] : $this->access->holders($student, null, $user)
                ->map(fn (Accompaniment $accompaniment): array => [
                    'name' => $accompaniment->professional->name,
                    'responsibilities' => $accompaniment->responsibilityValues(),
                    'responsibility_label' => $accompaniment->responsibilitiesLabel(),
                ])->values()->all(),
            'members' => $organization->isPersonal() ? [] : $organization->members()
                ->where('users.id', '!=', $user->getKey())
                ->orderBy('name')
                ->get(['users.id', 'users.name'])
                ->map(fn (User $member): array => ['id' => (int) $member->getKey(), 'name' => $member->name])
                ->values()->all(),
            'today' => $today->toDateString(),
            'area' => $this->area($user),
            // O destinatário «Colega no Lapispro» (0.260.0): só numa conta pessoal, com a chave
            // ligada e a capacidade de iniciar (`collaboration_initiate`, na conta pessoal).
            // AUSENTE — e o formulário fica exatamente como era — em qualquer outro caso.
            ...$this->colleagueOption($user, $student, $classes, $wanted),
        ]);
    }

    public function store(Request $request, Student $student, CreateCollaborationRequest $create): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        $this->ensureMayCreate();

        $user = $this->user($request);
        $classes = $this->access->contextClasses($user, $student);
        $accompaniments = $this->access->contextAccompaniments($user, $student);

        abort_if($classes->isEmpty() && $accompaniments->isEmpty(), 404);

        $organization = $this->currentOrganization->get();
        $colleague = $this->mayAskColleague($user);

        $validated = $request->validate([
            'context' => ['required', 'string', 'max:40'],
            'kind' => ['required', 'string', Rule::in(CollaborationRequestKind::currentValues())],
            'kind_other' => ['nullable', 'required_if:kind,'.CollaborationRequestKind::Other->value, 'string', 'max:120'],
            'purpose' => ['required', 'string', 'max:2000'],
            'observations' => ['nullable', 'string', 'max:2000'],
            'strategies_tried' => ['nullable', 'string', 'max:2000'],
            'recipient_type' => ['required', Rule::in($organization->isPersonal() ? ($colleague ? ['external', 'colleague'] : ['external']) : ['member', 'accompaniers'])],
            'relationship' => ['nullable', 'required_if:recipient_type,colleague', 'string', 'max:26'],
            'student_label' => ['nullable', 'string', 'max:'.DirectCollaborationRequests::STUDENT_LABEL_MAX],
            'recipient_id' => ['nullable', 'required_if:recipient_type,member', 'integer'],
            'recipient_responsibility' => ['nullable', Rule::enum(AccompanimentResponsibility::class)],
            'external_recipient' => ['nullable', 'required_if:recipient_type,external', 'string', 'max:200'],
            'due_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.$organization->today()->toDateString()],
            ...CollaborationMoment::rules($organization->today()->toDateString()),
            'intervention_ulid' => ['nullable', 'string', 'max:26'],
            'instrument_ulid' => ['nullable', 'string', 'max:26'],
        ], [
            'recipient_type.in' => $organization->isPersonal()
                ? __('Numa conta pessoal o pedido prepara-se para alguém de fora: a aplicação não o envia.')
                : __('Escolha um membro da organização ou quem acompanha o aluno.'),
            'kind_other.required_if' => __('Especifique o tipo de pedido.'),
            'due_on.after_or_equal' => __('O prazo não pode ser anterior a hoje.'),
            ...CollaborationMoment::messages(),
        ]);

        $context = $this->resolveContext((string) $validated['context'], $classes, $accompaniments);
        $colleagueRelationship = null;

        if ($validated['recipient_type'] === 'colleague') {
            // Só uma relação EM VIGOR de quem pede; qualquer outra responde como inexistente.
            $colleagueRelationship = app(PersonalCollaboration::class)->activeRelationships($user)
                ->first(fn (CollaborationRelationship $relationship): bool => $relationship->ulid === (string) $validated['relationship']
                    && $relationship->other($user)->anonymized_at === null);

            if ($colleagueRelationship === null) {
                throw ValidationException::withMessages(['relationship' => __('Escolha um colega com quem colabora.')]);
            }

            // «Hoje» de um pedido direto é o dia de Lisboa: o envelope não pertence a nenhuma organização.
            $lisbon = CarbonImmutable::now('Europe/Lisbon')->toDateString();

            if (($validated['due_on'] ?? null) !== null && $validated['due_on'] < $lisbon) {
                throw ValidationException::withMessages(['due_on' => __('O prazo não pode ser anterior a hoje.')]);
            }

            if (($validated['moment_on'] ?? null) !== null && $validated['moment_on'] < $lisbon) {
                throw ValidationException::withMessages(['moment_on' => __('O momento não pode ser anterior a hoje.')]);
            }
        }

        $type = $colleagueRelationship === null ? CollaborationRecipientType::from((string) $validated['recipient_type']) : null;
        $recipient = null;
        $responsibility = null;

        if ($type === CollaborationRecipientType::Member) {
            $recipient = $organization->members()->where('users.id', (int) $validated['recipient_id'])->first();

            if ($recipient === null || (int) $recipient->getKey() === (int) $user->getKey()) {
                throw ValidationException::withMessages(['recipient_id' => __('O destinatário indicado não existe.')]);
            }
        }

        if ($type === CollaborationRecipientType::Accompaniers) {
            $responsibility = isset($validated['recipient_responsibility']) ? AccompanimentResponsibility::from((string) $validated['recipient_responsibility']) : null;

            if ($this->access->holders($student, $responsibility?->value, $user)->isEmpty()) {
                throw ValidationException::withMessages(['recipient_responsibility' => __('Ninguém (além de si) acompanha hoje este aluno com essa responsabilidade. Escolha outra, ou um membro da organização.')]);
            }
        }

        $measure = null;

        if (isset($validated['intervention_ulid'])) {
            $measure = $this->measureFor($validated['intervention_ulid'], $student, $user, $classes, $accompaniments);

            if ($measure === null) {
                throw ValidationException::withMessages(['intervention_ulid' => __('A medida indicada não existe.')]);
            }
        }

        $instrument = null;

        if (isset($validated['instrument_ulid'])) {
            // O elemento tem de ser DA TURMA que é o contexto do pedido (e essa turma já é uma
            // das que quem pede leciona sem ser observador, com o aluno inscrito e ativo).
            $instrument = $context instanceof SchoolClass
                ? $this->instrumentFor($validated['instrument_ulid'], $user, $classes->where('id', $context->getKey())->values())
                : null;

            if ($instrument === null) {
                throw ValidationException::withMessages(['instrument_ulid' => __('O elemento de avaliação indicado não existe.')]);
            }
        }

        if ($colleagueRelationship !== null) {
            // O PEDIDO DIRETO, composto a partir deste contexto: o envelope leva só o que quem
            // pede reviu (a identificação mínima, editável e retirável, e os textos); a ligação ao
            // aluno, à medida e ao elemento fica na organização de quem pede.
            $direct = app(DirectCollaborationRequests::class)->create($user, $colleagueRelationship, [
                'kind' => (string) $validated['kind'],
                'kind_other' => CollaborationRequestKind::specification((string) $validated['kind'], $validated['kind_other'] ?? null),
                'student_label' => $validated['student_label'] ?? null,
                'purpose' => trim((string) $validated['purpose']),
                'observations' => $this->text($validated['observations'] ?? null),
                'strategies_tried' => $this->text($validated['strategies_tried'] ?? null),
                'due_on' => $validated['due_on'] ?? null,
                'moment' => CollaborationMoment::from($validated),
            ], ['student' => $student, 'intervention' => $measure, 'instrument' => $instrument]);

            Inertia::flash('toast', ['type' => 'success', 'message' => 'Pedido enviado.']);

            return redirect()->route('personal-collaboration.requests.show', $direct->ulid);
        }

        /** @var CollaborationRecipientType $type */
        $created = $create->create($student, $context, $user, [
            'kind' => CollaborationRequestKind::from((string) $validated['kind']),
            'kind_other' => CollaborationRequestKind::specification((string) $validated['kind'], $validated['kind_other'] ?? null),
            'purpose' => trim((string) $validated['purpose']),
            'observations' => $this->text($validated['observations'] ?? null),
            'strategies_tried' => $this->text($validated['strategies_tried'] ?? null),
            'due_on' => $validated['due_on'] ?? null,
            'moment' => CollaborationMoment::from($validated),
            'recipient_type' => $type,
            'recipient' => $recipient,
            'recipient_responsibility' => $responsibility,
            'external_recipient' => $type === CollaborationRecipientType::External ? $this->text($validated['external_recipient'] ?? null) : null,
            'intervention' => $measure,
            'instrument' => $instrument,
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => $type === CollaborationRecipientType::External
            ? 'Pedido preparado. Copie ou imprima o texto e envie-o por fora; depois marque-o como enviado.'
            : 'Pedido enviado.']);

        return redirect()->route('collaboration.requests.show', $created->ulid);
    }

    public function show(Request $request, CollaborationRequest $collaborationRequest): Response
    {
        Gate::authorize('view', $collaborationRequest);

        $user = $this->user($request);

        return Inertia::render('collaboration/Request', [
            'request' => $this->reader->one($collaborationRequest, $user),
            'area' => $this->area($user),
        ]);
    }

    public function transition(Request $request, CollaborationRequest $collaborationRequest, TransitionCollaborationRequest $transition): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);

        // 404 a quem não é parte ANTES de qualquer validação.
        Gate::authorize('view', $collaborationRequest);

        $validated = $request->validate([
            'action' => ['required', Rule::in(CollaborationRequestAccess::ACTIONS)],
            'note' => ['nullable', 'string', 'max:2000'],
            'accompaniment' => ['nullable', 'string', 'max:26'],
            'due_on' => ['nullable', 'date_format:Y-m-d'],
            ...CollaborationMoment::rules(null),
            'completed_on' => ['nullable', 'date_format:Y-m-d'],
            'session' => ['nullable', 'string', 'max:26'],
        ], CollaborationMoment::messages());

        Gate::authorize('act', [$collaborationRequest, (string) $validated['action']]);

        $user = $this->user($request);
        $completedWith = null;

        if (($validated['accompaniment'] ?? null) !== null && $validated['action'] === CollaborationRequestAccess::COMPLETE) {
            $completedWith = Accompaniment::query()->where('ulid', $validated['accompaniment'])->first();

            if ($completedWith === null) {
                throw ValidationException::withMessages(['accompaniment' => __('O acompanhamento indicado não existe.')]);
            }
        }

        $dueOn = null;

        if ($validated['action'] === CollaborationRequestAccess::CHANGE_DUE && ($validated['due_on'] ?? null) !== null) {
            $dueOn = CarbonImmutable::createFromFormat('!Y-m-d', (string) $validated['due_on']);

            // Não anterior a hoje — o dia da organização (a ação volta a conferi-lo com a linha bloqueada).
            if ($dueOn === null || $dueOn->toDateString() < $this->currentOrganization->get()->today()->toDateString()) {
                throw ValidationException::withMessages(['due_on' => __('O prazo não pode ser anterior a hoje.')]);
            }
        }

        $completing = in_array($validated['action'], [CollaborationRequestAccess::COMPLETE, CollaborationRequestAccess::MARK_COMPLETED], true);
        $completedOn = null;
        $session = null;

        if ($completing && ($validated['completed_on'] ?? null) !== null) {
            $completedOn = CarbonImmutable::createFromFormat('!Y-m-d', (string) $validated['completed_on']);

            // Não futura — o dia da organização (a ação volta a conferi-lo com a linha bloqueada).
            if ($completedOn === null || $completedOn->toDateString() > $this->currentOrganization->get()->today()->toDateString()) {
                throw ValidationException::withMessages(['completed_on' => __('A data em que a intervenção ocorreu não pode ser futura.')]);
            }
        }

        if ($completing && ($validated['session'] ?? null) !== null) {
            // Só se encontra uma sessão DO PRÓPRIO: qualquer outra responde como inexistente.
            $session = TimetableActivitySession::query()->where('ulid', $validated['session'])->where('user_id', $user->getKey())->first();

            if ($session === null) {
                throw ValidationException::withMessages(['session' => __('A sessão de apoio indicada não existe.')]);
            }
        }

        $transition->apply(
            $collaborationRequest,
            $user,
            (string) $validated['action'],
            $validated['note'] ?? null,
            $completedWith,
            $dueOn,
            moment: $validated['action'] === CollaborationRequestAccess::CHANGE_MOMENT ? CollaborationMoment::from($validated) : null,
            completedOn: $completedOn,
            completedSession: $session,
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => match ($validated['action']) {
            CollaborationRequestAccess::FOLLOW_UP => 'Nota de seguimento registada.',
            CollaborationRequestAccess::WITHDRAW => 'Pedido retirado.',
            CollaborationRequestAccess::CANCEL_COMMITMENT => 'Compromisso cancelado. Quem pediu vê o motivo no pedido.',
            CollaborationRequestAccess::CHANGE_DUE => $dueOn === null ? 'Prazo retirado.' : 'Prazo alterado.',
            CollaborationRequestAccess::CHANGE_MOMENT => ($validated['moment_on'] ?? null) === null ? 'Momento retirado.' : 'Momento alterado.',
            default => 'Pedido atualizado.',
        }]);

        return redirect()->route('collaboration.requests.show', $collaborationRequest->ulid);
    }

    /**
     * @param  Collection<int, SchoolClass>  $classes
     * @param  Collection<int, Accompaniment>  $accompaniments
     * @return list<array{value: string, label: string}>
     */
    private function contexts($classes, $accompaniments): array
    {
        return [
            ...$accompaniments->map(fn (Accompaniment $accompaniment): array => [
                'value' => 'accompaniment:'.$accompaniment->ulid,
                'label' => (string) __('O meu acompanhamento — :responsibility', ['responsibility' => $accompaniment->responsibilitiesLabel()]),
            ])->values()->all(),
            ...$classes->map(fn (SchoolClass $class): array => [
                'value' => 'class:'.$class->ulid,
                'label' => (string) __('Turma :class', ['class' => trim($class->label.' · '.($class->subject->name ?? ''), ' ·')]),
            ])->values()->all(),
        ];
    }

    /**
     * @param  Collection<int, SchoolClass>  $classes
     * @param  Collection<int, Accompaniment>  $accompaniments
     */
    private function resolveContext(string $value, $classes, $accompaniments): SchoolClass|Accompaniment
    {
        [$kind, $ulid] = array_pad(explode(':', $value, 2), 2, '');

        $found = match ($kind) {
            'class' => $classes->firstWhere('ulid', $ulid),
            'accompaniment' => $accompaniments->firstWhere('ulid', $ulid),
            default => null,
        };

        if (! $found instanceof SchoolClass && ! $found instanceof Accompaniment) {
            throw ValidationException::withMessages(['context' => __('O contexto indicado não existe.')]);
        }

        return $found;
    }

    /**
     * A medida de onde o pedido parte (opcional): uma medida ancorada no aluno quando quem
     * pede o acompanha hoje, ou uma medida de uma turma que ele leciona (sem ser
     * observador) que chega ao aluno. Qualquer outra responde como inexistente.
     *
     * @param  Collection<int, SchoolClass>  $classes
     * @param  Collection<int, Accompaniment>  $accompaniments
     */
    /**
     * Se a designação da medida pode ir pré-escrita na finalidade do pedido. A regra é a de
     * `MeasureDisclosure::forIntervention` (a mais restritiva das partes ganha): uma medida que
     * não viajaria com rótulo nenhum também não se nomeia aqui. O docente pode sempre escrever o
     * que entender; o sistema é que não o propõe.
     */
    private function measureMayBeNamed(Intervention $measure): bool
    {
        $measure->loadMissing('supportMeasures');

        return MeasureDisclosure::forIntervention([
            'type_code' => $measure->intervention_type?->value,
            'support_measure_code' => $measure->support_measure_code?->value,
            'support_measure_level' => $measure->support_measure_level?->value,
            'evaluation_adaptation_code' => $measure->evaluation_adaptation_code?->value,
            'support_measures' => $measure->supportMeasures
                ->map(fn ($framed): array => ['code' => $framed->support_measure_code->value, 'level' => $framed->support_measure_level->value])
                ->values()->all(),
            'legal_framed' => $measure->legal_mapping_source !== null,
            'belongs_to_support_record' => $measure->accompaniment_id !== null,
        ]) !== null;
    }

    /**
     * @param  Collection<int, SchoolClass>  $classes
     * @param  Collection<int, Accompaniment>  $accompaniments
     */
    private function measureFor(mixed $ulid, Student $student, User $user, $classes, $accompaniments): ?Intervention
    {
        if (! is_string($ulid) || $ulid === '') {
            return null;
        }

        $measure = Intervention::query()->where('ulid', $ulid)->first();

        if ($measure === null) {
            return null;
        }

        if ($measure->class_id === null) {
            return (int) $measure->student_id === (int) $student->getKey() && $accompaniments->isNotEmpty() ? $measure : null;
        }

        $reachesStudent = (int) Enrollment::query()->whereKey((int) $measure->enrollment_id)->value('student_id') === (int) $student->getKey()
            || $measure->participants()->where('enrollments.student_id', $student->getKey())->exists();

        return $classes->contains('id', $measure->class_id) && $reachesStudent ? $measure : null;
    }

    /**
     * O elemento de avaliação de onde o pedido parte (opcional): um elemento NÃO anulado de
     * uma das turmas dadas (as que quem pede leciona sem ser observador, com o aluno inscrito
     * e ativo) e que ele pode ver. Qualquer outro responde como inexistente.
     *
     * @param  Collection<int, SchoolClass>  $classes
     */
    private function instrumentFor(mixed $ulid, User $user, $classes): ?Instrument
    {
        if (! is_string($ulid) || $ulid === '' || $classes->isEmpty()) {
            return null;
        }

        $instrument = Instrument::query()->where('ulid', $ulid)->first();

        if ($instrument === null || $instrument->status === InstrumentStatus::Cancelled) {
            return null;
        }

        /** @var SchoolClass|null $class */
        $class = $classes->firstWhere('id', $instrument->class_id);

        return $class !== null && Gate::forUser($user)->allows('view', $class) ? $instrument : null;
    }

    /**
     * O INÍCIO DA FINALIDADE de um pedido que parte de um elemento de avaliação:
     * determinístico, sem IA — o título e a data do elemento e as DESIGNAÇÕES das adaptações
     * individuais do aluno nessa data (a mesma leitura do aviso do elemento, e só para quem
     * lê as Estratégias e Medidas). Quem pede edita-o à vontade antes de enviar.
     */
    private function instrumentPurpose(Instrument $instrument, Student $student): string
    {
        $designations = [];

        if (app(Entitlements::class)->canRead('interventions')) {
            $rows = app(AssessmentAdaptations::class)->forClassWithEnrollments($instrument->schoolClass, $instrument->applied_on, elementDated: true)['students'];

            foreach ($rows as $row) {
                if ($row['student_id'] === (int) $student->getKey()) {
                    $designations = $row['adaptations'];
                }
            }
        }

        $base = (string) __('Articulação para aplicar adaptações à avaliação no elemento «:title», previsto para :date', [
            'title' => $instrument->title,
            'date' => $instrument->applied_on->format('d/m/Y'),
        ]);

        return $designations === [] ? $base.'. ' : $base.': '.implode('; ', $designations).'. ';
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * Pode escolher «Colega no Lapispro» neste formulário? Só a trabalhar na conta pessoal, com a
     * chave ligada e a capacidade de iniciar pedidos diretos (PersonalCollaboration::mayInitiate).
     * Numa instituição prefere-se o mecanismo institucional (secção 2 do desenho): o destinatário
     * é um membro ou quem acompanha o aluno, como sempre.
     */
    private function mayAskColleague(User $user): bool
    {
        return $this->currentOrganization->get()->isPersonal()
            && app(PersonalCollaboration::class)->mayInitiate($user);
    }

    /**
     * A opção «Colega no Lapispro» do formulário (0.260.0): as relações em vigor (o nome do colega
     * e as instituições em comum, para a preferência institucional), a identificação mínima
     * PROPOSTA para o aluno (as iniciais — ou o pseudónimo — e a turma; quem pede edita-a ou
     * retira-a) e a ligação para «Colegas», onde se convida quem ainda não colabora consigo.
     *
     * @param  Collection<int, SchoolClass>  $classes
     * @return array<string, mixed>
     */
    private function colleagueOption(User $user, Student $student, $classes, ?string $wanted): array
    {
        if (! $this->mayAskColleague($user)) {
            return [];
        }

        $collaboration = app(PersonalCollaboration::class);

        $relationships = $collaboration->activeRelationships($user)
            ->reject(fn (CollaborationRelationship $relationship): bool => $relationship->other($user)->anonymized_at !== null)
            ->map(fn (CollaborationRelationship $relationship): array => [
                'ulid' => $relationship->ulid,
                'name' => $relationship->other($user)->name,
                'shared_institutions' => $collaboration->sharedInstitutions($user, $relationship->other($user))
                    ->map(fn (Organization $organization): array => ['ulid' => $organization->ulid, 'name' => $organization->name])
                    ->values()->all(),
            ])->values()->all();

        // A turma da proposta: a do contexto pedido, ou a primeira que quem pede leciona ao aluno.
        $class = str_starts_with((string) $wanted, 'class:')
            ? $classes->firstWhere('ulid', substr((string) $wanted, 6))
            : null;
        $class ??= $classes->first();

        $name = $student->identity?->display_name;
        $short = $name !== null && trim($name) !== '' ? PersonalCollaborationController::initials($name) : (string) $student->pseudonym_code;
        $proposal = trim($short.($class === null ? '' : ' · '.$class->label), ' ·');

        return ['colleague' => [
            'relationships' => $relationships,
            'student_proposal' => mb_substr($proposal, 0, DirectCollaborationRequests::STUDENT_LABEL_MAX),
            'student_label_max' => DirectCollaborationRequests::STUDENT_LABEL_MAX,
            'colleagues_href' => route('personal-collaboration.colleagues'),
            // A frase de minimização (0.259.0), a mesma do formulário direto.
            'data_notice' => PersonalCollaboration::DATA_NOTICE,
            'today' => CarbonImmutable::now('Europe/Lisbon')->toDateString(),
        ]];
    }

    /**
     * Criar pedidos nesta organização: numa conta pessoal basta a capacidade «Colaboração»
     * (o pedido é externo, preparado e seguido à mão); numa instituição é preciso poder
     * iniciar pedidos diretos (`collaboration_initiate`). 403 com o motivo — quem aqui
     * chega já tem a entrada «Colaboração», e a recusa não revela nada sobre um aluno.
     */
    private function ensureMayCreate(): void
    {
        abort_unless(
            $this->access->mayCreateRequests(),
            403,
            (string) __('O plano desta organização permite receber e responder a pedidos de colaboração, mas não iniciar pedidos a outros profissionais.'),
        );
    }

    /**
     * O que a página precisa de saber da área «Educação Especial e Inclusão»: se a
     * organização a tem (para mostrar os seus separadores) e se quem lê gere as atribuições.
     *
     * @return array{accompaniment: bool, organization: bool}
     */
    private function area(User $user): array
    {
        $granted = $this->access->areaGranted();

        return [
            'accompaniment' => $granted,
            'organization' => $granted && Gate::forUser($user)->allows('viewOrganizationAssignments', [Accompaniment::class, $this->currentOrganization->get()]),
        ];
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
