<?php

namespace App\Actions\Accompaniments\Requests;

use App\Models\Accompaniment;
use App\Models\CollaborationRequest;
use App\Models\CollaborationRequestEvent;
use App\Models\CollaborationRequestEventType;
use App\Models\CollaborationRequestStatus;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Accompaniment\CollaborationRequestAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Uma transição de um pedido de colaboração (E14) — e cada uma é um EVENTO, com autor,
 * hora e uma nota opcional cifrada. Não há conversa livre: só estes gestos.
 *
 *   enviado → aceite (compromisso) | indisponível (motivo) | alternativa proposta (proposta)
 *   alternativa proposta → aceite (quem pede aceita a alternativa)
 *   aceite → respondido (resposta) → concluído (intervenção concretizada)
 *   quem pede: retirar enquanto não concluído; nota de seguimento nos estados abertos
 *   externo (conta pessoal): preparado → enviado → respondido → concluído, tudo à mão
 *
 * A linha bloqueia-se durante a transição e a permissão volta a ler-se depois do bloqueio:
 * dois pedidos ao mesmo tempo (dois profissionais a aceitar) não passam os dois.
 *
 * Concluir pode REFERIR um acompanhamento vigente de quem conclui, ao mesmo aluno — nunca
 * cria um. A auditoria leva só ids e códigos: nunca a nota.
 */
class TransitionCollaborationRequest
{
    /** @var list<string> as ações em que a nota é obrigatória */
    private const NOTE_REQUIRED = [
        CollaborationRequestAccess::UNAVAILABLE,
        CollaborationRequestAccess::PROPOSE_ALTERNATIVE,
        CollaborationRequestAccess::ANSWER,
        CollaborationRequestAccess::FOLLOW_UP,
    ];

    public function __construct(
        protected CollaborationRequestAccess $access,
        protected AuditLog $audit,
    ) {}

    public function apply(CollaborationRequest $request, User $actor, string $action, ?string $note, ?Accompaniment $completedWith = null): CollaborationRequest
    {
        $note = $note === null || trim($note) === '' ? null : trim($note);

        if ($note === null && in_array($action, self::NOTE_REQUIRED, true)) {
            throw ValidationException::withMessages(['note' => (string) match ($action) {
                CollaborationRequestAccess::UNAVAILABLE => __('Indique o motivo da indisponibilidade.'),
                CollaborationRequestAccess::PROPOSE_ALTERNATIVE => __('Descreva a alternativa que propõe.'),
                CollaborationRequestAccess::ANSWER => __('Escreva a resposta.'),
                default => __('Escreva a nota de seguimento.'),
            }]);
        }

        return DB::transaction(function () use ($request, $actor, $action, $note, $completedWith): CollaborationRequest {
            /** @var CollaborationRequest $locked */
            $locked = CollaborationRequest::query()->whereKey($request->getKey())->lockForUpdate()->firstOrFail();

            if (! $this->access->may($actor, $locked, $action)) {
                throw new AuthorizationException((string) __('Este pedido não permite essa ação agora.'));
            }

            $from = $locked->status;
            [$to, $type] = $this->outcome($action, $from);
            $changes = [];

            if (in_array($action, [CollaborationRequestAccess::ACCEPT, CollaborationRequestAccess::UNAVAILABLE, CollaborationRequestAccess::PROPOSE_ALTERNATIVE], true)) {
                $changes['assignee_id'] = $actor->getKey();
            }

            if ($action === CollaborationRequestAccess::COMPLETE && $completedWith !== null) {
                $legitimate = (int) $completedWith->user_id === (int) $actor->getKey()
                    && (int) $completedWith->student_id === (int) $locked->student_id
                    && $completedWith->isCurrent();

                if (! $legitimate) {
                    throw ValidationException::withMessages(['accompaniment' => (string) __('O acompanhamento indicado não existe.')]);
                }

                $changes['completed_accompaniment_id'] = $completedWith->getKey();
            }

            if ($to !== $from) {
                $changes['status'] = $to;
                $changes['status_changed_at'] = now();
            }

            if ($changes !== []) {
                $locked->forceFill($changes)->save();
            } else {
                $locked->touch();
            }

            $event = new CollaborationRequestEvent;
            $event->forceFill([
                'collaboration_request_id' => $locked->getKey(),
                'type' => $type,
                'from_status' => $from,
                'to_status' => $to === $from ? null : $to,
                'actor_id' => $actor->getKey(),
                'note' => $note,
                'occurred_at' => now(),
            ])->save();

            $this->audit->record(
                $action === CollaborationRequestAccess::FOLLOW_UP ? 'collaboration_request.followed_up' : 'collaboration_request.transitioned',
                $locked,
                causer: $actor,
                summary: $action === CollaborationRequestAccess::FOLLOW_UP
                    ? __('Nota de seguimento num pedido de colaboração.')
                    : __('Estado de um pedido de colaboração alterado.'),
                properties: [
                    'action' => $action,
                    'from' => $from->value,
                    'to' => $to->value,
                    'has_note' => $note !== null,
                    'completed_accompaniment_id' => $changes['completed_accompaniment_id'] ?? null,
                ],
            );

            return $locked;
        });
    }

    /**
     * @return array{0: CollaborationRequestStatus, 1: CollaborationRequestEventType}
     */
    private function outcome(string $action, CollaborationRequestStatus $from): array
    {
        return match ($action) {
            CollaborationRequestAccess::ACCEPT => [CollaborationRequestStatus::Accepted, CollaborationRequestEventType::Accepted],
            CollaborationRequestAccess::UNAVAILABLE => [CollaborationRequestStatus::Unavailable, CollaborationRequestEventType::Unavailable],
            CollaborationRequestAccess::PROPOSE_ALTERNATIVE => [CollaborationRequestStatus::AlternativeProposed, CollaborationRequestEventType::AlternativeProposed],
            CollaborationRequestAccess::ACCEPT_ALTERNATIVE => [CollaborationRequestStatus::Accepted, CollaborationRequestEventType::AlternativeAccepted],
            CollaborationRequestAccess::ANSWER, CollaborationRequestAccess::MARK_ANSWERED => [CollaborationRequestStatus::Answered, CollaborationRequestEventType::Answered],
            CollaborationRequestAccess::COMPLETE, CollaborationRequestAccess::MARK_COMPLETED => [CollaborationRequestStatus::Completed, CollaborationRequestEventType::Completed],
            CollaborationRequestAccess::WITHDRAW => [CollaborationRequestStatus::Withdrawn, CollaborationRequestEventType::Withdrawn],
            CollaborationRequestAccess::MARK_SENT => [CollaborationRequestStatus::Sent, CollaborationRequestEventType::MarkedSent],
            CollaborationRequestAccess::FOLLOW_UP => [$from, CollaborationRequestEventType::FollowUp],
            default => throw new \InvalidArgumentException("Ação desconhecida: {$action}"),
        };
    }
}
