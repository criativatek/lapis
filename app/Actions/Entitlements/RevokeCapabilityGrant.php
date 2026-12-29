<?php

namespace App\Actions\Entitlements;

use App\Models\CapabilityGrant;
use App\Models\Organization;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Entitlements\Entitlements;
use App\Support\ExperimentalAreas\ExperimentalAreas;
use App\Support\HigherEducation\Activation;
use Illuminate\Support\Facades\DB;

/**
 * REVOGAR = terminar já. A atribuição fica marcada (nunca se apaga, ADR-0015) e,
 * para que «terminar já» seja verdade, as RENOVAÇÕES AGENDADAS das mesmas
 * capacidades (atribuições não revogadas, desta organização, com exatamente o
 * mesmo conjunto, que ainda não começaram) são revogadas com ela — cada uma com
 * o seu evento de auditoria. Atribuições já em vigor com outras capacidades não
 * se tocam. Exceção: as que partilham o motivo fixo de uma ativação autónoma do
 * Superior ou de uma área experimental terminam todas juntas, nessa organização.
 */
class RevokeCapabilityGrant
{
    public function __construct(private AuditLog $audit, private Entitlements $entitlements) {}

    public function handle(CapabilityGrant $grant, User $operator): CapabilityGrant
    {
        if (! $operator->is_platform_admin) {
            abort(403);
        }
        DB::transaction(function () use ($grant, $operator): void {
            // O bloqueio da organização serializa a revogação com a ativação e o prolongamento:
            // nenhum deles cria uma concessão entre a leitura das «outras» e a sua revogação.
            Organization::query()->whereKey($grant->organization_id)->lockForUpdate()->first();

            $current = CapabilityGrant::query()->withoutGlobalScope('organization')->whereKey($grant->getKey())->lockForUpdate()->firstOrFail();
            if ($current->revoked_at !== null) {
                return;
            }

            $this->revoke($grant, $operator);

            foreach ($this->scheduledRenewalsOf($grant) as $renewal) {
                $this->revoke($renewal, $operator);
            }

            // Os prolongamentos da ativação autónoma (e as concessões de uma área experimental)
            // sobrepõem-se ao original: revogar uma termina-as todas, senão o acesso continuava pela outra.
            foreach ($this->otherSelfActivationsOf($grant) as $other) {
                if ($other->newQueryWithoutScopes()->whereKey($other->getKey())->value('revoked_at') === null) {
                    $this->revoke($other, $operator);
                }
            }
        });

        $this->entitlements->flush();

        return $grant;
    }

    private function revoke(CapabilityGrant $grant, User $operator): void
    {
        $grant->forceFill(['revoked_at' => now(), 'revoked_by' => $operator->getKey()])->save();
        $this->audit->recordPlatform('capability.grant_revoked', $operator, 'Atribuição temporária revogada.', ['organization_id' => $grant->organization_id, 'capability_grant_id' => $grant->getKey()]);
    }

    /**
     * @return list<CapabilityGrant>
     */
    private function otherSelfActivationsOf(CapabilityGrant $grant): array
    {
        // A ativação autónoma do Superior e as concessões de uma área experimental: as outras com o
        // MESMO motivo terminam também. Uma concessão manual (outro motivo) nunca se toca.
        // Numa área, só as concessões do módulo da área: um motivo igual noutro módulo não é dela.
        $area = ExperimentalAreas::forGrantReason($grant->reason);

        if ($grant->reason !== Activation::GRANT_REASON && $area === null) {
            return [];
        }

        if ($area !== null && ! $grant->modules()->where('key', $area->moduleKey())->exists()) {
            return [];
        }

        return array_values(CapabilityGrant::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $grant->organization_id)
            ->where('reason', $grant->reason)
            ->when($area !== null, fn ($query) => $query->whereHas('modules', fn ($modules) => $modules->where('key', $area?->moduleKey())))
            ->whereKeyNot($grant->getKey())
            ->whereNull('revoked_at')
            ->get()
            ->all());
    }

    /**
     * @return list<CapabilityGrant>
     */
    private function scheduledRenewalsOf(CapabilityGrant $grant): array
    {
        $moduleIds = array_map('intval', $grant->modules()->pluck('modules.id')->all());
        sort($moduleIds);

        return array_values(CapabilityGrant::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $grant->organization_id)
            ->whereKeyNot($grant->getKey())
            ->whereNull('revoked_at')
            ->where('starts_at', '>', now())
            ->with('modules:id')
            ->get()
            ->filter(function (CapabilityGrant $other) use ($moduleIds): bool {
                $ids = array_map('intval', $other->modules->modelKeys());
                sort($ids);

                return $ids === $moduleIds;
            })
            ->all());
    }
}
