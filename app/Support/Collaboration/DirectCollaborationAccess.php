<?php

namespace App\Support\Collaboration;

use App\Models\CollaborationRequestStatus;
use App\Models\DirectCollaborationRequest;
use App\Models\User;
use App\Support\Accompaniment\CollaborationRequestAccess as Internal;

/**
 * Quem pode fazer o quê num PEDIDO DIRETO entre contas pessoais
 * (docs/colaboracao-entre-contas-pessoais.md, secções 3 e 6). Os gestos são os de um pedido
 * interno a um MEMBRO NOMEADO (CollaborationRequestAccess), com os mesmos nomes:
 *
 *   quem recebe: enviado → aceitar | indicar indisponibilidade (motivo) | propor alternativa
 *                aceite → responder | cancelar o compromisso (motivo); respondido → concluir
 *   quem pede:   alternativa proposta → aceitar a alternativa; nota de seguimento nos estados
 *                abertos; alterar o prazo e a identificação do aluno enquanto não fecha;
 *                retirar enquanto não concluído
 *
 * PROPOR UMA ALTERNATIVA É RESPONDER, não iniciar: está ao alcance de uma conta Base (decisão
 * de 2026-12-12). Uma conta que desce de plano continua os pedidos em curso.
 *
 * DEPOIS DO TERMO DA RELAÇÃO (ou do encerramento de uma das contas) nada fica preso, mas nada
 * avança: quem pede só pode retirar, e quem assumiu só pode cancelar o compromisso.
 *
 * LER: só as duas partes (404 a todos os outros, também ao responsável de uma instituição e ao
 * suporte em sessão de acompanhamento).
 */
final class DirectCollaborationAccess
{
    /** Quem pede altera, acrescenta ou retira a identificação mínima do aluno. */
    public const CHANGE_STUDENT = 'change_student';

    /** @var list<string> */
    public const ACTIONS = [
        Internal::ACCEPT, Internal::UNAVAILABLE, Internal::PROPOSE_ALTERNATIVE, Internal::ANSWER, Internal::COMPLETE,
        Internal::ACCEPT_ALTERNATIVE, Internal::WITHDRAW, Internal::FOLLOW_UP, Internal::CANCEL_COMMITMENT,
        Internal::CHANGE_DUE, Internal::CHANGE_MOMENT, self::CHANGE_STUDENT,
    ];

    public function __construct(private readonly PersonalCollaboration $collaboration) {}

    public function mayView(User $user, DirectCollaborationRequest $request): bool
    {
        return $this->collaboration->participates($user) && $request->isParty($user);
    }

    public function isRequester(User $user, DirectCollaborationRequest $request): bool
    {
        return (int) $request->requester_id === (int) $user->getKey();
    }

    /** A relação vigora e nenhuma das contas foi encerrada. */
    public function relationshipHolds(DirectCollaborationRequest $request): bool
    {
        $request->loadMissing(['relationship', 'requester:id,anonymized_at', 'recipient:id,anonymized_at']);

        return $request->relationship->isActive()
            && $request->requester->anonymized_at === null
            && $request->recipient->anonymized_at === null;
    }

    /**
     * As ações que este utilizador pode fazer AGORA neste pedido. A regra única: o controlador,
     * a ação e a interface leem-na daqui.
     *
     * @return list<string>
     */
    public function actionsFor(User $user, DirectCollaborationRequest $request): array
    {
        if (! $this->mayView($user, $request) || $user->anonymized_at !== null) {
            return [];
        }

        // Só leitura (assinatura suspensa): nenhum gesto.
        if (! $this->collaboration->mayAccept($user)) {
            return [];
        }

        $status = $request->status;
        $holds = $this->relationshipHolds($request);

        if ($this->isRequester($user, $request)) {
            $open = ! in_array($status, [CollaborationRequestStatus::Completed, CollaborationRequestStatus::Withdrawn], true);

            if (! $holds) {
                return $open ? [Internal::WITHDRAW] : [];
            }

            $actions = [];

            if ($status === CollaborationRequestStatus::AlternativeProposed) {
                $actions[] = Internal::ACCEPT_ALTERNATIVE;
            }

            if (in_array($status, [CollaborationRequestStatus::Sent, CollaborationRequestStatus::AlternativeProposed, CollaborationRequestStatus::Accepted, CollaborationRequestStatus::Answered], true)) {
                $actions[] = Internal::FOLLOW_UP;
            }

            if (! $status->isClosed()) {
                $actions[] = Internal::CHANGE_DUE;
                $actions[] = Internal::CHANGE_MOMENT;
                $actions[] = self::CHANGE_STUDENT;
            }

            if ($open) {
                $actions[] = Internal::WITHDRAW;
            }

            return $actions;
        }

        if (! $holds) {
            return $status === CollaborationRequestStatus::Accepted ? [Internal::CANCEL_COMMITMENT] : [];
        }

        return match ($status) {
            CollaborationRequestStatus::Sent => [Internal::ACCEPT, Internal::UNAVAILABLE, Internal::PROPOSE_ALTERNATIVE],
            CollaborationRequestStatus::Accepted => [Internal::ANSWER, Internal::CANCEL_COMMITMENT],
            CollaborationRequestStatus::Answered => [Internal::COMPLETE],
            default => [],
        };
    }

    public function may(User $user, DirectCollaborationRequest $request, string $action): bool
    {
        return in_array($action, $this->actionsFor($user, $request), true);
    }

    /**
     * Porque não pode agir (num pedido aberto em que quem lê não tem nenhuma ação).
     *
     * @param  list<string>  $actions
     */
    public function blockedReason(User $user, DirectCollaborationRequest $request, array $actions): ?string
    {
        if ($request->status->isClosed() || $actions !== []) {
            return null;
        }

        if (! $this->relationshipHolds($request)) {
            return (string) __('A relação de colaboração terminou: o pedido fica como história, sem gestos novos.');
        }

        if ($this->isRequester($user, $request)) {
            return (string) __('O pedido espera uma resposta da outra pessoa.');
        }

        return $request->status === CollaborationRequestStatus::AlternativeProposed
            ? (string) __('Propôs uma alternativa: o pedido espera que quem pediu a aceite.')
            : null;
    }
}
