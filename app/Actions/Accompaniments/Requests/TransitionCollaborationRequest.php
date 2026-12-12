<?php

namespace App\Actions\Accompaniments\Requests;

use App\Models\Accompaniment;
use App\Models\CollaborationRecipientType;
use App\Models\CollaborationRequest;
use App\Models\CollaborationRequestEvent;
use App\Models\CollaborationRequestEventType;
use App\Models\CollaborationRequestStatus;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Accompaniment\CollaborationRequestAccess;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Uma transição de um pedido de colaboração (E14) — e cada uma é um EVENTO, com autor,
 * hora e uma nota opcional cifrada. Não há conversa livre: só estes gestos.
 *
 *   enviado → aceite (compromisso) | indisponível (motivo) | alternativa proposta (proposta)
 *   alternativa proposta → aceite (quem pede aceita a alternativa)
 *   aceite → respondido (resposta) → concluído (intervenção concretizada)
 *   aceite → indisponível (quem assumiu desiste do compromisso; motivo obrigatório)
 *   NUM PEDIDO A UMA RESPONSABILIDADE (E14-2): a indisponibilidade de um detentor é um evento
 *   que NÃO muda o estado — o pedido fica aberto aos restantes — e só o fecha quando todos os
 *   detentores atuais a tiverem indicado; o cancelamento do compromisso devolve-o a `enviado`,
 *   por assumir, nas mesmas condições.
 *   quem pede: retirar enquanto não concluído; nota de seguimento nos estados abertos;
 *              alterar ou retirar o prazo enquanto o pedido não fechou (não muda o estado;
 *              a nota do evento é uma frase determinística com o prazo anterior e o novo)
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
        CollaborationRequestAccess::CANCEL_COMMITMENT,
    ];

    public function __construct(
        protected CollaborationRequestAccess $access,
        protected AuditLog $audit,
    ) {}

    /**
     * @param  CarbonInterface|null  $dueOn  só em `change_due`: o prazo novo, ou nulo para o retirar
     */
    public function apply(CollaborationRequest $request, User $actor, string $action, ?string $note, ?Accompaniment $completedWith = null, ?CarbonInterface $dueOn = null): CollaborationRequest
    {
        $note = $note === null || trim($note) === '' ? null : trim($note);

        // Alterar o prazo não leva texto livre: a nota do evento compõe-se aqui, das datas.
        if ($action === CollaborationRequestAccess::CHANGE_DUE) {
            $note = null;
        }

        if ($note === null && in_array($action, self::NOTE_REQUIRED, true)) {
            throw ValidationException::withMessages(['note' => (string) match ($action) {
                CollaborationRequestAccess::UNAVAILABLE => __('Indique o motivo da indisponibilidade.'),
                CollaborationRequestAccess::PROPOSE_ALTERNATIVE => __('Descreva a alternativa que propõe.'),
                CollaborationRequestAccess::ANSWER => __('Escreva a resposta.'),
                CollaborationRequestAccess::CANCEL_COMMITMENT => __('Indique o motivo por que cancela o compromisso.'),
                default => __('Escreva a nota de seguimento.'),
            }]);
        }

        return DB::transaction(function () use ($request, $actor, $action, $note, $completedWith, $dueOn): CollaborationRequest {
            /** @var CollaborationRequest $locked */
            $locked = CollaborationRequest::query()->whereKey($request->getKey())->lockForUpdate()->firstOrFail();

            if (! $this->access->may($actor, $locked, $action)) {
                throw new AuthorizationException((string) __('Este pedido não permite essa ação agora.'));
            }

            $from = $locked->status;
            [$to, $type] = $this->outcome($action, $from);
            $changes = [];
            $toResponsibility = $locked->recipient_type === CollaborationRecipientType::Accompaniers;
            $stepsAside = in_array($action, [CollaborationRequestAccess::UNAVAILABLE, CollaborationRequestAccess::CANCEL_COMMITMENT], true);

            if ($toResponsibility && $stepsAside) {
                // Fica aberto aos restantes detentores atuais; só fecha quando já todos o recusaram.
                $to = $this->access->everyHolderDeclined($locked, $actor) ? CollaborationRequestStatus::Unavailable : CollaborationRequestStatus::Sent;
                $changes['assignee_id'] = null;
            } elseif (in_array($action, [CollaborationRequestAccess::ACCEPT, CollaborationRequestAccess::UNAVAILABLE, CollaborationRequestAccess::PROPOSE_ALTERNATIVE], true)) {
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

            if ($action === CollaborationRequestAccess::CHANGE_DUE) {
                $previous = $locked->due_on?->toDateString();
                $new = $dueOn?->toDateString();

                if ($previous === $new) {
                    throw ValidationException::withMessages(['due_on' => (string) ($new === null
                        ? __('Este pedido já não tem prazo.')
                        : __('O prazo indicado é o que o pedido já tem.'))]);
                }

                // «Hoje» é o dia da organização do pedido, relido com a linha bloqueada.
                if ($new !== null && $new < $locked->organization->today()->toDateString()) {
                    throw ValidationException::withMessages(['due_on' => (string) __('O prazo não pode ser anterior a hoje.')]);
                }

                $changes['due_on'] = $new;
                $note = $this->dueChangeNote($previous, $new);
            }

            if ($to !== $from) {
                $changes['status'] = $to;
                $changes['status_changed_at'] = now();
            }

            $locked->forceFill($changes);

            if ($locked->isDirty()) {
                $locked->save();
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
                match ($action) {
                    CollaborationRequestAccess::FOLLOW_UP => 'collaboration_request.followed_up',
                    CollaborationRequestAccess::CHANGE_DUE => 'collaboration_request.due_changed',
                    default => 'collaboration_request.transitioned',
                },
                $locked,
                causer: $actor,
                summary: match ($action) {
                    CollaborationRequestAccess::FOLLOW_UP => __('Nota de seguimento num pedido de colaboração.'),
                    CollaborationRequestAccess::CHANGE_DUE => __('Prazo de um pedido de colaboração alterado.'),
                    default => __('Estado de um pedido de colaboração alterado.'),
                },
                properties: [
                    'action' => $action,
                    'from' => $from->value,
                    'to' => $to->value,
                    // Só texto escrito por alguém conta como nota: a frase do prazo é derivada.
                    'has_note' => $action !== CollaborationRequestAccess::CHANGE_DUE && $note !== null,
                    'completed_accompaniment_id' => $changes['completed_accompaniment_id'] ?? null,
                    // Um detentor pôs-se de fora e o pedido ficou aberto aos restantes (E14-2).
                    ...($toResponsibility && $stepsAside ? ['left_open' => $to === CollaborationRequestStatus::Sent] : []),
                    ...($action === CollaborationRequestAccess::CHANGE_DUE ? ['has_due_on' => $locked->due_on !== null] : []),
                ],
            );

            return $locked;
        });
    }

    /**
     * A nota de um evento `due_changed`: determinística, só com as datas (dia/mês/ano).
     */
    private function dueChangeNote(?string $previous, ?string $new): string
    {
        $format = fn (string $date): string => Carbon::createFromFormat('!Y-m-d', $date)?->format('d/m/Y') ?? $date;

        return (string) match (true) {
            $previous === null => __('Prazo definido: :new.', ['new' => $format((string) $new)]),
            $new === null => __('Prazo retirado (era :previous).', ['previous' => $format($previous)]),
            default => __('Prazo alterado de :previous para :new.', ['previous' => $format($previous), 'new' => $format($new)]),
        };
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
            CollaborationRequestAccess::CANCEL_COMMITMENT => [CollaborationRequestStatus::Unavailable, CollaborationRequestEventType::CommitmentCancelled],
            CollaborationRequestAccess::CHANGE_DUE => [$from, CollaborationRequestEventType::DueChanged],
            default => throw new \InvalidArgumentException("Ação desconhecida: {$action}"),
        };
    }
}
