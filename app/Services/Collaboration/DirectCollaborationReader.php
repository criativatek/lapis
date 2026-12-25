<?php

namespace App\Services\Collaboration;

use App\Actions\Accompaniments\Requests\TransitionCollaborationRequest;
use App\Models\CollaborationRequestStatus;
use App\Models\DirectCollaborationRequest;
use App\Models\DirectCollaborationRequestEvent;
use App\Models\User;
use App\Services\Accompaniment\CollaborationMomentSchedule;
use App\Support\Accompaniment\CollaborationRequestAccess as Internal;
use App\Support\Collaboration\DirectCollaborationAccess;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * O que se lê de um pedido direto entre contas pessoais — no MESMO FORMATO dos pedidos internos
 * (CollaborationRequestReader), para que as mesmas páginas os mostrem: a lista «Colaboração» e a
 * página do pedido.
 *
 * Só o que está no envelope: o tipo, os textos, o prazo, o momento, a identificação mínima do aluno que
 * quem pede escreveu (ou «Sem aluno associado») e a história dos eventos. Nada de nenhuma
 * organização: nem a ficha, nem a turma, nem o acompanhamento de nenhuma das partes.
 *
 * As listas não levam texto livre (só o tipo, o estado, a identificação do aluno e a outra parte).
 */
class DirectCollaborationReader
{
    public const LIMIT = 200;

