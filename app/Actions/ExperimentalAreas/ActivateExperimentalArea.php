<?php

namespace App\Actions\ExperimentalAreas;

use App\Models\CapabilityGrant;
use App\Models\ExperimentalAccessRequestStatus;
use App\Models\Organization;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Entitlements\Entitlements;
use App\Support\ExperimentalAreas\ExperimentalArea;
use App\Support\ExperimentalAreas\ExperimentalAreaActivation;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A ativação autónoma de uma área experimental (área em `self_service`): o DONO da conta pessoal
 * aceita as condições em vigor e fica, no mesmo passo e na MESMA transação, com a concessão da área
 * até à data comum de fim. Ou as duas coisas ficam gravadas, ou nenhuma.
 *
 * - Só com a área em `self_service` (e aberta: modo, data de fim e texto legal em vigor).
 * - Só quem pode aderir (`ExperimentalAreaActivation::AVAILABLE`): numa instituição decide a
 *   administração, e uma conta suspensa, a encerrar, bloqueada, com a área revogada ou com um pedido
 *   recusado pela plataforma (e por levantar) não ativa — até a administração levantar a restrição.
 * - Idempotente: com a área já ativa (um duplo clique, outro separador), devolve a concessão que já
 *   existe, sem nova aceitação. O bloqueio da organização serializa os dois cliques.
 * - Um pedido que tenha ficado pendente do modo `request` fecha-se como aprovado, ligado à concessão e
 *   à aceitação nova — mesmo que as condições tenham mudado desde o pedido: é esta aceitação que conta.
 *
 * Sem cartão, sem cobrança, sem mexer no plano nem no período experimental do Pro
 * (`GrantExperimentalAreaAccess`). Auditoria da organização, só com ids.
 */
class ActivateExperimentalArea
{
    /** Uma restrição da administração: não se diz qual, diz-se a quem recorrer. */
    public const RESTRICTED_MESSAGE = 'A ativação desta área não está disponível para esta conta. Se pensa que é um engano, contacte o suporte.';

    public function __construct(
        private ExperimentalAreaActivation $activation,
        private AcceptExperimentalAreaConditions $acceptConditions,
        private GrantExperimentalAreaAccess $grant,
        private AuditLog $audit,
        private CurrentOrganization $tenancy,
        private Entitlements $entitlements,
    ) {}

    public function handle(Organization $organization, User $user, ExperimentalArea $area): CapabilityGrant
    {
        if ($area->activation() !== ExperimentalArea::SELF_SERVICE) {
            throw ValidationException::withMessages(['area' => __('A ativação desta área não está disponível.')]);
        }

        return $this->tenancy->runFor($organization, fn (): CapabilityGrant => DB::transaction(function () use ($organization, $user, $area): CapabilityGrant {
            $locked = Organization::query()->whereKey($organization->getKey())->lockForUpdate()->firstOrFail();
            $this->entitlements->flush();

            if (! $user->owns($locked)) {
                throw ValidationException::withMessages(['area' => __('A experimentação desta área não está disponível para esta conta.')]);
            }

            // Já ativa (um duplo clique): a mesma concessão, sem nova aceitação.
            $existing = $area->grantsOf($locked)
                ->whereNull('revoked_at')
                ->where('starts_at', '<=', now())
                ->where('expires_at', '>', now())
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            // Lido DEPOIS do bloqueio da organização, que a recusa, o levantar da recusa, a revogação e
            // a aprovação também tomam primeiro: uma recusa gravada ao mesmo tempo já é vista aqui.
            if ($this->activation->status($locked, $user, $area) !== ExperimentalAreaActivation::AVAILABLE) {
                throw ValidationException::withMessages(['area' => ExperimentalAreaActivation::restriction($locked, $area) !== null
                    ? __(self::RESTRICTED_MESSAGE)
                    : __('A experimentação desta área não está disponível para esta conta.')]);
            }

            $acceptance = $this->acceptConditions->handle($locked, $user, $area);
            $grant = $this->grant->handle($locked, $area, $user);

            // O pendente do modo `request`, se ficou algum: aprovado pela própria ativação.
            $pending = RequestExperimentalAreaAccess::pendingFor($locked, $area);

            if ($pending !== null) {
                $pending->forceFill([
                    'status' => ExperimentalAccessRequestStatus::Approved,
                    'pending_module_key' => null,
                    'acceptance_id' => $acceptance->getKey(),
                    'capability_grant_id' => $grant->getKey(),
                    'decided_by' => null,
                    'decided_at' => now(),
                ])->save();

                $this->audit->record('experimental_area.request_self_activated', $pending, $user, 'Pedido pendente fechado pela ativação do próprio.', [
                    'organization_id' => $locked->getKey(),
                    'experimental_access_request_id' => $pending->getKey(),
                    'acceptance_id' => $acceptance->getKey(),
                    'capability_grant_id' => $grant->getKey(),
                    'module_key' => $area->key(),
                ]);
            }

            return $grant;
        }));
    }
}
