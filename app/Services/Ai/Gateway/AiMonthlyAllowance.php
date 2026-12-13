<?php

namespace App\Services\Ai\Gateway;

use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;

/**
 * O que um professor vê da sua quota mensal de IA: uma percentagem, nunca
 * tokens, custos ou modelos. A da própria pessoa, na conta em que está.
 */
class AiMonthlyAllowance
{
    public function __construct(
        protected AiGateway $gateway,
        protected AiQuota $quota,
        protected CurrentOrganization $currentOrganization,
    ) {}

    /** Null quando não há teto ou quando nenhuma funcionalidade de IA está disponível. */
    public function percentUsed(User $user): ?int
    {
        foreach (AiCapability::metered() as $capability) {
            if ($this->gateway->isAvailable($capability)) {
                return $this->quota->userMonthlyPercentageUsed($this->currentOrganization->get(), $user);
            }
        }

        return null;
    }
}
