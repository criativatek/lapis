<?php

namespace App\Http\Controllers\Admin;

use App\Actions\ExperimentalAreas\DecideExperimentalAccessRequest;
use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Http\Controllers\Controller;
use App\Models\ExperimentalAccessRequest;
use App\Models\ExperimentalAccessRequestStatus;
use App\Models\User;
use App\Support\ExperimentalAreas\ExperimentalArea;
use App\Support\ExperimentalAreas\ExperimentalAreaPages;
use App\Support\ExperimentalAreas\ExperimentalAreas;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin > Áreas experimentais — os pedidos de acesso: ver, aprovar, recusar, encerrar sem decisão,
 * e aprovar em lote os pendentes (passagem à ativação autónoma).
 *
 * A fronteira de acesso é o middleware `platform-admin` (sem `organization`: a fila atravessa todas
 * as contas, por isso as consultas dizem `withoutGlobalScope('organization')`). Numa sessão de
 * suporte técnico não se decide nada.
 */
class AdminExperimentalAccessController extends Controller
{
    use RefusesDuringImpersonation;

    public function __construct(private DecideExperimentalAccessRequest $decide) {}

    public function index(Request $request): Response
    {
        // Por omissão, os pendentes: é o que falta fazer. `all` mostra todos.
        $filter = (string) $request->query('status', ExperimentalAccessRequestStatus::Pending->value);
        $status = $filter === 'all' ? '' : (ExperimentalAccessRequestStatus::tryFrom($filter) ?? ExperimentalAccessRequestStatus::Pending)->value;

        $requests = ExperimentalAccessRequest::query()
            ->withoutGlobalScope('organization')
            ->with(['organization:id,ulid,name,owner_id,timezone', 'organization.owner:id,email', 'decider:id,name', 'capabilityGrant' => fn ($query) => $query->withoutGlobalScope('organization')])
            ->when($status !== '', fn ($query) => $query->where('status', $status))
            ->orderByDesc('id')
            ->paginate(50)
            ->withQueryString()
            ->through(fn (ExperimentalAccessRequest $row): array => [
                'ulid' => $row->ulid,
                'organizationUlid' => $row->organization?->ulid,
                'organizationName' => $row->organization?->name,
                'ownerEmail' => $row->organization?->owner?->email,
                'areaName' => ($area = ExperimentalAreas::find($row->module_key)) !== null ? ExperimentalAreaPages::name($area) : $row->module_key,
                'status' => $row->status->value,
                'statusLabel' => $row->status->label(),
                // Com a área fechada, aprovar é recusado (DecideExperimentalAccessRequest): o botão não
                // aparece. A mesma regra e o mesmo fuso (o da conta) com que o servidor decide.
                'canApprove' => $row->status === ExperimentalAccessRequestStatus::Pending
                    && ($area = ExperimentalAreas::find($row->module_key)) !== null
                    && $area->isOpen($row->organization->timezone ?? (string) config('app.timezone')),
                'createdAt' => $row->created_at->format('d/m/Y H:i'),
                'decidedAt' => $row->decided_at?->format('d/m/Y H:i'),
                'deciderName' => $row->decider?->name,
                'grantExpiresAt' => $row->capabilityGrant?->expires_at->setTimezone((string) config('app.timezone'))->format('d/m/Y H:i'),
            ]);

        return Inertia::render('admin/ExperimentalAccess', [
            'requests' => $requests,
            'filters' => ['status' => $status === '' ? 'all' : $status],
            'statuses' => array_map(fn (ExperimentalAccessRequestStatus $case): array => ['value' => $case->value, 'label' => $case->label()], ExperimentalAccessRequestStatus::cases()),
            'areas' => array_map(fn (ExperimentalArea $area): array => [
                'key' => $area->key(),
                'name' => ExperimentalAreaPages::name($area),
                'activation' => $area->activation(),
                // O estado real de abertura (`isOpen()`), e porquê está fechada: o resumo não anuncia
                // pedidos abertos que ninguém consegue fazer.
                'isOpen' => $area->isOpen((string) config('app.timezone')),
                'closedReason' => self::closedReason($area),
                'endsOn' => $area->endsAt((string) config('app.timezone'))?->setTimezone((string) config('app.timezone'))->format('d/m/Y'),
                'pending' => ExperimentalAccessRequest::query()->withoutGlobalScope('organization')
                    ->where('module_key', $area->key())->where('status', ExperimentalAccessRequestStatus::Pending->value)->count(),
                'lastPendingUlid' => ExperimentalAccessRequest::query()->withoutGlobalScope('organization')
                    ->where('module_key', $area->key())->where('status', ExperimentalAccessRequestStatus::Pending->value)->orderByDesc('id')->value('ulid'),
            ], ExperimentalAreas::all()),
        ]);
    }

    public function approve(Request $request, string $accessRequest): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        $this->decide->approve($this->find($accessRequest), $this->user($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Pedido aprovado. A área fica disponível até ao fim da experimentação.')]);

        return back();
    }

    public function decline(Request $request, string $accessRequest): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        $this->decide->decline($this->find($accessRequest), $this->user($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Pedido recusado.')]);

        return back();
    }

    public function cancel(Request $request, string $accessRequest): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        $this->decide->cancel($this->find($accessRequest), $this->user($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Pedido encerrado sem decisão. O professor vê-o no ecrã do pedido e só pode voltar a pedir enquanto os pedidos estiverem abertos.')]);

        return back();
    }

    /** Aprovação em lote de todos os pendentes de uma área. */
    public function approvePending(Request $request): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        $validated = $request->validate([
            'area' => ['required', 'string', Rule::in(array_map(fn (ExperimentalArea $area): string => $area->key(), ExperimentalAreas::all()))],
            // O último pedido pendente que o operador tinha à vista: só se aprova até esse.
            'up_to' => ['required', 'string', 'max:26'],
        ]);
        $upTo = ExperimentalAccessRequest::query()->withoutGlobalScope('organization')
            ->where('ulid', (string) $validated['up_to'])->where('module_key', (string) $validated['area'])->firstOrFail();

        $result = $this->decide->approveAllPending(ExperimentalAreas::for((string) $validated['area']), $this->user($request), $upTo->id);
        Inertia::flash('toast', ['type' => $result['skipped'] === 0 ? 'success' : 'warning', 'message' => $result['skipped'] === 0
            ? trans_choice('{0} Não havia pedidos pendentes.|{1} 1 pedido aprovado.|[2,*] :count pedidos aprovados.', $result['approved'])
            : __('Aprovados: :approved. Ficaram pendentes: :skipped (a área não está aberta, a conta já não pode aderir, as condições mudaram desde o pedido ou o pedido é da sua própria conta).', $result)]);

        return back();
    }

    /**
     * Porque está fechada uma área com um modo ligado: terminou, não tem data de fim, ou a versão
     * legal que a descreve ainda não está em vigor. `null` com a área aberta ou desligada.
     */
    private static function closedReason(ExperimentalArea $area): ?string
    {
        $timezone = (string) config('app.timezone');

        return match (true) {
            $area->activation() === ExperimentalArea::OFF, $area->isOpen($timezone) => null,
            $area->hasEnded($timezone) => 'ended',
            $area->endsAt($timezone) === null => 'no_end_date',
            ! $area->legalTextInForce() => 'legal_text',
            default => null,
        };
    }

    private function find(string $ulid): ExperimentalAccessRequest
    {
        return ExperimentalAccessRequest::query()->withoutGlobalScope('organization')->where('ulid', $ulid)->firstOrFail();
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
