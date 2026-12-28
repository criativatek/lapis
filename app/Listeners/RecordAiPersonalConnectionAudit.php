<?php

namespace App\Listeners;

use App\Events\AiPersonalConnectionChanged;
use App\Services\Audit\AuditLog;
use App\Support\Tenancy\CurrentOrganization;

/** Regista na auditoria o ciclo de vida das ligações pessoais de IA, sem segredos. */
class RecordAiPersonalConnectionAudit
{
    public function __construct(
        protected AuditLog $audit,
        protected CurrentOrganization $currentOrganization,
    ) {}

    public function handle(AiPersonalConnectionChanged $changed): void
    {
        // O registo de auditoria é de uma organização: sem ela não há onde escrever.
        if (! $this->currentOrganization->isResolved()) {
            return;
        }

        $this->audit->record(
            $changed->event,
            $changed->connection,
            $changed->user,
            $changed->summary,
            ['provider' => $changed->connection->provider],
        );
    }
}
