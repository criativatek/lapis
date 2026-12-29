<?php

namespace App\Support\ExperimentalAreas;

use App\Models\ExperimentalAccessRequest;
use App\Models\ExperimentalAreaConditionAcceptance;
use App\Models\Organization;
use App\Models\User;

/**
 * O que a exportação pessoal leva sobre as áreas experimentais: os pedidos de acesso e as
 * aceitações das condições DESTA pessoa nesta organização. Só metadados (área, datas, versão,
 * estado) — os pedidos não têm texto livre, e o texto das condições é público.
 */
final class ExperimentalAreaRecords
{
    /** @var list<string> */
    public const HEADER = ['registo', 'area', 'data', 'versao_das_condicoes', 'fim_da_experimentacao_aceite', 'estado', 'decidido_em'];

    /**
     * @return list<list<string>>
     */
    public function rowsFor(Organization $organization, User $user): array
    {
        $timezone = $organization->timezone;
        $name = fn (string $key): string => ($area = ExperimentalAreas::find($key)) !== null ? ExperimentalAreaPages::name($area) : $key;

        $acceptances = ExperimentalAreaConditionAcceptance::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('user_id', $user->getKey())
            ->orderBy('id')
            ->get()
            ->map(fn (ExperimentalAreaConditionAcceptance $acceptance): array => [
                'Aceitação das condições',
                $name($acceptance->module_key),
                $acceptance->accepted_at->setTimezone($timezone)->format('Y-m-d H:i'),
                $acceptance->version,
                (string) $acceptance->conditions_until,
                '',
                '',
            ]);

        $requests = ExperimentalAccessRequest::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('user_id', $user->getKey())
            ->orderBy('id')
            ->get()
            ->map(fn (ExperimentalAccessRequest $request): array => [
                'Pedido de acesso experimental',
                $name($request->module_key),
                $request->created_at->setTimezone($timezone)->format('Y-m-d H:i'),
                '',
                '',
                $request->status->label(),
                (string) $request->decided_at?->setTimezone($timezone)->format('Y-m-d H:i'),
            ]);

        return [...$acceptances->all(), ...$requests->all()];
    }
}
