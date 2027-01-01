<?php

namespace App\Policies;

use App\Models\SubscriptionPayment;
use App\Models\User;

/**
 * Quem pode mexer no estado de um pagamento fora do fluxo de compra.
 *
 * SÓ O BACKOFFICE. Um pagamento não pertence a quem o pediu no sentido de o
 * poder alterar: o professor vê o seu pedido (`CheckoutController`, pela
 * autorização `subscribe` da organização) e nada mais. As ações sobre o estado
 * são da plataforma, e esta policy repete a fronteira do middleware
 * `platform-admin` junto da própria ação, para que um caminho futuro que a
 * chame sem passar pela rota não fique aberto.
 *
 * Se o pedido PODE ser marcado (pendente, sem dinheiro, sem subscrição) não se
 * decide aqui: é uma regra do domínio, verificada pela ação sobre a linha
 * bloqueada, e devolvida a quem marca como uma mensagem e não como um 403.
 */
class SubscriptionPaymentPolicy
{
    public function markInternalTest(User $user, SubscriptionPayment $payment): bool
    {
        return $user->isPlatformAdmin();
    }
}
