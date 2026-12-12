<?php

namespace App\Services\Accompaniment;

use App\Models\Accompaniment;
use App\Models\CollaborationRecipientType;
use App\Models\CollaborationRequest;
use App\Models\CollaborationRequestEvent;
use App\Models\CollaborationRequestEventType;
use App\Models\CollaborationRequestStatus;
use App\Models\Instrument;
use App\Models\User;
use App\Support\Accompaniment\CollaborationRequestAccess;
use App\Support\Accompaniment\StudentAccess;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * O que se lê de um pedido de colaboração (E14; StudentReadingTable::COLLABORATION_*).
 *
 * A QUEM RECEBE chega o conteúdo do PEDIDO — tipo, finalidade, observações relevantes,
 * estratégias já tentadas, prazo, a história dos eventos — mais a identificação do aluno e
 * o rótulo do contexto (a turma e a disciplina, ou «Acompanhamento — responsabilidade»). Nada
 * mais do aluno: as suas medidas, resultados, registos ou o diário continuam a decidir-se em
 * StudentAccess, e a medida ou o elemento de avaliação de onde o pedido partiu só os vê quem
 * pede.
 *
 * O PRAZO COMO PENDÊNCIA DERIVADA: num pedido que ainda não fechou, a etiqueta «Prazo
 * ultrapassado», «Prazo hoje» ou «Prazo em N dias» (até DUE_SOON_DAYS) calcula-se aqui, com o
 * dia da organização. Nada se guarda e nada se envia: não há lembretes.
 *
 * A ORDEM DAS LISTAS: os pedidos com essa etiqueta sobem ao topo, do prazo mais antigo para o
 * mais distante; todos os outros ficam como sempre estiveram — os de movimento mais recente
 * primeiro.
 *
 * As listas não levam texto livre (só o tipo, o estado, o aluno, o contexto e a outra parte)
 * e custam um número constante de consultas, haja os pedidos que houver.
 */
class CollaborationRequestReader
{
    /** Uma lista nunca cresce sem fim: os mais recentes primeiro. */
    public const LIMIT = 200;

