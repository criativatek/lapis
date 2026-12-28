<?php

namespace App\Support\Ai;

use App\Services\Ai\Budget\AiBudgetAlerts;
use App\Services\Audit\AuditLog;

/** Budget alerts written to the platform's audit trail. */
class AuditedAiBudgetAlerts implements AiBudgetAlerts
{
    public function __construct(protected AuditLog $audit) {}

    public function thresholdReached(string $month, int $threshold): void
    {
        $this->audit->recordPlatformWithoutCauser(
            'ai.budget_alert',
            summary: "Orçamento global de IA: atingidos {$threshold} % da capacidade do mês.",
            properties: ['month' => $month, 'threshold' => $threshold],
        );
    }

    public function exemptThresholdReached(string $month, int $multiple): void
    {
        $this->audit->recordPlatformWithoutCauser(
            'ai.budget_exempt_alert',
            summary: "Consumo de IA das contas de administração: atingido {$multiple}× o limiar mensal. Aviso informativo.",
            properties: ['month' => $month, 'multiple' => $multiple],
        );
    }

    public function refusing(string $month): void
    {
        $this->audit->recordPlatformWithoutCauser(
            'ai.budget_refusing',
            summary: 'Orçamento global de IA: há pedidos a ser recusados por falta de saldo.',
            properties: ['month' => $month],
        );
    }
}
