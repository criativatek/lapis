<?php

namespace App\Support\ExperimentalAreas;

use App\Actions\ExperimentalAreas\RequestExperimentalAreaAccess;
use App\Models\ExperimentalAccessRequestStatus;
use App\Models\Organization;
use App\Models\User;

/**
 * O que o professor vê sobre o acesso experimental a uma área, no ecrã do pedido e no ecrã de área
 * indisponível: se pode pedir, o estado do último pedido e até quando vai a experimentação. Só ids e
 * estados — nada de texto livre.
 */
final class ExperimentalAreaRequestState
{
    public function __construct(private ExperimentalAreaActivation $activation) {}

    /**
     * @return array{key: string, name: string, requestUrl: string, conditionsUrl: string, areaUrl: string, status: string, canRequest: bool, until: string|null, request: array{status: string, statusLabel: string, createdAt: string, decidedAt: string|null}|null}
     */
    public function for(Organization $organization, User $user, ExperimentalArea $area): array
    {
        $status = $this->activation->status($organization, $user, $area);
        $latest = RequestExperimentalAreaAccess::latestFor($organization, $area);
        $timezone = $organization->timezone;
        $pending = $latest?->status === ExperimentalAccessRequestStatus::Pending;

        return [
            'key' => $area->key(),
            'name' => ExperimentalAreaPages::name($area),
            'requestUrl' => ExperimentalAreaPages::requestUrl($area),
            'conditionsUrl' => ExperimentalAreaPages::conditionsUrl($area),
            'areaUrl' => ExperimentalAreaPages::areaUrl($area),
            'status' => $status,
            'canRequest' => $status === ExperimentalAreaActivation::AVAILABLE && ! $pending && $area->activation() === ExperimentalArea::REQUEST,
            'until' => ExperimentalAreaConditions::until($area, $timezone),
            'request' => $latest === null ? null : [
                'status' => $latest->status->value,
                'statusLabel' => $latest->status->label(),
                'createdAt' => $latest->created_at->setTimezone($timezone)->format('d/m/Y'),
                'decidedAt' => $latest->decided_at?->setTimezone($timezone)->format('d/m/Y'),
            ],
        ];
    }
}