    public function __construct(
        private readonly DirectCollaborationAccess $access,
        private readonly CollaborationMomentSchedule $schedule,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function received(User $user): array
    {
        return $this->rows($this->listed(DirectCollaborationRequest::query()->where('recipient_id', $user->getKey())), $user, received: true);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function sent(User $user): array
    {
        return $this->rows($this->listed(DirectCollaborationRequest::query()->where('requester_id', $user->getKey())), $user, received: false);
    }

    /**
     * @param  Builder<DirectCollaborationRequest>  $query
     * @return Collection<int, DirectCollaborationRequest>
     */
    private function listed(Builder $query): Collection
    {
        return $query
            ->with(['requester:id,name', 'recipient:id,name', 'relationship:id,ended_at'])
            ->orderByDesc('status_changed_at')
            ->orderByDesc('id')
            ->limit(self::LIMIT)
            ->get();
    }

    /**
     * @param  Collection<int, DirectCollaborationRequest>  $requests
     * @return list<array<string, mixed>>
     */
    private function rows(Collection $requests, User $user, bool $received): array
    {
        $today = CarbonImmutable::now('Europe/Lisbon')->startOfDay();

        return array_values($requests->map(function (DirectCollaborationRequest $request) use ($received, $today): array {
            $holds = $request->relationship->ended_at === null;

            return [
                'ulid' => $request->ulid,
                'href' => route('personal-collaboration.requests.show', $request->ulid),
                'kind_label' => $request->kindFullLabel(),
                'status' => $request->status->value,
                'status_label' => $request->status->label(),
                'phase' => $request->status->phase(),
                'student' => $request->student_label ?? (string) __('Sem aluno associado'),
                'context_label' => (string) __('Entre contas pessoais'),
                'counterpart' => $received ? $request->requester->name : $request->recipient->name,
                'due_on' => $request->due_on?->toDateString(),
                'deadline' => $this->deadline($request, $today),
                'created_on' => $request->created_at->toDateString(),
                'external' => false,
                'direct' => true,
                'awaiting_me' => $holds && ($received
                    ? $request->status === CollaborationRequestStatus::Sent
                    : $request->status === CollaborationRequestStatus::AlternativeProposed),
                'declined_by_me' => false,
            ];
        })->all());
    }

    /**
     * Um pedido, para uma das suas partes (o controlador já decidiu que o pode ler).
     *
     * @return array<string, mixed>
     */
    public function one(DirectCollaborationRequest $request, User $viewer): array
    {
        $request->loadMissing(['requester:id,name', 'recipient:id,name', 'relationship']);

        $isRequester = $this->access->isRequester($viewer, $request);
        $actions = $this->access->actionsFor($viewer, $request);
        $today = CarbonImmutable::now('Europe/Lisbon')->startOfDay();
        $you = (string) $viewer->name;

        /** @var Collection<int, DirectCollaborationRequestEvent> $events */
        $events = $request->events()->with('actor:id,name')->orderBy('occurred_at')->orderBy('id')->get();

        $assignee = in_array($request->status, [CollaborationRequestStatus::Accepted, CollaborationRequestStatus::Answered, CollaborationRequestStatus::Completed], true)
            ? ($isRequester ? $request->recipient->name : $you)
            : null;

        return [
            'ulid' => $request->ulid,
            'kind' => $request->kind->value,
            'kind_label' => $request->kindFullLabel(),
            'status' => $request->status->value,
            'status_label' => $request->status->label(),
            'phase' => $request->status->phase(),
            'external' => false,
            'direct' => true,
            'endpoint' => route('personal-collaboration.requests.transition', $request->ulid),
            'back_href' => route('collaboration.requests.index', $isRequester ? ['separador' => 'enviados'] : []),
            'student' => [
                'identification' => $request->student_label ?? (string) __('Sem aluno associado'),
                'href' => null,
            ],
            'student_label' => $request->student_label,
            'context_label' => (string) __('Entre contas pessoais'),
            'requester' => $isRequester ? $you : $request->requester->name,
            'recipient_label' => $isRequester ? $request->recipient->name : $you,
            'assignee' => $assignee,
            'purpose' => $request->purpose,
            'observations' => $request->observations,
            'strategies_tried' => $request->strategies_tried,
            'due_on' => $request->due_on?->toDateString(),
            'deadline' => $this->deadline($request, $today),
            'today' => $today->toDateString(),
            'created_at' => $request->created_at->toIso8601String(),
            'is_requester' => $isRequester,
            'measure' => null,
            'instrument' => null,
            'completed_with' => null,
            // O momento (0.260.0), lido pelas duas partes.
            'moment' => $request->moment() === null ? null : $request->moment() + ['label' => TransitionCollaborationRequest::momentLabel($request->moment())],
            // O aviso de horário: SÓ para quem recebe, do SEU horário, enquanto o pedido está aberto.
            // Nunca se lê o horário de uma conta para a outra.
            'schedule_notice' => $this->scheduleNotice($request, $viewer, $isRequester),
            // De onde partiu (a ligação local): só para quem pediu, na organização onde o ligou.
            'origin' => app(DirectCollaborationOrigins::class)->forRequest($request, $viewer),
            'completed_on' => $request->completed_on?->toDateString(),
            'completed_session' => null,
            'completion_sessions' => [],
            'events' => $events->map(fn (DirectCollaborationRequestEvent $event): array => [
                'ulid' => $event->ulid,
                'type' => $event->type->value,
                'label' => $event->type->label(),
                'actor' => $event->actor === null
                    ? (string) __('Autor original não identificado')
                    : ((int) $event->actor_id === (int) $viewer->getKey() ? $you : $event->actor->name),
                'occurred_at' => $event->occurred_at->toIso8601String(),
                'note' => $event->note,
                'to_status_label' => $event->to_status?->label(),
                'detail' => null,
            ])->values()->all(),
            'actions' => $actions,
            'completion_accompaniments' => [],
            'relationship_ended' => ! $this->access->relationshipHolds($request),
            'blocked_reason' => $this->access->blockedReason($viewer, $request, $actions),
        ];
    }

    /**
     * O que QUEM RECEBE tem no seu horário no momento do pedido — calculado para quem lê, que
     * aqui é sempre o destinatário. Nulo para quem pede, sem momento ou com o pedido fechado.
     *
     * @return array{hours: bool, items: list<array{kind: string, label: string, starts_at: string, ends_at: string}>}|null
     */
    private function scheduleNotice(DirectCollaborationRequest $request, User $viewer, bool $isRequester): ?array
    {
        $moment = $request->moment();

        if ($isRequester || $moment === null || $request->status->isClosed()) {
            return null;
        }

        return [
            'hours' => $moment['starts_at'] !== null,
            'items' => $this->schedule->busy($viewer, $moment['on'], $moment['starts_at'], $moment['ends_at']),
        ];
    }

    /**
     * A etiqueta derivada do prazo (a mesma regra dos pedidos internos; dia de Lisboa, porque o
     * envelope não pertence a nenhuma organização).
     *
     * @return array{state: 'overdue'|'today'|'soon', days: int, label: string}|null
     */
    public function deadline(DirectCollaborationRequest $request, CarbonImmutable $today): ?array
    {
        if ($request->due_on === null || $request->status->isClosed()) {
            return null;
        }

        $days = (int) $today->diffInDays(CarbonImmutable::parse($request->due_on->toDateString(), 'Europe/Lisbon'), false);

        return match (true) {
            $days < 0 => ['state' => 'overdue', 'days' => $days, 'label' => (string) __('Prazo ultrapassado')],
            $days === 0 => ['state' => 'today', 'days' => 0, 'label' => (string) __('Prazo hoje')],
            $days === 1 => ['state' => 'soon', 'days' => 1, 'label' => (string) __('Prazo amanhã')],
            $days <= Internal::DUE_SOON_DAYS => ['state' => 'soon', 'days' => $days, 'label' => (string) __('Prazo em :days dias', ['days' => $days])],
            default => null,
        };
    }
}
