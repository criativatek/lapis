<?php

namespace App\Support\Commercial;

use App\Actions\Commercial\RequestBankTransferPayment;
use App\Models\PaymentStatus;
use App\Models\SubscriptionPayment;
use App\Support\InternalDemo\InternalDemo;
use App\Support\PilotSandbox\PilotSandbox;
use Illuminate\Database\Eloquent\Collection;

/**
 * Os pedidos de transferência por confirmar — a fonte única dos alertas do Backoffice.
 *
 * DUAS LISTAS, E NENHUMA INCLUI TESTES. Um pedido marcado como teste interno
 * deixou de estar pendente (`PaymentStatus::InternalTest`), por isso não chega a
 * nenhuma das duas; um pedido anulado ou já confirmado também não.
 *
 *  - **`awaiting()`** — pendentes e dentro do prazo. É o alerta: «há dinheiro que
 *    pode estar a entrar e alguém tem de ver o extrato».
 *  - **`expired()`** — pendentes com o prazo já passado. Deixaram de ser alerta
 *    (os dados que o comprador tem já não valem), mas continuam confirmáveis: um
 *    pagamento que chegue tarde regulariza-se na ficha da conta, com aviso. Esta
 *    lista é o sítio onde se encontra a referência quando isso acontece.
 *
 * O prazo lê-se do pedido (`SubscriptionPayment::transferExpiresAt()`), e é por
 * isso que a divisão é feita aqui e não em SQL: os pedidos anteriores à coluna
 * `expires_at` guardam o prazo só em `metadata`, e não se reescrevem. São poucas
 * linhas — os pedidos pendentes de transferência — e a consulta é só uma.
 */
class PendingTransferRequests
{
    /** @return Collection<int, SubscriptionPayment> */
    public function awaiting(): Collection
    {
        return $this->pending()->reject(fn (SubscriptionPayment $payment): bool => $payment->transferWindowExpired())->values();
    }

    /** @return Collection<int, SubscriptionPayment> */
    public function expired(): Collection
    {
        return $this->pending()
            ->filter(fn (SubscriptionPayment $payment): bool => $payment->transferWindowExpired())
            ->sortByDesc(fn (SubscriptionPayment $payment): int => (int) $payment->transferExpiresAt()?->getTimestamp())
            ->values();
    }

    /** @return Collection<int, SubscriptionPayment> */
    protected function pending(): Collection
    {
        return SubscriptionPayment::query()
            ->withoutGlobalScope('organization')
            ->where('status', PaymentStatus::Pending)
            ->where('provider', RequestBankTransferPayment::PROVIDER)
            // Nem os da conta de demonstração interna, que não é carteira (`InternalDemo`).
            ->whereNotIn('organization_id', PilotSandbox::excludedOrganizationIds())
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }
}
