<?php

namespace App\Actions\Entitlements;

use App\Models\CapabilityGrant;
use App\Models\CapabilityGrantSource;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Entitlements\Entitlements;
use App\Support\Entitlements\ExperimentalCapabilities;
use App\Support\ExperimentalAreas\ExperimentalAreas;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * RENOVAR uma atribuição temporária (decisão de 2026-12-09): prolonga-a A PARTIR
 * DO FIM ATUAL, por mais N dias (90 por omissão, a duração indicativa de uma
 * concessão experimental).
 *
 * Uma atribuição é IMUTÁVEL exceto na revogação (ADR-0015), por isso renovar não
 * mexe na que existe: cria uma NOVA atribuição direta, com as mesmas
 * capacidades, que começa onde a cobertura dessas capacidades acaba — o fim mais
 * tardio entre as atribuições não revogadas da organização com o mesmo conjunto
 * de capacidades (uma renovação já agendada incluída), ou agora, se já
 * expiraram todas. Atribuições sobrepostas somam (ADR-0015), por isso não há
 * buracos nem duplicação de acesso. Auditado como as restantes.
 *
 * Uma atribuição REVOGADA não se renova: revogar foi uma decisão; volta-se a
 * atribuir, com motivo.
 */
class RenewCapabilityGrant
{
    public function __construct(private AuditLog $audit, private Entitlements $entitlements) {}

    public function handle(CapabilityGrant $grant, User $operator, ?int $durationDays = null): CapabilityGrant
    {
        if (! $operator->is_platform_admin) {
            abort(403);
        }

        if ($grant->revoked_at !== null) {
            throw ValidationException::withMessages(['grant' => __('Uma atribuição revogada não se renova: atribua de novo, com motivo.')]);
        }

        $durationDays ??= ExperimentalCapabilities::DEFAULT_DAYS;

        if ($durationDays < 1 || $durationDays > 3650) {
            throw ValidationException::withMessages(['duration_days' => __('Indique uma duração válida.')]);
        }

        $grant->loadMissing('modules');
        $moduleIds = array_map('intval', $grant->modules->modelKeys());
        sort($moduleIds);

        $renewal = DB::transaction(function () use ($grant, $operator, $durationDays, $moduleIds): CapabilityGrant {
            $now = Carbon::now();
            $startsAt = $this->coverageEnd($grant, $moduleIds);
            $startsAt = $startsAt->greaterThan($now) ? $startsAt : $now;

            $renewal = new CapabilityGrant;
            $renewal->forceFill([
                'organization_id' => $grant->organization_id,
                'source' => CapabilityGrantSource::Direct,
                'capability_voucher_id' => null,
                'granted_by' => $operator->getKey(),
                // Uma concessão de área experimental mantém o motivo fixo da área: é ele que a
                // reconhece (revogação conjunta, consulta depois do fim, estado da adesão).
                'reason' => ExperimentalAreas::forGrantReason($grant->reason) !== null
                    ? $grant->reason
                    : mb_substr('Renovação: '.($grant->reason ?? 'atribuição temporária'), 0, 500),
                'starts_at' => $startsAt,
                'expires_at' => ExperimentalCapabilities::expiresAt($grant->modules->pluck('key')->all(), $startsAt, $durationDays),
            ]);
            $renewal->save();
            $renewal->modules()->attach($moduleIds);

            return $renewal;
        });

        $this->entitlements->flush();
        $this->audit->recordPlatform('capability.grant_renewed', $operator, 'Atribuição temporária renovada.', [
            'organization_id' => $grant->organization_id,
            'capability_grant_id' => $renewal->getKey(),
            'renewed_grant_id' => $grant->getKey(),
            'duration_days' => $durationDays,
        ]);

        return $renewal;
    }

    /**
     * O fim mais tardio das atribuições não revogadas desta organização com
     * EXATAMENTE as mesmas capacidades.
     *
     * @param  list<int>  $moduleIds
     */
    private function coverageEnd(CapabilityGrant $grant, array $moduleIds): Carbon
    {
        $end = Carbon::parse($grant->expires_at);

        CapabilityGrant::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $grant->organization_id)
            ->whereNull('revoked_at')
            ->where('expires_at', '>', $end)
            ->with('modules:id')
            ->get()
            ->each(function (CapabilityGrant $other) use ($moduleIds, &$end): void {
                $ids = array_map('intval', $other->modules->modelKeys());
                sort($ids);

                if ($ids === $moduleIds && $other->expires_at->greaterThan($end)) {
                    $end = Carbon::parse($other->expires_at);
                }
            });

        return $end;
    }
}
