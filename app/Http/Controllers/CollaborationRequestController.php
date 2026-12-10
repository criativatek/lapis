<?php

namespace App\Http\Controllers;

use App\Actions\Accompaniments\Requests\CreateCollaborationRequest;
use App\Actions\Accompaniments\Requests\TransitionCollaborationRequest;
use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Models\Accompaniment;
use App\Models\AccompanimentResponsibility;
use App\Models\CollaborationRecipientType;
use App\Models\CollaborationRequest;
use App\Models\CollaborationRequestKind;
use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\Intervention;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\Accompaniment\CollaborationRequestReader;
use App\Support\Accompaniment\CollaborationRequestAccess;
use App\Support\Tenancy\CurrentOrganization;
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
 * «Acompanhamento → Pedidos» (E14, primeira versão; docs/domain-model.md §10.22): os
 * pedidos de colaboração RECEBIDOS e ENVIADOS, a criação a partir da ficha do aluno, da
 * «Evolução do aluno» ou de uma medida, e as transições (sem conversa livre).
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
        $tab = $personal || $request->query('separador') === 'enviados' ? 'sent' : 'received';

        return Inertia::render('accompaniment/Requests', [
            'tab' => $tab,
            'personal' => $personal,
            'requests' => $tab === 'sent' ? $this->reader->sent($user) : $this->reader->received($user),
            'awaiting' => $this->access->awaitingCount($user),
            'area' => $this->area($user),
        ]);
    }

    /**
     * «Novo pedido» sem aluno escolhido: os alunos a que o utilizador JÁ chega como quem pode
     * pedir — das turmas que leciona sem ser observador (inscrição ativa) e dos que acompanha
     * hoje. Nenhum aluno novo: é a mesma lista que estas pessoas já leem.
     */
    public function pick(Request $request): Response
    {
        $user = $this->user($request);

        $classes = SchoolClass::query()
            ->whereNull('archived_at')
            ->whereHas('teachers', fn (Builder $teachers) => $teachers->whereKey($user->getKey())->where('class_teachers.role', '!=', 'observer'))
            ->with(['subject:id,name', 'enrollments' => fn ($query) => $query->where('status', EnrollmentStatus::Active)->inClassOrder()->with('student.identity')])
            ->orderBy('label')
            ->get();

        $accompanied = Accompaniment::query()
            ->current()
            ->forProfessional($user)
            ->with('student.identity')
            ->orderBy('id')
            ->get();

        return Inertia::render('accompaniment/RequestPick', [
            'groups' => [
                ...($accompanied->isEmpty() ? [] : [[
                    'label' => (string) __('Alunos que acompanho'),
                    'students' => $accompanied->unique('student_id')->map(fn (Accompaniment $accompaniment): array => [
                        'ulid' => $accompaniment->student->ulid,
                        'identification' => $accompaniment->student->identificationLabel(),
                        'href' => route('accompaniment.requests.create', ['student' => $accompaniment->student->ulid, 'acompanhamento' => $accompaniment->ulid]),
                    ])->values()->all(),
                ]]),
                ...$classes->filter(fn (SchoolClass $class): bool => $class->enrollments->isNotEmpty())->map(fn (SchoolClass $class): array => [
                    'label' => trim($class->label.' · '.($class->subject->name ?? ''), ' ·'),
                    'students' => $class->enrollments->map(fn (Enrollment $enrollment): array => [
                        'ulid' => $enrollment->student->ulid,
                        'identification' => $enrollment->student->identificationLabel(),
                        'href' => route('accompaniment.requests.create', ['student' => $enrollment->student->ulid, 'turma' => $class->ulid]),
                    ])->values()->all(),
                ])->values()->all(),
            ],
            'area' => $this->area($user),
        ]);
    }

    public function create(Request $request, Student $student): Response
    {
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

        return Inertia::render('accompaniment/RequestForm', [
            'student' => ['ulid' => $student->ulid, 'identification' => $student->identificationLabel()],
            'personal' => $organization->isPersonal(),
            'contexts' => $contexts,
            'defaults' => [
                'context' => in_array($wanted, $values, true) ? $wanted : ($values[0] ?? null),
                'kind' => $measure === null ? null : ($measure->evaluation_adaptation_code !== null ? CollaborationRequestKind::AssessmentAdaptations->value : CollaborationRequestKind::Collaboration->value),
                'purpose' => $measure === null ? '' : (string) __('A propósito da medida «:measure»: ', ['measure' => $measure->displayTitle()]),
                'intervention_ulid' => $measure?->ulid,
            ],
            'kinds' => CollaborationRequestKind::options(),
            'responsibilities' => AccompanimentResponsibility::options(),
            // Quem acompanha hoje o aluno (o que quem pede já lê: OTHER_ASSIGNMENTS) — para
            // saber a quem chega um pedido à «responsabilidade competente».
            'holders' => $organization->isPersonal() ? [] : $this->access->holders($student, null, $user)
                ->map(fn (Accompaniment $accompaniment): array => [
                    'name' => $accompaniment->professional->name,
                    'responsibility' => $accompaniment->responsibility->value,
                    'responsibility_label' => $accompaniment->responsibility->label(),
                ])->values()->all(),
            'members' => $organization->isPersonal() ? [] : $organization->members()
                ->where('users.id', '!=', $user->getKey())
                ->orderBy('name')
                ->get(['users.id', 'users.name'])
                ->map(fn (User $member): array => ['id' => (int) $member->getKey(), 'name' => $member->name])
                ->values()->all(),
            'today' => $organization->today()->toDateString(),
            'area' => $this->area($user),
        ]);
    }

    public function store(Request $request, Student $student, CreateCollaborationRequest $create): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);

        $user = $this->user($request);
        $classes = $this->access->contextClasses($user, $student);
        $accompaniments = $this->access->contextAccompaniments($user, $student);

        abort_if($classes->isEmpty() && $accompaniments->isEmpty(), 404);

        $organization = $this->currentOrganization->get();
        $validated = $request->validate([
            'context' => ['required', 'string', 'max:40'],
            'kind' => ['required', Rule::enum(CollaborationRequestKind::class)],
            'purpose' => ['required', 'string', 'max:2000'],
            'observations' => ['nullable', 'string', 'max:2000'],
            'strategies_tried' => ['nullable', 'string', 'max:2000'],
            'recipient_type' => ['required', Rule::in($organization->isPersonal() ? ['external'] : ['member', 'accompaniers'])],
            'recipient_id' => ['nullable', 'required_if:recipient_type,member', 'integer'],
            'recipient_responsibility' => ['nullable', Rule::enum(AccompanimentResponsibility::class)],
            'external_recipient' => ['nullable', 'required_if:recipient_type,external', 'string', 'max:200'],
            'due_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.$organization->today()->toDateString()],
            'intervention_ulid' => ['nullable', 'string', 'max:26'],
        ], [
            'recipient_type.in' => $organization->isPersonal()
                ? __('Numa conta pessoal o pedido prepara-se para alguém de fora: a aplicação não o envia.')
                : __('Escolha um membro da organização ou quem acompanha o aluno.'),
            'due_on.after_or_equal' => __('O prazo não pode ser anterior a hoje.'),
        ]);

        $context = $this->resolveContext((string) $validated['context'], $classes, $accompaniments);
        $type = CollaborationRecipientType::from((string) $validated['recipient_type']);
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

        $created = $create->create($student, $context, $user, [
            'kind' => CollaborationRequestKind::from((string) $validated['kind']),
            'purpose' => trim((string) $validated['purpose']),
            'observations' => $this->text($validated['observations'] ?? null),
            'strategies_tried' => $this->text($validated['strategies_tried'] ?? null),
            'due_on' => $validated['due_on'] ?? null,
            'recipient_type' => $type,
            'recipient' => $recipient,
            'recipient_responsibility' => $responsibility,
            'external_recipient' => $type === CollaborationRecipientType::External ? $this->text($validated['external_recipient'] ?? null) : null,
            'intervention' => $measure,
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => $type === CollaborationRecipientType::External
            ? 'Pedido preparado. Copie ou imprima o texto e envie-o por fora; depois marque-o como enviado.'
            : 'Pedido enviado.']);

        return redirect()->route('accompaniment.requests.show', $created->ulid);
    }

    public function show(Request $request, CollaborationRequest $collaborationRequest): Response
    {
        Gate::authorize('view', $collaborationRequest);

        $user = $this->user($request);

        return Inertia::render('accompaniment/Request', [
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
        ]);

        Gate::authorize('act', [$collaborationRequest, (string) $validated['action']]);

        $user = $this->user($request);
        $completedWith = null;

        if (($validated['accompaniment'] ?? null) !== null && $validated['action'] === CollaborationRequestAccess::COMPLETE) {
            $completedWith = Accompaniment::query()->where('ulid', $validated['accompaniment'])->first();

            if ($completedWith === null) {
                throw ValidationException::withMessages(['accompaniment' => __('O acompanhamento indicado não existe.')]);
            }
        }

        $transition->apply($collaborationRequest, $user, (string) $validated['action'], $validated['note'] ?? null, $completedWith);

        Inertia::flash('toast', ['type' => 'success', 'message' => match ($validated['action']) {
            CollaborationRequestAccess::FOLLOW_UP => 'Nota de seguimento registada.',
            CollaborationRequestAccess::WITHDRAW => 'Pedido retirado.',
            default => 'Pedido atualizado.',
        }]);

        return redirect()->route('accompaniment.requests.show', $collaborationRequest->ulid);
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
                'label' => (string) __('O meu acompanhamento — :responsibility', ['responsibility' => $accompaniment->responsibility->label()]),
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

    private function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * @return array{organization: bool}
     */
    private function area(User $user): array
    {
        return [
            'organization' => Gate::forUser($user)->allows('viewOrganizationAssignments', [Accompaniment::class, $this->currentOrganization->get()]),
        ];
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
