<?php

namespace App\Http\Controllers\Settings;

use App\Actions\Commercial\RedeemVoucher;
use App\Actions\Commercial\RequestBankTransferPayment;
use App\Actions\Entitlements\RedeemCapabilityVoucher;
use App\Actions\Organizations\ActivateProTrial;
use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\RedeemCapabilityVoucherRequest;
use App\Http\Requests\Settings\RedeemUnifiedCodeRequest;
use App\Models\BillingPeriod;
use App\Models\CapabilityGrant;
use App\Models\CapabilityGrantSource;
use App\Models\CapabilityVoucher;
use App\Models\CommercialCondition;
use App\Models\Module;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherBenefitType;
use App\Services\Ai\Gateway\AiMonthlyAllowance;
use App\Services\Organizations\ChangeOrganizationPlan;
use App\Support\Commercial\CommercialOffer;
use App\Support\Commercial\ContractedTerms;
use App\Support\Commercial\FounderAvailability;
use App\Support\Commercial\FounderStanding;
use App\Support\Commercial\Quote;
use App\Support\Commercial\Vouchers;
use App\Support\Commercial\VoucherUnavailable;
use App\Support\Entitlements\CapabilityVoucherUnavailable;
use App\Support\ExperimentalAreas\ExperimentalAreaRequestState;
use App\Support\ExperimentalAreas\ExperimentalAreas;
use App\Support\HigherEducation\Activation;
use App\Support\Tenancy\CurrentOrganization;
use App\Support\Trial\TrialEligibility;
use App\Support\Trial\TrialException;
use App\Support\Trial\TrialPolicy;
use App\Support\Trial\TrialReminderSchedule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The organization's own plan, and the one self-service upgrade Lapispro offers
 * without any operator involved: a voluntary, time-boxed Pro trial (§Trial).
 *
 * `state` is computed once, here, from exactly the same primitives every
 * other plan-aware screen already reads — `ChangeOrganizationPlan::inForce()`
 * (the same "what is in force" `Entitlements`/the admin backoffice use) and
 * `TrialEligibility` (`usedBefore()`, the once-per-account history check, and
 * `canActivate()`, the canonical "may this organization start a trial right
 * now" rule — both re-checked again under lock by
 * `ChangeOrganizationPlan::startProTrial()`). The 'institutional' state is
 * keyed off the IN-FORCE PLAN's key, never `$organization->type`: a Personal
 * organization an operator put on the Institutional plan must read as
 * `'institutional'` here too, not fall through to `'eligible'`. The page
 * itself never derives a plan/trial state from anything else.
 */
class PlanController extends Controller
{
    use RefusesDuringImpersonation;

    public function __construct(
        protected CurrentOrganization $currentOrganization,
        protected ChangeOrganizationPlan $changePlan,
        protected TrialEligibility $trialEligibility,
        protected TrialPolicy $trialPolicy,
        protected ActivateProTrial $activateProTrial,
        protected RequestBankTransferPayment $transferRequests,
        protected FounderAvailability $founder,
        protected FounderStanding $founderStanding,
        protected CommercialOffer $offer,
        protected Vouchers $vouchers,
        protected RedeemVoucher $voucherRedemptions,
        protected RedeemCapabilityVoucher $capabilityVoucherRedemptions,
        protected AiMonthlyAllowance $aiAllowance,
    ) {}

