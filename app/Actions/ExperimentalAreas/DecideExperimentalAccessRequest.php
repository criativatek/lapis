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
use Illuminate\Database\Eloquent\Builder;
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
 * Uma recusa impede a ativação autónoma (`self_service`) até a administração a levantar
 * (`liftDecline`): o pedido continua recusado, regista-se só quando e por quem foi levantada.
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
     * Levantar a recusa: a conta volta a poder ativar a área pelo próprio (aceitando as condições em
     * vigor), sem conceder nada. Levanta, de uma vez, TODAS as recusas desta conta e área que ainda
     * contam (as do pedido escolhido e de outros recusados depois da última aprovação): com uma só
     * por levantar, a conta continuaria bloqueada. Os pedidos continuam recusados — registam-se só a
     * data e quem levantou, um a um. Não na própria conta (quatro olhos, como a aprovação). O mesmo
     * bloqueio da organização que a ativação toma primeiro: as duas não se cruzam.
     *
     * @return int quantas recusas levantou
     */
    public function liftDecline(ExperimentalAccessRequest $request, User $admin, ?int $expected = null): int
    {
        $this->ensurePlatformAdmin($admin);

        return DB::transaction(function () use ($request, $admin, $expected): int {
            $organization = Organization::query()->whereKey($request->organization_id)->lockForUpdate()->firstOrFail();
            $locked = ExperimentalAccessRequest::query()
                ->withoutGlobalScope('organization')
                ->whereKey($request->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== ExperimentalAccessRequestStatus::Declined || $locked->decline_lifted_at !== null) {
                throw ValidationException::withMessages(['request' => __('Este pedido não tem uma recusa por levantar.')]);
            }

            if ($admin->owns($organization)) {
                throw ValidationException::withMessages(['request' => __('Não pode levantar a recusa da sua própria conta: peça a outra pessoa da plataforma.')]);
            }

            // O conjunto que o ecrã mostrou: as que contam e a própria linha. Se mudou entretanto,
            // o operador volta a ver antes de levantar (como na aprovação em lote).
            $set = self::declinesToLift($organization, $locked->module_key)->lockForUpdate()->get()->push($locked)->unique('id');

            if ($expected !== null && $set->count() !== $expected) {
                throw ValidationException::withMessages(['request' => __('As recusas desta conta mudaram entretanto. Veja a lista atualizada antes de levantar.')]);
            }

            foreach ($set as $declined) {
                $declined->forceFill([
                    'decline_lifted_at' => now(),
                    'decline_lifted_by' => $admin->getKey(),
                ])->save();

                $this->audit->recordPlatform('experimental_area.request_decline_lifted', $admin, 'Recusa de um pedido de acesso experimental levantada.', [
                    'organization_id' => $declined->organization_id,
                    'experimental_access_request_id' => $declined->getKey(),
                    'module_key' => $declined->module_key,
                ]);
            }

            return $set->count();
        });
    }

    /**
     * Quantas recusas «Levantar a recusa» levantaria em cada linha recusada e por levantar: as que
     * contam na conta e área mais a própria linha — o mesmo conjunto de `liftDecline`. Duas
     * consultas para a página inteira.
     *
     * @param  iterable<ExperimentalAccessRequest>  $rows
     * @return array<int, int> por id do pedido
     */
    public static function liftCounts(iterable $rows): array
    {
        $rows = collect($rows)->filter(fn (ExperimentalAccessRequest $row): bool => $row->status === ExperimentalAccessRequestStatus::Declined && $row->decline_lifted_at === null);

        if ($rows->isEmpty()) {
            return [];
        }

        $organizationIds = $rows->pluck('organization_id')->unique()->values()->all();
        $lastApproved = ExperimentalAccessRequest::query()->withoutGlobalScope('organization')
            ->whereIn('organization_id', $organizationIds)
            ->where('status', ExperimentalAccessRequestStatus::Approved->value)
            ->selectRaw('organization_id, module_key, max(id) as last_id')
            ->groupBy('organization_id', 'module_key')
            ->get()
            ->mapWithKeys(fn (ExperimentalAccessRequest $row): array => [$row->organization_id.'|'.$row->module_key => (int) $row->getAttribute('last_id')]);
        $declined = ExperimentalAccessRequest::query()->withoutGlobalScope('organization')
            ->whereIn('organization_id', $organizationIds)
            ->where('status', ExperimentalAccessRequestStatus::Declined->value)
            ->whereNull('decline_lifted_at')
            ->get(['id', 'organization_id', 'module_key'])
            ->groupBy(fn (ExperimentalAccessRequest $row): string => $row->organization_id.'|'.$row->module_key);
        $counts = [];

        foreach ($rows as $row) {
            $key = $row->organization_id.'|'.$row->module_key;
            $after = (int) ($lastApproved[$key] ?? 0);
            $ids = collect($declined[$key] ?? [])->filter(fn (ExperimentalAccessRequest $other): bool => $other->id > $after)->pluck('id')->push($row->id)->unique();
            $counts[$row->id] = $ids->count();
        }

        return $counts;
    }

    /**
     * As recusas desta conta e área que ainda impedem a ativação pelo próprio: recusadas, por
     * levantar e depois da última aprovação (a mesma regra de `ExperimentalAreaActivation`).
     *
     * @return Builder<ExperimentalAccessRequest>
     */
    public static function declinesToLift(Organization $organization, string $moduleKey): Builder
    {
        $lastApproved = (int) ExperimentalAccessRequest::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('module_key', $moduleKey)
            ->where('status', ExperimentalAccessRequestStatus::Approved->value)
            ->max('id');

        return ExperimentalAccessRequest::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('module_key', $moduleKey)
            ->where('status', ExperimentalAccessRequestStatus::Declined->value)
            ->whereNull('decline_lifted_at')
            ->where('id', '>', $lastApproved);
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
