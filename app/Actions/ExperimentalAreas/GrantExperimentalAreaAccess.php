<?php

namespace App\Actions\ExperimentalAreas;

use App\Models\CapabilityGrant;
use App\Models\CapabilityGrantSource;
use App\Models\Module;
use App\Models\Organization;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Entitlements\Entitlements;
use App\Support\ExperimentalAreas\ExperimentalArea;
use App\Support\ExperimentalAreas\ExperimentalAreaActivation;
use App\Support\ExperimentalAreas\ExperimentalAreaConditions;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A adesão a uma área experimental: uma concessão de capacidade como as outras (`source=direct`,
 * revogável, nunca apagada), com o motivo fixo da área e a data comum de fim como validade, seja
 * qual for o dia da adesão. Não cria nem altera subscrições, por isso não consome o período
 * experimental do Pro nem mexe em concessões ou códigos já existentes.
 *
 * Quem concede:
 * - o DONO da conta, só com a área em `self_service` E com a aceitação das condições em vigor já
 *   gravada (`ActivateExperimentalArea` grava-a na mesma transação);
 * - um administrador da plataforma, com a área em `request` ou `self_service` (aprovação de um
 *   pedido).
 *
 * Com a área em `off` ninguém concede. Chamam-na a aprovação de um pedido e a ativação autónoma.
 */
class GrantExperimentalAreaAccess
{
    public function __construct(
        private ExperimentalAreaActivation $activation,
        private AuditLog $audit,
        private CurrentOrganization $tenancy,
        private Entitlements $entitlements,
    ) {}

    public function handle(Organization $organization, ExperimentalArea $area, User $grantedBy): CapabilityGrant
    {
        $byPlatform = $grantedBy->is_platform_admin && ! $grantedBy->owns($organization);
        $allowedModes = $byPlatform
            ? [ExperimentalArea::REQUEST, ExperimentalArea::SELF_SERVICE]
            : [ExperimentalArea::SELF_SERVICE];

        // Só a plataforma ou o dono da conta: nem a resposta idempotente se dá a outra pessoa.
        if ((! $byPlatform && ! $grantedBy->owns($organization)) || ! in_array($area->activation(), $allowedModes, true)) {
            throw ValidationException::withMessages(['area' => __('A experimentação desta área não está disponível para esta conta.')]);
        }

        $grant = DB::transaction(function () use ($organization, $area, $grantedBy, $byPlatform): CapabilityGrant {
            // O bloqueio da organização serializa dois cliques (e a revogação): o segundo já a encontra ativa.
            $locked = Organization::query()->whereKey($organization->getKey())->lockForUpdate()->firstOrFail();
            $this->entitlements->flush();

            $existing = $area->grantsOf($locked)
                ->whereNull('revoked_at')
                ->where('starts_at', '<=', now())
                ->where('expires_at', '>', now())
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            // Pela plataforma vale o estado do dono; pelo próprio, quem pede tem de ser o dono. Uma
            // recusa anterior não impede a plataforma de aprovar (é uma das formas de a levantar), mas
            // impede o próprio de ativar.
            $teacher = $byPlatform ? $locked->owner : $grantedBy;
            $endsAt = $area->endsAt($locked->timezone);

            if ($teacher === null || $endsAt === null
                || $this->activation->status($locked, $teacher, $area, grantedByPlatform: $byPlatform) !== ExperimentalAreaActivation::AVAILABLE) {
                throw ValidationException::withMessages(['area' => __('A experimentação desta área não está disponível para esta conta.')]);
            }

            // Pelo próprio, só com a aceitação das condições em vigor (versão, data de fim e texto),
            // desta pessoa e nesta organização. Pela plataforma, a aceitação verifica-se no pedido
            // (`DecideExperimentalAccessRequest`).
            if (! $byPlatform) {
                $acceptance = ExperimentalAreaConditions::currentAcceptance($locked, $grantedBy, $area);

                if ($acceptance === null || ! ExperimentalAreaConditions::isCurrent($locked, $acceptance->getKey(), $area)) {
                    throw ValidationException::withMessages(['accept' => __('Para ativar, é preciso aceitar as condições em vigor.')]);
                }
            }

            $grant = new CapabilityGrant;
            $grant->forceFill([
                'organization_id' => $locked->getKey(),
                'source' => CapabilityGrantSource::Direct,
                'capability_voucher_id' => null,
                'granted_by' => $grantedBy->getKey(),
                'reason' => $area->grantReason(),
                'starts_at' => now(),
                // Sem microssegundos: o MySQL arredondá-los-ia para o dia seguinte.
                'expires_at' => $endsAt->startOfSecond(),
            ]);
            $grant->save();
            $grant->modules()->attach(Module::query()->where('key', $area->moduleKey())->firstOrFail()->getKey());

            $properties = [
                'organization_id' => $locked->getKey(),
                'capability_grant_id' => $grant->getKey(),
                'module_key' => $area->moduleKey(),
                'expires_at' => $grant->expires_at->toIso8601String(),
            ];

            if ($byPlatform) {
                $this->audit->recordPlatform('experimental_area.granted', $grantedBy, 'Área experimental concedida pela plataforma.', $properties);
            } else {
                $this->tenancy->runFor($locked, fn () => $this->audit->record('experimental_area.activated', $grant, $grantedBy, 'Área experimental ativada pelo próprio.', $properties));
            }

            return $grant;
        });

        $this->entitlements->flush();

        return $grant;
    }
}
