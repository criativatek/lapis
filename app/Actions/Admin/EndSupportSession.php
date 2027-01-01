<?php

namespace App\Actions\Admin;

use App\Models\Organization;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Str;

/**
 * Termina a sessão de suporte técnico guardada na sessão do navegador e audita
 * o fim, em nome do técnico, na organização onde o início foi auditado. Usado
 * por «Terminar acesso» e por «Terminar sessão» dentro de uma sessão de suporte.
 *
 * FALHA FECHADA: a marca da sessão de suporte só sai da sessão depois de o fim
 * ficar gravado. Se a gravação falhar, a sessão continua marcada como sessão de
 * suporte, com todas as suas restrições.
 *
 * A confirmação da palavra-passe é sempre esquecida: nunca passa de uma conta
 * para a outra.
 */
class EndSupportSession
{
    /** As chaves que marcam a sessão de suporte (ver AdminImpersonateController::start()). */
    public const SESSION_KEYS = ['impersonator_id', 'support_access_id', 'support_organization_id'];

    public function __construct(
        protected AuditLog $audit,
        protected CurrentOrganization $currentOrganization,
    ) {}

    /**
     * Audita o fim e retira a marca da sessão de suporte.
     *
     * @param  string|null  $endedBy  como terminou, quando não foi por «Terminar acesso»
     * @return User|null o técnico, ou null quando não havia sessão de suporte ou o técnico já não existe
     */
    public function end(Session $session, ?User $impersonated, ?string $endedBy = null): ?User
    {
        $technician = $this->auditEnd($session, $impersonated, $endedBy);

        $session->forget([...self::SESSION_KEYS, 'auth.password_confirmed_at']);

        return $technician;
    }

    /**
     * Só audita o fim; a marca fica. Para quem a retira por outra via — o
     * `logout`, que invalida a sessão inteira depois disto. Se alguma coisa
     * falhar pelo caminho, a sessão continua marcada como sessão de suporte.
     *
     * @return User|null o técnico, ou null quando não havia sessão de suporte ou o técnico já não existe
     */
    public function auditEnd(Session $session, ?User $impersonated, ?string $endedBy = null): ?User
    {
        $impersonatorId = $session->get('impersonator_id');

        if ($impersonatorId === null) {
            return null;
        }

        $technician = User::query()->whereKey($impersonatorId)->first();
        $organization = $this->organizationOf($session, $impersonated);

        if ($technician !== null && $organization !== null) {
            $properties = ['support_access_id' => $session->get('support_access_id')];

            if ($endedBy !== null) {
                $properties['ended_by'] = $endedBy;
            }

            $this->record($organization, $technician, self::summary('Acesso técnico terminado à conta', $impersonated?->email), $properties);
        }

        return $technician;
    }

    /** O resumo da auditoria cabe sempre na coluna (`audit_events.summary`, 255). */
    public static function summary(string $prefix, ?string $email): string
    {
        return Str::limit("{$prefix} ".($email ?? 'conta removida').'.', 252);
    }

    protected function organizationOf(Session $session, ?User $impersonated): ?Organization
    {
        $organizationId = $session->get('support_organization_id');

        $organization = $organizationId === null
            ? null
            : Organization::query()->whereKey($organizationId)->first();

        return $organization ?? $impersonated?->personalOrganization();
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
