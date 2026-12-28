<?php

namespace App\Services\Ai\Personal;

use App\Models\AiPersonalConnection;
use App\Models\AiUsageEvent;
use App\Models\Organization;
use App\Models\User;
use App\Services\Ai\AiUnavailable;
use App\Services\Ai\Budget\AiFundingSource;
use App\Services\Ai\Gateway\AiAsk;
use App\Support\Entitlements\Entitlements;

/**
 * QUEM PAGA este pedido (ADR-0024). Determinístico e sem rede.
 *
 * A ESCOLHA É SÓ DA PESSOA: a que fez neste pedido, ou a predefinição que
 * guardou. Uma falha — chave recusada, ligação suspensa, sem créditos, orçamento
 * da plataforma esgotado — NUNCA muda o pagador: a via pessoal que não pode ser
 * usada recusa, e a via da plataforma nunca cai na ligação pessoal.
 */
class AiFundingResolver
{
    public function __construct(
        protected PersonalAi $personal,
        protected AiDataPolicy $policy,
        protected Entitlements $entitlements,
    ) {}

    /**
     * Se este pedido é para pagar com a ligação pessoal (ainda sem dizer se pode).
     *
     * A escolha feita NO pedido vale; sem ela, vale a predefinição guardada, mesmo
     * que a via pessoal não seja permitida aqui: nesse caso `resolve()` recusa.
     */
    public function isPersonal(?AiFundingSource $chosen, User $user): bool
    {
        if ($chosen !== null) {
            return $chosen === AiFundingSource::Personal;
        }

        return AiPersonalConnection::currentFor($user)?->is_default_funding === true;
    }

    /**
     * A ligação e o modelo com que o pedido pode seguir, ou a recusa.
     *
     * @throws AiUnavailable
     */
    public function resolve(Organization $organization, User $user, ?AiAsk $ask = null): AiFundingDecision
    {
        // Se é a predefinição guardada que manda, a recusa diz como a mudar.
        $byPreference = $ask?->funding === null && $ask?->personalConnectionId === null;

        if (! $this->personal->enabled()) {
            throw AiUnavailable::personal($byPreference ? 'personal_preference_unavailable' : 'personal_disabled');
        }

        // A credencial é do próprio: um técnico dentro da conta não a gasta.
        if (session()->has('impersonator_id')) {
            throw AiUnavailable::supportSession();
        }

        if (! $this->entitlements->allowsFor($organization, PersonalAi::MODULE)) {
            throw AiUnavailable::personal(match (true) {
                $byPreference => 'personal_preference_unavailable',
                $this->entitlements->isSwitchedOffFor($organization, PersonalAi::MODULE) => 'personal_disallowed_by_organization',
                default => 'personal_not_entitled',
            });
        }

        if ($ask !== null && ! $this->policy->allows($ask->useCase, $ask->class)) {
            throw AiUnavailable::personal('data_policy');
        }

        // Um trabalho em fila traz a ligação com que foi criado: tem de ser a do
        // próprio e continuar em uso.
        $connection = $ask?->personalConnectionId !== null
            ? AiPersonalConnection::query()->ownedBy($user)->find($ask->personalConnectionId)
            : AiPersonalConnection::currentFor($user);

        if ($connection === null || ! $connection->isUsable()) {
            throw AiUnavailable::personal('connection_invalid');
        }

        $model = $this->personal->model($connection->default_model);

        if (! $this->personal->providerEnabled($connection->provider) || $model === null) {
            throw AiUnavailable::personal('provider_not_approved');
        }

        if ($this->capReached($connection, $user)) {
            throw AiUnavailable::personal('personal_cap_reached');
        }

        return new AiFundingDecision($connection, $model);
    }

    /** O teto mensal que a pessoa definiu, sobre o custo que o fornecedor comunicou. */
    public function capReached(AiPersonalConnection $connection, User $user): bool
    {
        if ($connection->personal_monthly_cap_micros === null) {
            return false;
        }

        $spent = (int) AiUsageEvent::query()
            ->where('user_id', $user->getKey())
            ->where('funding_source', AiUsageEvent::FUNDING_PERSONAL)
            ->where('created_at', '>=', now()->startOfMonth())
            ->sum('reported_cost_micros');

        return $spent >= $connection->personal_monthly_cap_micros;
    }
}
