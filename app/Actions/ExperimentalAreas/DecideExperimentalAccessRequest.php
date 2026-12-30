<?php

namespace App\Actions\ExperimentalAreas;

use App\Models\ExperimentalAccessRequest;
use App\Models\ExperimentalAccessRequestStatus;
use App\Models\Organization;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\ExperimentalAreas\ExperimentalArea;
use App\Support\ExperimentalAreas\ExperimentalAreaConditions;
use App\Support\ExperimentalAreas\ExperimentalAreas;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A decisão da plataforma sobre um pedido de acesso experimental: aprovar, recusar ou encerrar sem
 * decisão (`cancel`: um engano, um repetido, um que deixou de fazer sentido). Só um pedido PENDENTE
 * se decide, uma vez.
 *
 * Aprovar concede a área pelo caminho único (`GrantExperimentalAreaAccess`, por plataforma), até à
 * data comum de fim, sem tocar em subscrições nem no período experimental do Pro. Se a conta já não
 * puder aderir (suspensa, a encerrar, bloqueada, revogada) ou a área estiver desligada, a aprovação é
 * recusada e o pedido fica pendente. Também fica pendente se as condições mudaram desde o pedido
 * (o professor volta a aceitar no mesmo pedido) ou se quem decide é o dono da conta.
 *
 * Auditoria de plataforma, só com ids.
 */
class DecideExperimentalAccessRequest
{
    public function __construct(private GrantExperimentalAreaAccess $grant, private AuditLog $audit) {}

    public function approve(ExperimentalAccessRequest $request, User $admin): ExperimentalAccessRequest
    {
        $this->ensurePlatformAdmin($admin);

        return DB::transaction(function () use ($request, $admin): ExperimentalAccessRequest {
            // A organização bloqueia-se ANTES de qualquer outra leitura: assim uma revogação, um fecho
            // de conta ou uma suspensão que acabem de gravar já são vistos (em MySQL, a primeira
            // leitura fixaria um retrato antigo da transação).
            $organization = Organization::query()->whereKey($request->organization_id)->lockForUpdate()->firstOrFail();
            $locked = $this->lockPending($request);
            $area = ExperimentalAreas::for($locked->module_key);

            // Quatro olhos: quem administra a plataforma não aprova o pedido da própria conta.
            if ($admin->owns($organization)) {
                throw ValidationException::withMessages(['request' => __('Não pode aprovar o pedido da sua própria conta: peça a outra pessoa da plataforma.')]);
            }

            // Com a área fechada não há o que aceitar de novo: diz-se o que fazer ao pedido, em vez de
            // pedir ao professor uma confirmação que não pode dar. Depois do fim é definitivo; desligada
            // ou sem data é de momento, e o pedido continua pendente até a área reabrir.
            if ($area->hasEnded($organization->timezone)) {
                throw ValidationException::withMessages(['area' => __('A experimentação desta área terminou: este pedido já não pode ser aprovado. Pode encerrá-lo sem decisão.')]);
            }

            if (! $area->isOpen($organization->timezone)) {
                throw ValidationException::withMessages(['area' => __('Os pedidos desta área estão fechados de momento: o pedido fica pendente e pode ser aprovado quando a área reabrir.')]);
            }

            // Só se aprova o que foi aceite: a versão e a data de fim das condições em vigor.
            if (! ExperimentalAreaConditions::isCurrent($organization, $locked->acceptance_id, $area)) {
                throw ValidationException::withMessages(['request' => __('As condições mudaram desde o pedido: o professor tem de aceitar a versão atual antes da aprovação.')]);
            }

            $grant = $this->grant->handle($organization, $area, $admin);

            $locked->forceFill([
                'status' => ExperimentalAccessRequestStatus::Approved,
                'pending_module_key' => null,
                'capability_grant_id' => $grant->getKey(),
                'decided_by' => $admin->getKey(),
                'decided_at' => now(),
            ])->save();

            $this->audit->recordPlatform('experimental_area.request_approved', $admin, 'Pedido de acesso experimental aprovado.', [
                'organization_id' => $locked->organization_id,
                'experimental_access_request_id' => $locked->getKey(),
                'capability_grant_id' => $grant->getKey(),
                'module_key' => $locked->module_key,
            ]);

            return $locked;
        });
    }