    public function edit(Request $request): Response
    {
        $organization = $this->currentOrganization->get();
        $inForce = $this->changePlan->inForce($organization);
        $usedTrialBefore = $this->trialEligibility->usedBefore($organization);

        $state = match (true) {
            $inForce?->status === SubscriptionStatus::Trial => 'trial_active',
            $inForce?->plan?->key === 'institutional' => 'institutional',
            $inForce?->plan?->key === 'pro' => 'pro_active',
            $this->trialEligibility->canActivate($organization, $request->user()) => 'eligible',
            $usedTrialBefore => 'trial_expired',
            default => 'unavailable',
        };

        return Inertia::render('settings/Plan', [
            'state' => $state,
            // Decidido no servidor, não na página: se a página decidisse quando
            // mostrar o botão, teria de saber o preço, a condição Fundador e
            // quem é dono da conta — três coisas que ela não tem como verificar.
            'subscribe' => $this->subscribeOffer($organization, $request->user(), $state),
            'founderMembership' => $this->founderMembership($organization),
            'offer' => $this->offer->publicPayload(),
            'proDays' => $this->trialPolicy->proDays(),
            'currentPlanName' => $inForce?->plan?->name,
            'trial' => $state === 'trial_active' ? $this->trialPayload($inForce, $organization) : null,
            'usedTrialBefore' => $state === 'pro_active' ? $usedTrialBefore : null,
            'canRedeemCode' => $request->user()?->can('subscribe', $organization) === true,
            'activeCapabilityBenefits' => $this->activeCapabilityBenefits($organization),
            // Só esta página o calcula: a soma do mês não corre no resto da aplicação.
            'aiUsagePercent' => $this->aiAllowance->percentUsed($this->user($request)),
            ...$this->experimentalAreas($organization, $this->user($request)),
        ]);
    }

    /**
     * Uma entrada fixa por área experimental, para voltar ao pedido (estado, recusa, confirmação das
     * condições). Só com os pedidos abertos ou quando o professor já tem pedido, aceitação ou concessão;
     * sem nenhuma, a prop nem existe e a página fica exatamente a de antes.
     *
     * @return array<string, mixed>
     */
    protected function experimentalAreas(Organization $organization, User $user): array
    {
        $entries = [];

        foreach (ExperimentalAreas::all() as $area) {
            // Depois do fim, só para quem tem história: a quem nunca pediu não se mostra uma entrada
            // que já não leva a nada.
            $open = ExperimentalAreaRequestState::window($area, $organization->timezone) === ExperimentalAreaRequestState::OPEN;

            if ($open || ExperimentalAreaRequestState::hasHistory($organization, $user, $area)) {
                $entries[] = app(ExperimentalAreaRequestState::class)->for($organization, $user, $area);
            }
        }

        return $entries === [] ? [] : ['experimentalAreas' => $entries];
    }

    /**
     * "Benefícios ativos" — uma linha por CAPACIDADE, não por grant.
     *
     * A mesma condição de "ativo" que `Entitlements::resolve()` já usa para os
     * grants temporários (não revogado, dentro da janela `starts_at`/`expires_at`)
     * — lida aqui apenas para APRESENTAÇÃO, nunca para decidir acesso: a decisão
     * continua exclusivamente em `Entitlements`.
     *
     * Quando duas linhas concedem a mesma capacidade em simultâneo (grants
     * sobrepostos), fica só uma entrada — a da data de expiração mais longa —
     * para não confundir o professor com duplicados.
     *
     * @return list<array{moduleKey: string, label: string, expiresAt: string, origin: string|null}>
     */
    protected function activeCapabilityBenefits(Organization $organization): array
    {
        $now = Carbon::now();

        $grants = CapabilityGrant::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->whereNull('revoked_at')
            ->where('starts_at', '<=', $now)
            ->where('expires_at', '>', $now)
            ->with(['modules', 'capabilityVoucher'])
            ->get();

        /** @var array<string, array{module: Module, expiresAt: Carbon, grant: CapabilityGrant}> $winners */
        $winners = [];

        foreach ($grants as $grant) {
            foreach ($grant->modules as $module) {
                $current = $winners[$module->key] ?? null;

                if ($current === null || $grant->expires_at->greaterThan($current['expiresAt'])) {
                    $winners[$module->key] = ['module' => $module, 'expiresAt' => $grant->expires_at, 'grant' => $grant];
                }
            }
        }

        $benefits = array_map(function (array $winner): array {
            /** @var Module $module */
            $module = $winner['module'];
            /** @var CapabilityGrant $grant */
            $grant = $winner['grant'];

            $origin = match (true) {
                $grant->source === CapabilityGrantSource::Voucher && $grant->capabilityVoucher !== null => $grant->capabilityVoucher->code,
                $grant->reason === Activation::GRANT_REASON => (string) __('Ativação própria (fase experimental)'),
                $grant->source === CapabilityGrantSource::Direct => (string) __('Atribuição direta'),
                default => null,
            };

            return [
                'moduleKey' => $module->key,
                'label' => $module->name,
                'expiresAt' => $winner['expiresAt']->toIso8601String(),
                'origin' => $origin,
            ];
        }, array_values($winners));

        usort($benefits, fn (array $a, array $b): int => $a['label'] <=> $b['label']);

        return $benefits;
    }

