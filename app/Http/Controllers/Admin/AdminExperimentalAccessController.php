<?php

namespace App\Http\Controllers\Admin;

use App\Actions\ExperimentalAreas\DecideExperimentalAccessRequest;
use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Http\Controllers\Controller;
use App\Models\ExperimentalAccessRequest;
use App\Models\ExperimentalAccessRequestStatus;
use App\Models\User;
use App\Support\ExperimentalAreas\ExperimentalArea;
use App\Support\ExperimentalAreas\ExperimentalAreaConditions;
use App\Support\ExperimentalAreas\ExperimentalAreaPages;
use App\Support\ExperimentalAreas\ExperimentalAreas;
use App\Support\PilotSandbox\PilotSandbox;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin > Áreas experimentais — os pedidos de acesso: ver, aprovar, recusar, encerrar sem decisão,
 * levantar uma recusa e aprovar em lote os pendentes (passagem à ativação autónoma).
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

        $admin = $this->user($request);
        $requests = ExperimentalAccessRequest::query()
            ->withoutGlobalScope('organization')
            ->whereNotIn('organization_id', PilotSandbox::organizationIds())
            ->with(['organization:id,ulid,name,owner_id,timezone', 'organization.owner:id,email', 'decider:id,name', 'declineLifter:id,name', 'capabilityGrant' => fn ($query) => $query->withoutGlobalScope('organization')])
            ->when($status !== '', fn ($query) => $query->where('status', $status))
            ->orderByDesc('id')
            ->paginate(50)
            ->withQueryString();
        // As recusas que «Levantar a recusa» levantaria, por linha: duas consultas para a página.
        $liftCounts = DecideExperimentalAccessRequest::liftCounts($requests->getCollection());
        $requests = $requests
            ->through(function (ExperimentalAccessRequest $row) use ($admin, $liftCounts): array {
                $area = ExperimentalAreas::find($row->module_key);
                // Porque não se pode aprovar um pendente com a área aberta, nos casos baratos de ver
                // aqui (os outros, o servidor recusa com a mensagem): a conta do próprio operador, ou
                // as condições mudadas desde o pedido.
                $approvalBlock = self::approvalBlock($row, $admin);

                return [
                    'ulid' => $row->ulid,
                    'organizationUlid' => $row->organization?->ulid,
                    'organizationName' => $row->organization?->name,
                    'ownerEmail' => $row->organization?->owner?->email,
                    'areaName' => $area !== null ? ExperimentalAreaPages::name($area) : $row->module_key,
                    'status' => $row->status->value,
                    'statusLabel' => $row->status->label(),
                    // Com a área fechada, aprovar é recusado (DecideExperimentalAccessRequest): o botão
                    // não aparece. A mesma regra e o mesmo fuso (o da conta) com que o servidor decide.
                    'canApprove' => $row->status === ExperimentalAccessRequestStatus::Pending
                        && $area !== null
                        && $area->isOpen($row->organization->timezone ?? (string) config('app.timezone'))
                        && $approvalBlock === null,
                    'approvalBlock' => $approvalBlock,
                    // Para as notas: em ativação pelo próprio, o professor ativa em vez de confirmar.
                    'areaActivation' => $area?->activation() ?? ExperimentalArea::OFF,
                    // Aprovado sem decisão da plataforma: fechou-o a ativação do próprio professor
                    // (a concessão é do dono da conta, que nunca aprova o próprio pedido).
                    'closedBySelfActivation' => $row->status === ExperimentalAccessRequestStatus::Approved
                        && $row->decided_by === null
                        && $row->capabilityGrant !== null
                        && $row->organization !== null
                        && (int) $row->capabilityGrant->granted_by === (int) $row->organization->owner_id,
                    'createdAt' => $row->created_at->format('d/m/Y H:i'),
                    'decidedAt' => $row->decided_at?->format('d/m/Y H:i'),
                    'deciderName' => $row->decider?->name,
                    // Uma recusa impede a ativação pelo próprio até ser levantada aqui (docs/backoffice.md).
                    'canLiftDecline' => $row->status === ExperimentalAccessRequestStatus::Declined
                        && $row->decline_lifted_at === null
                        && $row->organization !== null
                        && ! $admin->owns($row->organization),
                    // Quantas recusas desta conta e área impedem hoje a ativação: «Levantar a recusa»
                    // levanta-as todas de uma vez, e o ecrã di-lo quando são várias.
                    'declinesToLift' => $liftCounts[$row->id] ?? 0,
                    'declineLiftedAt' => $row->decline_lifted_at?->format('d/m/Y H:i'),
                    'declineLifterName' => $row->declineLifter?->name,
                    'grantExpiresAt' => $row->capabilityGrant?->expires_at->setTimezone((string) config('app.timezone'))->format('d/m/Y H:i'),
                ];
            });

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
                'pending' => ExperimentalAccessRequest::query()->withoutGlobalScope('organization')->whereNotIn('organization_id', PilotSandbox::organizationIds())
                    ->where('module_key', $area->key())->where('status', ExperimentalAccessRequestStatus::Pending->value)->count(),
                'lastPendingUlid' => ExperimentalAccessRequest::query()->withoutGlobalScope('organization')->whereNotIn('organization_id', PilotSandbox::organizationIds())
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

    /**
     * Levantar a recusa de um pedido: a conta volta a poder ativar a área (aceitando as condições).
     * O pedido continua recusado; a data e quem levantou ficam registados.
     */
    public function liftDecline(Request $request, string $accessRequest): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        // Quantas o operador viu (a própria linha incluída): se mudou entretanto, não se levanta.
        $expected = (int) $request->validate(['expected' => ['required', 'integer', 'min:1', 'max:1000']])['expected'];
        $lifted = $this->decide->liftDecline($this->find($accessRequest), $this->user($request), $expected);
        Inertia::flash('toast', ['type' => 'success', 'message' => trans_choice(
            '{1} Recusa levantada. O professor pode voltar a aderir à área, aceitando as condições em vigor.|[2,*] :count recusas levantadas. O professor pode voltar a aderir à área, aceitando as condições em vigor.',
            $lifted,
        )]);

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
        $upTo = ExperimentalAccessRequest::query()->withoutGlobalScope('organization')->whereNotIn('organization_id', PilotSandbox::organizationIds())
            ->where('ulid', (string) $validated['up_to'])->where('module_key', (string) $validated['area'])->firstOrFail();

        $result = $this->decide->approveAllPending(ExperimentalAreas::for((string) $validated['area']), $this->user($request), $upTo->id);
        Inertia::flash('toast', ['type' => $result['skipped'] === 0 ? 'success' : 'warning', 'message' => $result['skipped'] === 0
            ? trans_choice('{0} Não havia pedidos pendentes.|{1} 1 pedido aprovado.|[2,*] :count pedidos aprovados.', $result['approved'])
            : __('Aprovados: :approved. Ficaram pendentes: :skipped (a área não está aberta, a conta já não pode aderir, as condições mudaram desde o pedido ou o pedido é da sua própria conta).', $result)]);

        return back();
    }

    /**
     * Um pendente que o servidor recusaria aprovar com a área aberta, nos casos baratos de ver
     * na lista: é a conta do próprio operador (`own_account`), ou as condições mudaram desde o pedido
     * (`conditions_changed`). Os outros (conta que já não pode aderir) recusam-se com mensagem ao aprovar.
     */
    private static function approvalBlock(ExperimentalAccessRequest $row, User $admin): ?string
    {
        $area = ExperimentalAreas::find($row->module_key);

        // Com a área fechada a razão é essa (a nota do resumo), e as condições não se comparam: sem
        // data de fim em vigor, nenhuma aceitação seria a atual.
        if ($row->status !== ExperimentalAccessRequestStatus::Pending || $area === null || $row->organization === null
            || ! $area->isOpen($row->organization->timezone)) {
            return null;
        }

        return match (true) {
            $admin->owns($row->organization) => 'own_account',
            ! ExperimentalAreaConditions::isCurrent($row->organization, $row->acceptance_id, $area) => 'conditions_changed',
            default => null,
        };
    }

    /**
     * Porque está fechada uma área: terminou (seja qual for o modo), ou, com um modo ligado, não tem
     * data de fim ou a versão legal que a descreve ainda não está em vigor. `null` com a área aberta,
     * ou desligada antes do fim.
     */
    private static function closedReason(ExperimentalArea $area): ?string
    {
        $timezone = (string) config('app.timezone');

        // O fim vem primeiro: desligada e com a data passada, a experimentação terminou na mesma, e os
        // pendentes já não podem ser aprovados (é o que o servidor diz ao aprovar).
        return match (true) {
            $area->hasEnded($timezone) => 'ended',
            $area->activation() === ExperimentalArea::OFF, $area->isOpen($timezone) => null,
            $area->endsAt($timezone) === null => 'no_end_date',
            ! $area->legalTextInForce() => 'legal_text',
            default => null,
        };
    }

    private function find(string $ulid): ExperimentalAccessRequest
    {
        return ExperimentalAccessRequest::query()->withoutGlobalScope('organization')->whereNotIn('organization_id', PilotSandbox::organizationIds())->where('ulid', $ulid)->firstOrFail();
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
