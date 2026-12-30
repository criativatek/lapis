<?php

namespace App\Actions\Admin;

use App\Models\Organization;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Contracts\Session\Session;

/**
 * Termina a sessão de suporte técnico guardada na sessão do navegador e audita
 * o fim, em nome do técnico. Usado por «Terminar acesso» e por «Terminar
 * sessão» dentro de uma sessão de suporte.
 *
 * A confirmação da palavra-passe é sempre esquecida: nunca passa de uma conta
 * para a outra.
 */
class EndSupportSession
{
    public function __construct(
        protected AuditLog $audit,
        protected CurrentOrganization $currentOrganization,
    ) {}

    /**
     * @param  string|null  $endedBy  como terminou, quando não foi por «Terminar acesso»
     * @return User|null o técnico, ou null quando não havia sessão de suporte
     */
    public function end(Session $session, ?User $impersonated, ?string $endedBy = null): ?User
    {
        $impersonatorId = $session->pull('impersonator_id');
        $accessId = $session->pull('support_access_id');
        $session->forget('auth.password_confirmed_at');

        if ($impersonatorId === null) {
            return null;
        }

        $technician = User::query()->whereKey($impersonatorId)->first();
        $organization = $impersonated?->personalOrganization();

        if ($technician !== null && $impersonated !== null && $organization !== null) {
            $properties = ['support_access_id' => $accessId];

            if ($endedBy !== null) {
                $properties['ended_by'] = $endedBy;
            }

            $this->record($organization, $technician, "Impersonação terminada de {$impersonated->email}.", $properties);
        }

        return $technician;
    }

    /** @param  array<string, mixed>  $properties */
    protected function record(Organization $organization, User $technician, string $summary, array $properties): void
    {
        $this->currentOrganization->runFor(
            $organization,
            fn () => $this->audit->record(
                'admin.impersonation_stopped',
                $organization,
                causer: $technician,
                summary: $summary,
                properties: $properties,
            ),
        );
    }
}