    public function redeemCapabilityVoucher(RedeemCapabilityVoucherRequest $request): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        $organization = $this->currentOrganization->get();
        Gate::authorize('subscribe', $organization);

        try {
            $grant = $this->capabilityVoucherRedemptions->handle((string) $request->validated('capability_code'), $organization, $this->user($request));
        } catch (CapabilityVoucherUnavailable $exception) {
            return back()->withErrors(['capability_code' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Capacidades disponíveis até :date.', ['date' => $grant->expires_at->format('d/m/Y')])]);

        return to_route('settings.plan.edit');
    }

    /**
     * O único campo "Tem um código?" da página do Plano — resolve por
     * EXISTÊNCIA, nunca por adivinhação: pertence ao universo capability
     * (`capability_vouchers`) sempre que uma linha existir aí, seja qual for o
     * seu estado, e só cai para o universo comercial (`vouchers`) quando não
     * existir nenhuma. Um código que exista nas duas tabelas (não devia
     * acontecer — ver as verificações cruzadas na emissão — mas pode ter sido
     * emitido antes delas) resolve-se sempre para capability, nunca comercial.
     *
     * O plano-alvo é sempre 'pro', fixo no servidor: este formulário não tem
     * campo de plano.
     */
    public function redeemCode(RedeemUnifiedCodeRequest $request): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        $organization = $this->currentOrganization->get();
        Gate::authorize('subscribe', $organization);

        $code = (string) $request->validated('code');

        if (CapabilityVoucher::query()->code($code)->exists()) {
            try {
                $grant = $this->capabilityVoucherRedemptions->handle($code, $organization, $this->user($request));
            } catch (CapabilityVoucherUnavailable $exception) {
                return back()->withErrors(['code' => $exception->getMessage()]);
            }

            $moduleCount = $grant->modules()->count();

            Inertia::flash('toast', [
                'type' => 'success',
                'message' => trans_choice(
                    'Este código ativou acesso temporário a :count funcionalidade até :date.|Este código ativou acesso temporário a :count funcionalidades até :date.',
                    $moduleCount,
                    ['count' => $moduleCount, 'date' => $grant->expires_at->format('d/m/Y')],
                ),
            ]);

            return to_route('settings.plan.edit');
        }

        if (Voucher::query()->code($code)->exists()) {
            $target = Plan::where('key', 'pro')->firstOrFail();

            return $this->redeemCommercialVoucher($code, $target, $organization, $request, 'code');
        }

        return back()->withErrors(['code' => __('Este código não é válido ou já não está disponível.')]);
    }

    /**
     * No validated input at all: every request field is ignored, on purpose —
     * the request body carries nothing this action is allowed to read. Every
     * date, the plan chosen, and which organization is affected are resolved
     * server-side, from `now()`, `TrialPolicy` and `CurrentOrganization`.
     */
    public function activateTrial(Request $request): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);

        try {
            $trial = $this->activateProTrial->activate($request->user(), $this->currentOrganization->get());
        } catch (TrialException $exception) {
            return back()->withErrors(['trial' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('O período experimental Pro foi ativado até :date.', ['date' => $trial->ends_at->format('d/m/Y')]),
        ]);

        return to_route('settings.plan.edit');
    }

