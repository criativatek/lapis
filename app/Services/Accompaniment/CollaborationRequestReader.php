<?php

namespace App\Services\Accompaniment;

use App\Models\Accompaniment;
use App\Models\CollaborationRecipientType;
use App\Models\CollaborationRequest;
use App\Models\CollaborationRequestEvent;
use App\Models\CollaborationRequestStatus;
use App\Models\User;
use App\Support\Accompaniment\CollaborationRequestAccess;
use App\Support\Accompaniment\StudentAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * O que se lê de um pedido de colaboração (E14; StudentReadingTable::COLLABORATION_*).
 *
 * A QUEM RECEBE chega o conteúdo do PEDIDO — tipo, finalidade, observações relevantes,
 * estratégias já tentadas, prazo, a história dos eventos — mais a identificação do aluno e
 * o rótulo do contexto (a turma e a disciplina, ou «Acompanhamento — responsabilidade»). Nada
 * mais do aluno: as suas medidas, resultados, registos ou o diário continuam a decidir-se em
 * StudentAccess, e a medida de onde o pedido partiu só a vê quem pede.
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
        return array_values($requests->map(function (CollaborationRequest $request) use ($user, $received): array {
            $awaiting = $received
                ? $request->status === CollaborationRequestStatus::Sent && $request->assignee_id === null
                : $request->status === CollaborationRequestStatus::AlternativeProposed;

            return [
                'ulid' => $request->ulid,
                'href' => route('accompaniment.requests.show', $request->ulid),
                'kind_label' => $request->kind->label(),
                'status' => $request->status->value,
                'status_label' => $request->status->label(),
                'phase' => $request->status->phase(),
                'student' => $request->student->identificationLabel(),
                'context_label' => $this->contextLabel($request),
                'counterpart' => $received ? $request->requester->name : $this->recipientLabel($request, $user),
                'due_on' => $request->due_on?->toDateString(),
                'created_on' => $request->created_at->toDateString(),
                'external' => $request->isExternal(),
                'awaiting_me' => $awaiting,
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

        /** @var Collection<int, CollaborationRequestEvent> $events */
        $events = $request->events()->with('actor:id,name')->orderBy('occurred_at')->orderBy('id')->get();

        // A ligação à página do aluno só para quem JÁ a podia abrir (acompanha-o hoje):
        // o pedido nunca abre caminho novo para o aluno.
        $studentHref = $this->students->currentAccompaniment($viewer, $request->student) !== null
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
            'created_at' => $request->created_at->toIso8601String(),
            'is_requester' => $isRequester,
            // A medida de onde o pedido partiu: só para quem pede (é o seu contexto de trabalho).
            'measure' => $isRequester && $request->intervention_id !== null
                ? ['label' => $request->intervention()->first()?->displayTitle()]
                : null,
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
            ])->values()->all(),
            'actions' => $actions,
            // O que concluir pode referir: um acompanhamento VIGENTE de quem conclui, a este aluno.
            'completion_accompaniments' => in_array(CollaborationRequestAccess::COMPLETE, $actions, true)
                ? Accompaniment::query()->current()->forProfessional($viewer)->where('student_id', $request->student_id)->orderBy('id')->get()
                    ->map(fn (Accompaniment $accompaniment): array => ['ulid' => $accompaniment->ulid, 'label' => $accompaniment->responsibility->label()])
                    ->values()->all()
                : [],
            // Porque não pode agir (só para quem lê e não tem ação nenhuma num pedido aberto).
            'blocked_reason' => $actions === [] && ! $request->status->isClosed()
                ? $this->blockedReason($request, $viewer, $isRequester)
                : null,
        ];
    }

    private function blockedReason(CollaborationRequest $request, User $viewer, bool $isRequester): ?string
    {
        if ($isRequester) {
            return (string) __('O contexto deste pedido já não está em vigor (deixou de lecionar a turma ou o acompanhamento terminou): pode consultá-lo, mas não fazer novas ações.');
        }

        if ((int) $request->assignee_id === (int) $viewer->getKey() && $request->recipient_type === CollaborationRecipientType::Accompaniers) {
            return (string) __('Já não acompanha este aluno com a responsabilidade pedida: pode consultar o pedido, mas não fazer novas ações.');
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
