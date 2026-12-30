<?php

namespace App\Actions\ExperimentalAreas;

use App\Models\ExperimentalAccessRequest;
use App\Models\ExperimentalAccessRequestStatus;
use App\Models\Organization;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\ExperimentalAreas\ExperimentalArea;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * O professor retira o PRÓPRIO pedido de acesso experimental enquanto está pendente.
 *
 * - Só o pedido pendente desta organização e desta área, e só quem o fez: nem outra pessoa da
 *   organização, nem a plataforma (que tem «Recusar» e «Encerrar sem decisão»).
 * - Funciona em qualquer modo e em qualquer momento, também com os pedidos fechados ou depois do fim:
 *   retirar nunca dá acesso a nada, só fecha o pedido.
 * - O pedido não se apaga: passa a `withdrawn`, com a hora em `decided_at` e sem `decided_by` (não é
 *   uma decisão da plataforma). A aceitação das condições que o acompanhava fica como estava.
 * - Depois de retirado, o professor pode voltar a pedir enquanto os pedidos estiverem abertos.
 *
 * Auditoria da organização, só com ids.
 */
class WithdrawExperimentalAccessRequest
{
    public function __construct(private AuditLog $audit, private CurrentOrganization $tenancy) {}

    public function handle(Organization $organization, User $user, ExperimentalArea $area): ExperimentalAccessRequest
    {
        return $this->tenancy->runFor($organization, fn (): ExperimentalAccessRequest => DB::transaction(function () use ($organization, $user, $area): ExperimentalAccessRequest {
            // O bloqueio da organização serializa esta retirada com o pedido e com as decisões da
            // plataforma, que o tomam primeiro: uma aprovação ao mesmo tempo, ou é vista já feita, ou
            // espera por esta. Sem `FOR UPDATE` no pendente: sobre um que não existe bloquearia, em
            // MySQL, o intervalo do índice — e com ele os pedidos de outras organizações.
            $locked = Organization::query()->whereKey($organization->getKey())->lockForUpdate()->firstOrFail();
            $pending = RequestExperimentalAreaAccess::pendingFor($locked, $area);

            if ($pending === null || $pending->status !== ExperimentalAccessRequestStatus::Pending || $pending->user_id !== $user->getKey()) {
                throw ValidationException::withMessages(['request' => __('Não há nenhum pedido pendente seu para retirar. O estado atual está nesta página.')]);
            }

            $pending->forceFill([
                'status' => ExperimentalAccessRequestStatus::Withdrawn,
                'pending_module_key' => null,
                'decided_by' => null,
                'decided_at' => now(),
            ])->save();

            $this->audit->record('experimental_area.request_withdrawn', $pending, $user, 'Pedido de acesso experimental retirado pelo professor.', [
                'organization_id' => $organization->getKey(),
                'experimental_access_request_id' => $pending->getKey(),
                'module_key' => $area->key(),
            ]);

            return $pending;
        }));
    }
}
