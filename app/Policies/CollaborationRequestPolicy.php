<?php

namespace App\Policies;

use App\Models\CollaborationRequest;
use App\Models\User;
use App\Support\Accompaniment\CollaborationRequestAccess;
use Illuminate\Auth\Access\Response;

/**
 * Quem lê e quem age num pedido de colaboração (E14; docs/domain-model.md §10.23). A
 * regra vive em CollaborationRequestAccess; aqui só se traduz em respostas.
 *
 *  - `view`: as partes do pedido (quem pede, o membro nomeado, quem o assumiu e, enquanto
 *    está por assumir, quem detém a responsabilidade pedida). Todos os outros — o
 *    responsável da organização, os outros professores da turma, um observador, um membro
 *    sem relação, outra organização — recebem 404, nunca 403.
 *  - `act`: uma ação concreta (aceitar, responder, retirar…). Quem é parte mas não a pode
 *    fazer agora recebe 403 com o motivo; quem não é parte, 404 (a validação só corre
 *    depois, para que um 422 nunca confirme que o pedido existe).
 */
class CollaborationRequestPolicy
{
    public function __construct(protected CollaborationRequestAccess $access) {}

    public function view(User $user, CollaborationRequest $request): Response
    {
        return $this->access->mayView($user, $request)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function act(User $user, CollaborationRequest $request, string $action): Response
    {
        if (! $this->access->mayView($user, $request)) {
            return Response::denyAsNotFound();
        }

        return $this->access->may($user, $request, $action)
            ? Response::allow()
            : Response::deny((string) __('Este pedido não permite essa ação agora.'));
    }
}