    public function decline(ExperimentalAccessRequest $request, User $admin): ExperimentalAccessRequest
    {
        return $this->close($request, $admin, ExperimentalAccessRequestStatus::Declined, 'experimental_area.request_declined', 'Pedido de acesso experimental recusado.');
    }

    public function cancel(ExperimentalAccessRequest $request, User $admin): ExperimentalAccessRequest
    {
        return $this->close($request, $admin, ExperimentalAccessRequestStatus::Cancelled, 'experimental_area.request_cancelled', 'Pedido de acesso experimental encerrado sem decisão.');
    }

    /**
     * Aprovação em lote dos pedidos pendentes de uma área (passagem à ativação autónoma), só até ao
     * último que o operador viu (`$upToId`): um pedido que chegue depois do clique não entra sem ser
     * visto. Cada pedido decide-se na sua transação; um que não possa ser aprovado fica pendente e
     * conta-se.
     *
     * @return array{approved: int, skipped: int}
     */
    public function approveAllPending(ExperimentalArea $area, User $admin, int $upToId): array
    {
        $this->ensurePlatformAdmin($admin);
        $approved = 0;
        $skipped = 0;

        // A auditoria do lote grava-se mesmo que uma falha inesperada o interrompa a meio: as
        // aprovações já feitas ficam registadas, uma a uma e no total.
        try {
            ExperimentalAccessRequest::query()
                ->withoutGlobalScope('organization')
                ->where('module_key', $area->key())
                ->where('status', ExperimentalAccessRequestStatus::Pending->value)
                ->where('id', '<=', $upToId)
                ->orderBy('id')
                ->get()
                ->each(function (ExperimentalAccessRequest $request) use ($admin, &$approved, &$skipped): void {
                    try {
                        $this->approve($request, $admin);
                        $approved++;
                    } catch (ValidationException) {
                        $skipped++;
                    }
                });
        } finally {
            $this->audit->recordPlatform('experimental_area.requests_approved_in_bulk', $admin, 'Pedidos de acesso experimental aprovados em lote.', [
                'module_key' => $area->key(),
                'approved' => $approved,
                'skipped' => $skipped,
                'up_to_request_id' => $upToId,
            ]);
        }

        return ['approved' => $approved, 'skipped' => $skipped];
    }

    private function close(ExperimentalAccessRequest $request, User $admin, ExperimentalAccessRequestStatus $status, string $event, string $summary): ExperimentalAccessRequest
    {
        $this->ensurePlatformAdmin($admin);

        return DB::transaction(function () use ($request, $admin, $status, $event, $summary): ExperimentalAccessRequest {
            // A mesma ordem de bloqueio da aprovação e do pedido: organização, depois o pedido.
            Organization::query()->whereKey($request->organization_id)->lockForUpdate()->firstOrFail();
            $locked = $this->lockPending($request);

            $locked->forceFill([
                'status' => $status,
                'pending_module_key' => null,
                'decided_by' => $admin->getKey(),
                'decided_at' => now(),
            ])->save();

            $this->audit->recordPlatform($event, $admin, $summary, [
                'organization_id' => $locked->organization_id,
                'experimental_access_request_id' => $locked->getKey(),
                'module_key' => $locked->module_key,
            ]);

            return $locked;
        });
    }

    /** Relê o pedido com bloqueio: dois operadores ao mesmo tempo não o decidem duas vezes. */
    private function lockPending(ExperimentalAccessRequest $request): ExperimentalAccessRequest
    {
        $locked = ExperimentalAccessRequest::query()
            ->withoutGlobalScope('organization')
            ->whereKey($request->getKey())
            ->lockForUpdate()
            ->firstOrFail();

        if ($locked->status !== ExperimentalAccessRequestStatus::Pending) {
            throw ValidationException::withMessages(['request' => __('Este pedido já foi decidido ou retirado pelo professor.')]);
        }

        return $locked;
    }

    private function ensurePlatformAdmin(User $admin): void
    {
        if (! $admin->is_platform_admin) {
            throw new AuthorizationException;
        }
    }
}