    public function __construct(
        protected CollaborationRequestAccess $access,
        protected StudentAccess $students,
        protected CurrentOrganization $currentOrganization,
        protected Entitlements $entitlements,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function received(User $user): array
    {
        $query = CollaborationRequest::query();
        $this->access->receivedBy($query, $user);

        return $this->rows($this->listed($query), $user, received: true);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function sent(User $user): array
    {
        return $this->rows($this->listed(CollaborationRequest::query()->where('requester_id', $user->getKey())), $user, received: false);
    }

    /**
     * @param  Builder<CollaborationRequest>  $query
     * @return Collection<int, CollaborationRequest>
     */
    private function listed(Builder $query): Collection
    {
        return $query
            ->with([
                'student.identity',
                'contextClass:id,ulid,label,subject_id', 'contextClass.subject:id,name',
                'contextAccompaniment:id,ulid,responsibility,user_id',
                'requester:id,name', 'recipient:id,name', 'assignee:id,name',
            ])
            ->orderByDesc('status_changed_at')
            ->orderByDesc('id')
            ->limit(self::LIMIT)
            ->get();
    }

    /**
     * @param  Collection<int, CollaborationRequest>  $requests
     * @return list<array<string, mixed>>
     */
    private function rows(Collection $requests, User $user, bool $received): array
    {
        $today = $this->currentOrganization->get()->today();

        // Os que têm o prazo a chegar ou ultrapassado primeiro (o mais antigo à cabeça); os
        // restantes na ordem em que vieram. A ordenação é estável.
        $requests = $requests->sortBy(fn (CollaborationRequest $request): string => $this->deadline($request, $today) === null
            ? '9999-99-99'
            : (string) $request->due_on?->toDateString())->values();

        // Os pedidos em que quem lê já indicou indisponibilidade (E14-2): não esperam por ele.
        $declined = $received ? $this->access->declinedAmong($user, array_values(array_map(fn ($id): int => (int) $id, $requests->modelKeys()))) : [];

        return array_values($requests->map(function (CollaborationRequest $request) use ($user, $received, $today, $declined): array {
            $declinedByMe = in_array((int) $request->getKey(), $declined, true);
            $awaiting = $received
                ? $request->status === CollaborationRequestStatus::Sent && $request->assignee_id === null && ! $declinedByMe
                : $request->status === CollaborationRequestStatus::AlternativeProposed;

            return [
                'ulid' => $request->ulid,
                'href' => route('collaboration.requests.show', $request->ulid),
                'kind_label' => $request->kind->label(),
                'status' => $request->status->value,
                'status_label' => $request->status->label(),
                'phase' => $request->status->phase(),
                'student' => $request->student->identificationLabel(),
                'context_label' => $this->contextLabel($request),
                'counterpart' => $received ? $request->requester->name : $this->recipientLabel($request, $user),
                'due_on' => $request->due_on?->toDateString(),
                'deadline' => $this->deadline($request, $today),
                'created_on' => $request->created_at->toDateString(),
                'external' => $request->isExternal(),
                'awaiting_me' => $awaiting,
                'declined_by_me' => $declinedByMe,
            ];
        })->all());
    }

    /**
     * Um pedido, para uma das suas partes (a política já decidiu que o pode ler).
     *
     * @return array<string, mixed>
     */
    public function one(CollaborationRequest $request, User $viewer): array
    {
        $request->loadMissing([
            'student.identity',
            'contextClass:id,ulid,label,subject_id', 'contextClass.subject:id,name',
            'contextAccompaniment:id,ulid,responsibility,user_id',
            'requester:id,name', 'recipient:id,name', 'assignee:id,name',
            'completedAccompaniment:id,responsibility',
        ]);

        $isRequester = $this->access->isRequester($viewer, $request);
        $actions = $this->access->actionsFor($viewer, $request);
        $today = $this->currentOrganization->get()->today();

        /** @var Collection<int, CollaborationRequestEvent> $events */
        $events = $request->events()->with('actor:id,name')->orderBy('occurred_at')->orderBy('id')->get();

        // A ligação à página do aluno só para quem JÁ a podia abrir (acompanha-o hoje):
        // o pedido nunca abre caminho novo para o aluno.
        $studentHref = $this->access->areaGranted() && $this->students->currentAccompaniment($viewer, $request->student) !== null
            ? route('accompaniment.students.show', $request->student->ulid)
            : null;

        return [
            'ulid' => $request->ulid,
            'kind' => $request->kind->value,
            'kind_label' => $request->kind->label(),
            'status' => $request->status->value,
            'status_label' => $request->status->label(),
            'phase' => $request->status->phase(),
            'external' => $request->isExternal(),
            'student' => [
                'identification' => $request->student->identificationLabel(),
                'href' => $studentHref,
            ],
            'context_label' => $this->contextLabel($request),
            'requester' => $isRequester ? (string) __('Você') : $request->requester->name,
            'recipient_label' => $this->recipientLabel($request, $viewer),
            'assignee' => $request->assignee === null ? null : ((int) $request->assignee_id === (int) $viewer->getKey() ? (string) __('Você') : $request->assignee->name),
            'purpose' => $request->purpose,
            'observations' => $request->observations,
            'strategies_tried' => $request->strategies_tried,
            'due_on' => $request->due_on?->toDateString(),
            'deadline' => $this->deadline($request, $today),
            'today' => $today->toDateString(),
            'created_at' => $request->created_at->toIso8601String(),
            'is_requester' => $isRequester,
            // A medida de onde o pedido partiu: só para quem pede (é o seu contexto de trabalho).
            'measure' => $isRequester && $request->intervention_id !== null
                ? ['label' => $request->intervention()->first()?->displayTitle()]
                : null,
            // O elemento de avaliação de onde o pedido partiu: só para quem pede, e a ligação só
            // enquanto ele o puder abrir. Quem recebe lê apenas o que quem pede escreveu.
            'instrument' => $isRequester ? $this->instrument($request, $viewer) : null,
            'completed_with' => $request->completedAccompaniment === null ? null : $request->completedAccompaniment->responsibility->label(),
            'events' => $events->map(fn (CollaborationRequestEvent $event): array => [
                'ulid' => $event->ulid,
                'type' => $event->type->value,
                'label' => $event->type->label(),
                'actor' => $event->actor === null
                    ? (string) __('Autor original não identificado')
                    : ((int) $event->actor_id === (int) $viewer->getKey() ? (string) __('Você') : $event->actor->name),
                'occurred_at' => $event->occurred_at->toIso8601String(),
                'note' => $event->note,
                'to_status_label' => $event->to_status?->label(),
                // Num pedido a uma responsabilidade, pôr-se de fora não o fecha (E14-2): di-lo.
                'detail' => match (true) {
                    $event->type === CollaborationRequestEventType::Unavailable && $event->to_status === null => (string) __('O pedido continua aberto a quem mais acompanha o aluno com a responsabilidade pedida.'),
                    $event->type === CollaborationRequestEventType::CommitmentCancelled && $event->to_status === CollaborationRequestStatus::Sent => (string) __('O pedido voltou a ficar por assumir, aberto a quem mais acompanha o aluno com a responsabilidade pedida.'),
                    default => null,
                },
            ])->values()->all(),
            'actions' => $actions,
            // O que concluir pode referir: um acompanhamento VIGENTE de quem conclui, a este aluno.
            'completion_accompaniments' => in_array(CollaborationRequestAccess::COMPLETE, $actions, true)
                ? Accompaniment::query()->current()->forProfessional($viewer)->where('student_id', $request->student_id)->orderBy('id')->get()
                    ->map(fn (Accompaniment $accompaniment): array => ['ulid' => $accompaniment->ulid, 'label' => $accompaniment->responsibility->label()])
                    ->values()->all()
                : [],
            // Porque não pode agir (só para quem lê e não tem ação nenhuma num pedido aberto).
            'blocked_reason' => $request->status->isClosed() ? null : $this->blockedReason($request, $viewer, $isRequester, $actions),
        ];
    }

    /**
     * A etiqueta derivada do prazo de um pedido que ainda não fechou: ultrapassado, hoje, ou
     * nos próximos DUE_SOON_DAYS dias. Nula em todos os outros casos (sem prazo, prazo
     * distante, pedido fechado).
     *
     * @return array{state: 'overdue'|'today'|'soon', days: int, label: string}|null
     */
    public function deadline(CollaborationRequest $request, CarbonInterface $today): ?array
    {
        if ($request->due_on === null || $request->status->isClosed()) {
            return null;
        }

        $days = (int) CarbonImmutable::parse($today->toDateString())->diffInDays(CarbonImmutable::parse($request->due_on->toDateString()), false);

        return match (true) {
            $days < 0 => ['state' => 'overdue', 'days' => $days, 'label' => (string) __('Prazo ultrapassado')],
            $days === 0 => ['state' => 'today', 'days' => 0, 'label' => (string) __('Prazo hoje')],
            $days === 1 => ['state' => 'soon', 'days' => 1, 'label' => (string) __('Prazo amanhã')],
            $days <= CollaborationRequestAccess::DUE_SOON_DAYS => ['state' => 'soon', 'days' => $days, 'label' => (string) __('Prazo em :days dias', ['days' => $days])],
            default => null,
        };
    }

    /**
     * @return array{label: string, href: string|null}|null
     */
    private function instrument(CollaborationRequest $request, User $viewer): ?array
    {
        if ($request->instrument_id === null) {
            return null;
        }

        /** @var Instrument|null $instrument */
        $instrument = $request->instrument()->with('schoolClass')->first();

        if ($instrument === null) {
            return null;
        }

        $mayOpen = $this->entitlements->canRead('instruments') && Gate::forUser($viewer)->allows('view', $instrument->schoolClass);

        return [
            'label' => $instrument->title.' · '.$instrument->applied_on->format('d/m/Y'),
            'href' => $mayOpen ? route('instruments.show', $instrument->ulid) : null,
        ];
    }

    /**
     * @param  list<string>  $actions
     */
    private function blockedReason(CollaborationRequest $request, User $viewer, bool $isRequester, array $actions): ?string
    {
        if ($isRequester) {
            return $actions === []
                ? (string) __('O contexto deste pedido já não está em vigor (deixou de lecionar a turma ou o acompanhamento terminou): pode consultá-lo, mas não fazer novas ações.')
                : null;
        }

        if ((int) $request->assignee_id === (int) $viewer->getKey() && $request->recipient_type === CollaborationRecipientType::Accompaniers) {
            return match (true) {
                $actions === [] => (string) __('Já não acompanha este aluno com a responsabilidade pedida: pode consultar o pedido, mas não fazer novas ações.'),
                $actions === [CollaborationRequestAccess::CANCEL_COMMITMENT] => (string) __('Já não acompanha este aluno com a responsabilidade pedida: pode consultar o pedido e cancelar o compromisso, mas não responder nem concluir.'),
                default => null,
            };
        }

        if ($actions === [] && $request->assignee_id === null && $this->access->hasDeclined($viewer, $request)) {
            return (string) __('Indicou indisponibilidade para este pedido. Continua aberto a quem mais acompanha o aluno com a responsabilidade pedida.');
        }

        return null;
    }

    public function contextLabel(CollaborationRequest $request): string
    {
        if ($request->contextClass !== null) {
            return trim($request->contextClass->label.' · '.($request->contextClass->subject->name ?? ''), ' ·');
        }

        return $request->contextAccompaniment === null
            ? (string) __('Acompanhamento')
            : (string) __('Acompanhamento — :responsibility', ['responsibility' => $request->contextAccompaniment->responsibility->label()]);
    }

    public function recipientLabel(CollaborationRequest $request, User $viewer): string
    {
        return match ($request->recipient_type) {
            CollaborationRecipientType::Member => (int) $request->recipient_id === (int) $viewer->getKey() ? (string) __('Você') : (string) ($request->recipient->name ?? ''),
            CollaborationRecipientType::Accompaniers => $request->recipient_responsibility === null
                ? (string) __('Quem acompanha o aluno (qualquer responsabilidade)')
                : (string) __('Quem acompanha o aluno — :responsibility', ['responsibility' => $request->recipient_responsibility->label()]),
            // Só quem pede é parte de um pedido externo.
            CollaborationRecipientType::External => (string) ($request->external_recipient ?? __('Destinatário externo')),
        };
    }
}
