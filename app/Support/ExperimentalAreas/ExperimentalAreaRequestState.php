<?php

namespace App\Support\ExperimentalAreas;

use App\Actions\ExperimentalAreas\RequestExperimentalAreaAccess;
use App\Models\ExperimentalAccessRequestStatus;
use App\Models\Organization;
use App\Models\User;
use App\Support\Entitlements\AccessState;
use App\Support\Entitlements\Entitlements;

/**
 * O que o professor vê sobre o acesso experimental a uma área, no ecrã do pedido e no ecrã de área
 * indisponível: se pode pedir, o estado do último pedido e até quando vai a experimentação. Só ids e
 * estados — nada de texto livre.
 */
final class ExperimentalAreaRequestState
{
    public function __construct(private ExperimentalAreaActivation $activation, private Entitlements $entitlements) {}

    /**
     * Se esta pessoa tem alguma história com a área nesta organização (pedido, aceitação ou concessão
     * da área): mesmo com a área desligada, continua a poder ver em que ponto ficou.
     */
    public static function hasHistory(Organization $organization, User $user, ExperimentalArea $area): bool
    {
        return RequestExperimentalAreaAccess::latestFor($organization, $area) !== null
            || ExperimentalAreaConditions::everAccepted($organization, $user, $area)
            || $area->grantsOf($organization)->exists();
    }

    /**
     * @return array{key: string, name: string, requestUrl: string, conditionsUrl: string, conditionsAvailable: bool, areaUrl: string, status: string, canRequest: bool, needsNewAcceptance: bool, otherAccess: bool, until: string|null, accessUntil: string|null, request: array{status: string, statusLabel: string, createdAt: string, decidedAt: string|null}|null}
     */
    public function for(Organization $organization, User $user, ExperimentalArea $area): array
    {
        $status = $this->activation->status($organization, $user, $area);

        // Uma concessão em vigor não vence um bloqueio da administração: a área não abre.
        if ($status === ExperimentalAreaActivation::ACTIVE && ExperimentalAreaActivation::disabledByAdministration($organization, $area)) {
            $status = ExperimentalAreaActivation::UNAVAILABLE;
        }

        $latest = RequestExperimentalAreaAccess::latestFor($organization, $area);
        $timezone = $organization->timezone;
        $pending = $latest?->status === ExperimentalAccessRequestStatus::Pending;
        // As condições mudaram depois do pedido: pede-se nova aceitação no mesmo pedido.
        $needsNewAcceptance = $pending && ! ExperimentalAreaConditions::isCurrent($organization, $latest->acceptance_id, $area);

        // Com a área ativa, a data que conta é a da concessão (a última em vigor), não a da configuração.
        $accessUntil = null;

        if ($status === ExperimentalAreaActivation::ACTIVE) {
            $latestGrant = $area->grantsOf($organization)->whereNull('revoked_at')->where('starts_at', '<=', now())->where('expires_at', '>', now())->orderByDesc('expires_at')->first();
            $accessUntil = $latestGrant?->expires_at->setTimezone($timezone)->format('d/m/Y');
        }

        // Já tem a área por outra via (uma concessão manual de piloto, uma exceção ou o plano).
        $otherAccess = $status !== ExperimentalAreaActivation::ACTIVE
            && $this->entitlements->accessStateFor($organization, $area->moduleKey()) === AccessState::Allowed;

        return [
            'key' => $area->key(),
            'name' => ExperimentalAreaPages::name($area),
            'requestUrl' => ExperimentalAreaPages::requestUrl($area),
            'conditionsUrl' => ExperimentalAreaPages::conditionsUrl($area),
            'conditionsAvailable' => ExperimentalAreaConditions::published($area) || ExperimentalAreaConditions::everAccepted($organization, $user, $area),
            'areaUrl' => ExperimentalAreaPages::areaUrl($area),
            'status' => $status,
            'canRequest' => $status === ExperimentalAreaActivation::AVAILABLE && (! $pending || $needsNewAcceptance) && $area->activation() === ExperimentalArea::REQUEST,
            'needsNewAcceptance' => $needsNewAcceptance,
            'otherAccess' => $otherAccess,
            'until' => ExperimentalAreaConditions::until($area, $timezone),
            'accessUntil' => $accessUntil,
            'request' => $latest === null ? null : [
                'status' => $latest->status->value,
                'statusLabel' => $latest->status->label(),
                'createdAt' => $latest->created_at->setTimezone($timezone)->format('d/m/Y'),
                'decidedAt' => $latest->decided_at?->setTimezone($timezone)->format('d/m/Y'),
            ],
        ];
    }
}
