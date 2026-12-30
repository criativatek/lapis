<?php

namespace App\Actions\ExperimentalAreas;

use App\Models\ExperimentalAccessRequest;
use App\Models\ExperimentalAccessRequestStatus;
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
 * O pedido de acesso a uma área experimental (área em `request`): o DONO da conta pessoal aceita as
 * condições em vigor e, no mesmo passo, fica com um pedido pendente que a plataforma decide.
 *
 * - Só com a área em `request`; com `off` (ou `self_service`) ninguém pede.
 * - Só quem pode aderir (`ExperimentalAreaActivation::AVAILABLE`): numa instituição decide a
 *   administração, e uma conta suspensa, a encerrar, bloqueada ou com a área revogada não pede.
 * - Um só pedido pendente por organização e área: o bloqueio da organização serializa dois cliques,
 *   e a unicidade na base de dados fica como última defesa.
 * - Sem texto livre e sem emails: o estado vê-se na aplicação.
 */
class RequestExperimentalAreaAccess
{
    public function __construct(
        private ExperimentalAreaActivation $activation,
        private AcceptExperimentalAreaConditions $acceptConditions,
        private AuditLog $audit,
        private CurrentOrganization $tenancy,
        private Entitlements $entitlements,
    ) {}

    public function handle(Organization $organization, User $user, ExperimentalArea $area): ExperimentalAccessRequest
    {
        if ($area->activation() !== ExperimentalArea::REQUEST) {
            throw ValidationException::withMessages(['area' => __('Os pedidos de acesso a esta área não estão abertos.')]);
        }

        return $this->tenancy->runFor($organization, fn (): ExperimentalAccessRequest => DB::transaction(function () use ($organization, $user, $area): ExperimentalAccessRequest {
            $locked = Organization::query()->whereKey($organization->getKey())->lockForUpdate()->firstOrFail();
            $this->entitlements->flush();

            // Sem bloqueio próprio: o da organização já serializa os pedidos desta conta, e um
            // `FOR UPDATE` sobre um pendente que não existe bloquearia o intervalo do índice em MySQL —
            // e, com ele, os pedidos de outras organizações.
            $pending = self::pendingFor($locked, $area);

            if ($pending !== null && ExperimentalAreaConditions::isCurrent($locked, $pending->acceptance_id, $area)) {
                throw ValidationException::withMessages(['area' => __('Já tem um pedido pendente para esta área. A resposta aparece nesta página e em Configurações › Plano.')]);
            }

            if ($this->activation->status($locked, $user, $area) !== ExperimentalAreaActivation::AVAILABLE) {
                throw ValidationException::withMessages(['area' => __('A experimentação desta área não está disponível para esta conta.')]);
            }

            $acceptance = $this->acceptConditions->handle($locked, $user, $area);

            // As condições mudaram depois do pedido: o mesmo pedido pendente passa a ter a aceitação nova
            // (continua a ser um só pendente, e a plataforma só aprova o que foi aceite na versão em vigor).
            if ($pending !== null) {
                $pending->forceFill(['acceptance_id' => $acceptance->getKey()])->save();

                $this->audit->record('experimental_area.request_reaccepted', $pending, $user, 'Condições atuais aceites para um pedido pendente.', [
                    'organization_id' => $locked->getKey(),
                    'experimental_access_request_id' => $pending->getKey(),
                    'acceptance_id' => $acceptance->getKey(),
                    'module_key' => $area->key(),
                ]);

                return $pending;
            }

            $request = new ExperimentalAccessRequest;
            $request->forceFill([
                'organization_id' => $locked->getKey(),
                'user_id' => $user->getKey(),
                'module_key' => $area->key(),
                'status' => ExperimentalAccessRequestStatus::Pending,
                'pending_module_key' => $area->key(),
                'acceptance_id' => $acceptance->getKey(),
            ]);
            $request->save();

            $this->audit->record('experimental_area.requested', $request, $user, 'Acesso experimental pedido.', [
                'organization_id' => $locked->getKey(),
                'experimental_access_request_id' => $request->getKey(),
                'acceptance_id' => $acceptance->getKey(),
                'module_key' => $area->key(),
            ]);

            return $request;
        }));
    }

    /** O pedido pendente desta organização para esta área, se houver. */
    public static function pendingFor(Organization $organization, ExperimentalArea $area): ?ExperimentalAccessRequest
    {
        return ExperimentalAccessRequest::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('pending_module_key', $area->key())
            ->first();
    }

    /** O pedido mais recente desta organização para esta área, em qualquer estado. */
    public static function latestFor(Organization $organization, ExperimentalArea $area): ?ExperimentalAccessRequest
    {
        return ExperimentalAccessRequest::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('module_key', $area->key())
            ->latest('id')
            ->first();
    }
}