    /**
     * Resgatar um voucher `free_until` — o único tipo que não passa pelo
     * checkout, porque não define uma quantia: define um TERMO.
     *
     * O PLANO-ALVO VEM DO PEDIDO, EXPLÍCITO — nunca do voucher. `plan_id` no
     * voucher é uma restrição sobre o alvo, e é contra o alvo pedido que se
     * verifica; um código nunca decide sozinho para que plano uma conta vai. O
     * Institucional continua fora: não está disponível para adesão, com ou sem
     * código, e é a mesma recusa do checkout (não há preço, não há adesão).
     *
     * O RESGATE E A MUDANÇA DE PLANO ACONTECEM NA MESMA TRANSAÇÃO, e a mudança
     * usa o mecanismo normal (`ChangeOrganizationPlan::to()`) com os termos
     * congelados do resgate: `Voucher / 0 / :moeda / none / free_until`. Nada
     * aqui toca em versões de plano nem em módulos.
     */
    public function redeemVoucher(Request $request): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);

        $organization = $this->currentOrganization->get();
        Gate::authorize('subscribe', $organization);

        $validated = $request->validate([
            'voucher_code' => ['required', 'string', 'max:64'],
            'plan_key' => ['required', 'string', Rule::exists('plans', 'key')],
        ]);

        $target = Plan::where('key', $validated['plan_key'])->firstOrFail();

        return $this->redeemCommercialVoucher($validated['voucher_code'], $target, $organization, $request, 'voucher_code');
    }

    /**
     * O RESGATE E A MUDANÇA DE PLANO ACONTECEM NA MESMA TRANSAÇÃO, partilhada
     * pelo endpoint antigo (`redeemVoucher`, alvo explícito no pedido) e pelo
     * campo único (`redeemCode`, alvo sempre 'pro'). `$errorField` é o único
     * ponto onde os dois divergem: cada chamador mostra o erro na chave do seu
     * próprio formulário.
     */
    protected function redeemCommercialVoucher(string $rawCode, Plan $target, Organization $organization, Request $request, string $errorField): RedirectResponse
    {
        if ($target->key === 'institutional') {
            return back()->withErrors([$errorField => __(
                'O plano Institucional ainda não está disponível para adesão — fale connosco.',
            )]);
        }

        $resolution = $this->vouchers->resolve($rawCode, $organization, $target);

        if (! $resolution->isValid() || $resolution->voucher === null) {
            return back()->withErrors([$errorField => $this->vouchers->messageFor($resolution->outcome)]);
        }

        if ($resolution->voucher->benefit_type !== VoucherBenefitType::FreeUntil) {
            return back()->withErrors([$errorField => __(
                'Este código define um preço e resgata-se no checkout, não aqui.',
            )]);
        }

        try {
            $subscription = DB::transaction(function () use ($resolution, $organization, $request, $target) {
                $redemption = $this->voucherRedemptions->redeemFreeUntil(
                    $resolution->voucher,
                    $organization,
                    $request->user(),
                    $target,
                );

                $subscription = $this->changePlan->to($organization, $target, new ContractedTerms(
                    condition: CommercialCondition::Voucher,
                    priceCents: 0,
                    currency: (string) config('billing.currency'),
                    billingPeriod: BillingPeriod::None,
                    termEndsAt: $redemption->result_term_ends_at,
                ));

                $redemption->forceFill(['organization_subscription_id' => $subscription->getKey()])->save();

                return $subscription;
            });
        } catch (VoucherUnavailable $exception) {
            return back()->withErrors([$errorField => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Voucher aplicado: :plan gratuito até :date.', [
                'plan' => $subscription->plan->name,
                'date' => $subscription->commercial_term_ends_at?->format('d/m/Y') ?? '—',
            ]),
        ]);

        return to_route('settings.plan.edit');
    }

    /**
     * A oferta de subscrição por transferência, ou null quando não há nenhuma.
     *
     * NULL EM MAIS CASOS DO QUE PARECE, e cada um por uma razão diferente: quem
     * já tem Pro não tem o que comprar; o Institucional é sob consulta; quem não
     * é dono da conta não compra em nome dela; e sem IBAN configurado um botão
     * levaria a um ecrã com o campo em branco.
     *
     * @return array{price: string, standardPrice: string, isFounder: bool, isRenewal: bool, seatsRemaining: int, pendingUlid: ?string, pendingReference: ?string}|null
     */
    protected function subscribeOffer(Organization $organization, ?User $user, string $state): ?array
    {
        // Um Pro pago não tem o que comprar, excepto um fundador a renovar.
        $renewable = $state === 'pro_active' && $this->renewalIsDue($organization);

        if (! $renewable && ! in_array($state, ['eligible', 'trial_active', 'trial_expired', 'unavailable'], true)) {
            return null;
        }

        // Já pago e ainda fora da janela: não há nada a pedir.
        if ($this->transferRequests->validPendingFor($organization) === null
            && $this->transferRequests->paidBeyondRenewalWindow($organization) !== null) {
            return null;
        }

        if ($user === null || ! $user->owns($organization)) {
            return null;
        }

        if (! config('billing.bank_transfer.enabled') || blank(config('billing.bank_transfer.iban'))) {
            return null;
        }

        $plan = Plan::where('key', 'pro')->first();

        if ($plan === null || config('billing.prices.pro') === null) {
            return null;
        }

        $pendente = $this->transferRequests->validPendingFor($organization);
        $quote = $this->transferRequests->quoteFor($organization, $plan);

        return [
            'price' => $this->money($quote->cents),
            'standardPrice' => $this->money($quote->regularCents),
            'isFounder' => $quote->kind === Quote::FOUNDER,
            'isRenewal' => $quote->kind === Quote::FOUNDER_RENEWAL,
            'seatsRemaining' => $this->founder->remaining(),
            'pendingUlid' => $pendente?->ulid,
            'pendingReference' => $pendente?->provider_reference,
        ];
    }

    protected function renewalIsDue(Organization $organization): bool
    {
        $standing = $this->founderStanding->for($organization);

        return $standing->coveredUntil !== null
            && Carbon::now()->greaterThanOrEqualTo(
                $standing->coveredUntil->copy()->subDays((int) config('billing.founder.renewal_notice_days')),
            );
    }

    /**
     * A identificação discreta «Membro Fundador», com o estado do desconto.
     *
     * @return array{discountActive: bool, keepsPrice: bool, coveredUntil: ?string, renewalPrice: string, discountPercent: int, legacyUntil: ?string, noticeDays: int, pendingRenewal: bool}|null
     */
    protected function founderMembership(Organization $organization): ?array
    {
        $standing = $this->founderStanding->for($organization);

        if (! $standing->isMember) {
            return null;
        }

        return [
            'discountActive' => $standing->hasRenewalDiscount,
            'coveredUntil' => $standing->coveredUntil?->toIso8601String(),
            'keepsPrice' => $this->founderStanding->keepsFounderPrice($organization),
            'renewalPrice' => $this->money($this->offer->renewalCentsFor($organization)),
            'discountPercent' => (int) config('billing.founder.renewal_discount_percent'),
            'legacyUntil' => CommercialOffer::legacyUntilLabel(),
            'noticeDays' => (int) config('billing.founder.renewal_notice_days'),
            'pendingRenewal' => ($this->transferRequests->validPendingFor($organization)?->metadata[FounderStanding::RENEWAL_FLAG] ?? false) === true,
        ];
    }

    protected function money(int $cents): string
    {
        return number_format($cents / 100, 2, ',', ' ').' €';
    }

    protected function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    /**
     * @return array{starts_at: string, ends_at: string, days_remaining: int, starts_on: string, ends_on: string}
     */
    protected function trialPayload(OrganizationSubscription $trial, Organization $organization): array
    {
        $schedule = app(TrialReminderSchedule::class);
        $timezone = $organization->timezone ?: (string) config('app.timezone');

        return [
            'starts_at' => $trial->starts_at->toIso8601String(),
            'ends_at' => $trial->ends_at->toIso8601String(),
            // Dias civis no fuso da organização — a mesma contagem do aviso de fim
            // do período experimental, para a página nunca dizer dois números.
            // Nunca negativo.
            'days_remaining' => max(0, $schedule->daysLeft($trial->ends_at, $timezone)),
            // DD/MM/AAAA no fuso da organização, como o aviso.
            'starts_on' => $schedule->date($trial->starts_at, $timezone),
            'ends_on' => $schedule->date($trial->ends_at, $timezone),
        ];
    }
}
