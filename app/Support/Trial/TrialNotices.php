<?php

namespace App\Support\Trial;

use App\Actions\Commercial\RequestBankTransferPayment;
use App\Models\CommercialCondition;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\OrganizationType;
use App\Models\Plan;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionStatus;
use App\Models\TrialReminder;
use App\Models\TrialReminderStage;
use App\Models\User;
use App\Support\Commercial\CheckoutUnavailable;
use App\Support\Commercial\CommercialOffer;
use App\Support\Commercial\FounderStanding;
use App\Support\Commercial\Quote;
use App\Support\Entitlements\Entitlements;
use App\Support\Usage\UsageClassification;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Os avisos de fim do período experimental Pro: QUEM os recebe, QUAL está em
 * vigor e O QUE dizem. Um só sítio para a faixa, o Painel, o Plano, o comando
 * dos emails e o Backoffice — os cinco nunca podem discordar sobre a mesma
 * conta.
 *
 * SÓ O PERÍODO EXPERIMENTAL COMERCIAL PRO. É a linha `status = Trial`, que só
 * `ChangeOrganizationPlan::startProTrial()` cria (a experiência voluntária de
 * uma conta pessoal). As fases experimentais gratuitas da Educação Especial e
 * do Ensino Superior e as concessões administrativas são grants, overrides ou
 * mudanças de plano feitas por um operador — nunca uma linha Trial —, por isso
 * ficam fora por construção, sem lista de exclusões a desatualizar.
 *
 * O AVISO CALCULA-SE NO MOMENTO. Não espera pelo comando agendado: aparece
 * assim que a etapa começa e desaparece sozinho quando a conta adere ao Pro,
 * perde a elegibilidade ou a data do fim muda. A linha `trial_reminders`
 * regista a comunicação (e a dispensa e o email), não decide se o aviso
 * existe.
 *
 * Excluídas, em qualquer canal: contas de teste e de demonstração
 * (`is_test_account`, a conta de demonstração interna `is_internal_demo`, e a
 * classificação de utilização «Teste e demonstração» ou «Interna»,
 * `usage_classification`); contas suspensas;
 * contas ou organizações encerradas ou em encerramento; e quem já tem o Pro
 * pago, outro Pro ou o Institucional em vigor ou agendado.
 */
final class TrialNotices
{
    public function __construct(
        protected Entitlements $entitlements,
        protected TrialReminderSchedule $schedule,
        protected TrialReminderMessages $messages,
        protected FounderStanding $standing,
        protected RequestBankTransferPayment $transfers,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('trial.reminders.enabled', true);
    }

    public static function emailsEnabled(): bool
    {
        return self::enabled() && (bool) config('trial.reminders.emails_enabled', true);
    }

    /** O período experimental Pro da organização (há no máximo um por conta), ou null. */
    public function trialOf(Organization $organization): ?OrganizationSubscription
    {
        return OrganizationSubscription::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('status', SubscriptionStatus::Trial)
            ->orderByDesc('starts_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Pode haver aviso a esta distância do fim? Só datas, sem consultas: um
     * período a mais de uma semana do fim, ou terminado há mais do que a
     * janela do aviso do fim, não tem nada a dizer e não custa mais nada.
     */
    public function withinReach(OrganizationSubscription $trial, string $timezone, ?CarbonInterface $now = null): bool
    {
        if ($trial->ends_at === null) {
            return false;
        }

        $now = CarbonImmutable::instance($now ?? CarbonImmutable::now());

        if ($now->greaterThanOrEqualTo($trial->ends_at)) {
            return $now->lessThan(CarbonImmutable::instance($trial->ends_at)->addDays((int) config('trial.reminders.ended_notice_days', 7)));
        }

        return $this->schedule->daysLeft($trial->ends_at, $timezone, $now) <= 7;
    }

    /**
     * @param  Collection<int, OrganizationSubscription>|null  $subscriptions  todas as subscrições da organização, se quem chama já as tiver
     * @param  Collection<int, SubscriptionPayment>|null  $payments  os pagamentos da organização, se quem chama já os tiver
     */
    public function assess(Organization $organization, OrganizationSubscription $trial, ?CarbonInterface $now = null, ?Collection $subscriptions = null, ?Collection $payments = null): TrialReminderState
    {
        $now = CarbonImmutable::instance($now ?? CarbonImmutable::now());
        $timezone = $organization->timezone ?: (string) config('app.timezone');
        $owner = $organization->owner;

        $subscriptions ??= OrganizationSubscription::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->with('plan')
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get();

        $inForce = $trial->ends_at !== null && $this->grantsAt($trial, $now);
        $current = $subscriptions->last(fn (OrganizationSubscription $subscription): bool => $this->grantsAt($subscription, $now));
        // «Regressou ao Base» só quando o Base JÁ está em vigor: o aviso do fim
        // nunca anuncia o que ainda não aconteceu.
        $naturallyEnded = ! $inForce
            && $trial->ends_at !== null
            && $now->greaterThanOrEqualTo($trial->ends_at)
            && $current !== null
            && $current->status === SubscriptionStatus::Active
            && $current->plan?->key === 'base';

        $exclusion = $this->exclusion($organization, $owner, $trial, $subscriptions, $now, $payments);
        $daysLeft = $trial->ends_at === null ? 0 : $this->schedule->daysLeft($trial->ends_at, $timezone, $now);

        $stage = $exclusion !== null || $trial->ends_at === null
            ? null
            : $this->schedule->stageAt($trial->ends_at, $timezone, $inForce, $naturallyEnded, $now);

        return new TrialReminderState(
            organization: $organization,
            trial: $trial,
            owner: $owner,
            timezone: $timezone,
            inForce: $inForce,
            naturallyEnded: $naturallyEnded,
            daysLeft: $daysLeft,
            stage: $stage,
            exclusion: $exclusion,
            now: $now,
        );
    }

    /**
     * O aviso para quem está a ver a página, ou null.
     *
     * Só o responsável pela conta pessoal o vê, e nunca numa sessão de suporte
     * técnico (quem lá está não é o professor, e dispensar por ele seria
     * decidir por ele).
     *
     * @return array<string, mixed>|null
     */
    public function forViewer(Organization $organization, User $viewer, bool $impersonating = false, bool $full = true): ?array
    {
        if (! self::enabled() || $impersonating) {
            return null;
        }

        if ($organization->type !== OrganizationType::Personal || ! $viewer->owns($organization)) {
            return null;
        }

        // As subscrições que a resolução dos direitos já leu neste pedido: para
        // quem não tem período experimental, o aviso custa ZERO consultas.
        $subscriptions = $this->entitlements->subscriptionsFor($organization);
        /** @var OrganizationSubscription|null $trial */
        $trial = $subscriptions->first(fn (OrganizationSubscription $subscription): bool => $subscription->status === SubscriptionStatus::Trial);
        $timezone = $organization->timezone ?: (string) config('app.timezone');

        if ($trial === null || ! $this->withinReach($trial, $timezone)) {
            return null;
        }

        // Daqui para a frente só quem está perto do fim do período experimental.
        $ordered = $subscriptions->sortBy([['starts_at', 'asc'], ['id', 'asc']])->values();
        $ordered->loadMissing('plan');
        $state = $this->assess($organization, $trial, null, $ordered);

        if ($state->stage === null) {
            return null;
        }

        return $this->payload($state, $viewer, $full);
    }

    /**
     * O mesmo, para a prop partilhada: um erro aqui fica no registo técnico e
     * nunca deita abaixo a página — um aviso comercial não pode impedir ninguém
     * de trabalhar.
     *
     * @return array<string, mixed>|null
     */
    public function safelyForViewer(Organization $organization, User $viewer, bool $full): ?array
    {
        try {
            return $this->forViewer($organization, $viewer, false, $full);
        } catch (Throwable $exception) {
            // Só ids e a classe: a mensagem de uma exceção pode trazer um endereço.
            Log::error('trial_notices.viewer_failed', [
                'organization_id' => $organization->getKey(),
                'exception' => $exception::class,
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]);

            return null;
        }
    }

    /**
     * O aviso pronto a desenhar.
     *
     * `$full = false` é a faixa das outras páginas: só a linha, a data e as
     * dispensas — sem o pedido em validação, a oferta e os botões, que custam
     * consultas e só o Painel e o Plano mostram.
     *
     * @return array<string, mixed>
     */
    public function payload(TrialReminderState $state, User $viewer, bool $full = true): array
    {
        /** @var TrialReminderStage $stage */
        $stage = $state->stage;
        $endDate = $this->schedule->date($state->endsAt(), $state->timezone);

        // Escopado à organização em curso: só se chama dentro de um pedido dela.
        // Uma dispensa vale para a data de fim em que foi feita: se a data mudar,
        // o aviso volta (TrialReminderRecorder::record repõe a linha).
        $reminder = TrialReminder::query()
            ->where('organization_subscription_id', $state->trial->getKey())
            ->where('stage', $stage)
            ->first();
        // O mesmo dia civil do fim (Lisboa) que a linha registou: só uma data nova recomeça a etapa.
        $current = $reminder !== null && TrialReminderRecorder::sameEndDay($reminder->trial_ends_at, $state->endsAt());

        $pending = $full ? $this->transfers->validPendingFor($state->organization) : null;
        $checkout = $full && $this->checkoutAvailable($state->organization, $viewer);
        $text = $this->messages->inApp($stage, $state->daysLeft, $endDate, $pending !== null);

        return [
            'stage' => $stage->value,
            'title' => $text['title'],
            'paragraphs' => $text['paragraphs'],
            'strip' => $this->messages->strip($stage, $state->daysLeft, $endDate),
            'compact' => $this->messages->compact($stage, $state->daysLeft, $endDate),
            'endsAt' => $endDate,
            'daysLeft' => max(0, $state->daysLeft),
            // Dispensado no Painel (o aviso inteiro): sai do Painel e da faixa.
            'dismissed' => $current && $reminder->dismissed_at !== null,
            // Dispensado só na faixa: o cartão do Painel continua.
            'stripDismissed' => $current && ($reminder->dismissed_at !== null || $reminder->strip_dismissed_at !== null),
            // Já pediu a adesão: não se convida a pedir outra vez.
            'pending' => $pending === null ? null : [
                'message' => 'O seu pedido de adesão está em validação.',
                'label' => 'Ver os dados para pagamento',
                'href' => '/settings/plan/checkout/'.$pending->ulid,
            ],
            'offer' => $pending === null && $checkout ? $this->offer($state->organization, $stage === TrialReminderStage::Ended) : null,
            'actions' => $full ? $this->actions($stage, $pending === null, $checkout) : [],
            'dismissUrl' => '/settings/plan/trial-notice/'.$stage->value.'/dismissal',
        ];
    }

    /**
     * O resultado de um período experimental, para o Backoffice — a MESMA regra
     * na linha de cada conta e nos indicadores agregados, e independente do
     * motivo por que uma conta não recebe avisos:
     *
     *  - `ongoing`: o período experimental está em vigor;
     *  - `converted`: aderiu ao Pro, COM PAGAMENTO — entrou um pagamento
     *    recebido (`paid`) no dia civil do início do período ou depois
     *    (`$paidAfterStart`, calculado por quem chama);
     *  - `voucher`: teve depois o Pro por oferta (voucher), sem pagamento —
     *    fora da taxa de conversão, contado à parte;
     *  - `base`: está agora no Base;
     *  - `institutional`: passou ao Institucional;
     *  - `granted`: tem o Pro por concessão administrativa;
     *  - `unpaid_pro`: tem o Pro sem pagamento nem condição que o explique;
     *  - `suspended`: está suspensa;
     *  - `other`: sem plano em vigor.
     *
     * @param  Collection<int, OrganizationSubscription>  $subscriptions  todas as da organização, com `plan`
     */
    public static function outcomeOf(OrganizationSubscription $trial, Collection $subscriptions, bool $paidAfterStart, CarbonInterface $now): string
    {
        $grants = fn (OrganizationSubscription $subscription): bool => $subscription->status->grantsAccess()
            && $subscription->starts_at->lessThanOrEqualTo($now)
            && ($subscription->ends_at === null || $subscription->ends_at->greaterThan($now));

        if ($trial->ends_at !== null && $grants($trial)) {
            return 'ongoing';
        }

        // Os Pro que entraram em vigor depois do início do período (não o próprio,
        // nem uma mudança anulada antes de começar).
        $laterPro = $subscriptions->filter(fn (OrganizationSubscription $subscription): bool => ! $subscription->is($trial)
            && $subscription->status !== SubscriptionStatus::Trial
            && $subscription->plan?->key === 'pro'
            && $subscription->starts_at->greaterThanOrEqualTo($trial->starts_at)
            && $subscription->starts_at->lessThanOrEqualTo($now)
            && ($subscription->ends_at === null || $subscription->ends_at->greaterThan($subscription->starts_at)));

        if ($paidAfterStart) {
            return 'converted';
        }

        if ($laterPro->contains(fn (OrganizationSubscription $subscription): bool => $subscription->commercial_condition === CommercialCondition::Voucher)) {
            return 'voucher';
        }

        $current = $subscriptions->last($grants);

        return match (true) {
            $current === null => $subscriptions->contains(fn (OrganizationSubscription $subscription): bool => $subscription->status === SubscriptionStatus::Suspended
                && $subscription->starts_at->lessThanOrEqualTo($now)
                && ($subscription->ends_at === null || $subscription->ends_at->greaterThan($now))) ? 'suspended' : 'other',
            $current->plan?->key === 'base' => 'base',
            $current->plan?->key === 'institutional' => 'institutional',
            // Um Pro em vigor sem pagamento: por concessão administrativa, ou sem condição registada.
            $current->plan?->key === 'pro' && $current->commercial_condition === CommercialCondition::AdminGrant => 'granted',
            $current->plan?->key === 'pro' => 'unpaid_pro',
            default => 'other',
        };
    }

    /**
     * Uma conta de teste, de demonstração ou interna: nunca recebe avisos nem conta nos indicadores. A conta de
     * demonstração interna (`is_internal_demo`) está fora por si só, qualquer que seja a marca comercial.
     */
    public static function isTestOrInternal(Organization $organization): bool
    {
        return $organization->isInternalDemo()
            || $organization->isPilotSandbox()
            || $organization->is_test_account
            || in_array($organization->usage_classification, [UsageClassification::Test->value, UsageClassification::Internal->value], true);
    }

    /**
     * @param  Collection<int, OrganizationSubscription>  $subscriptions
     */
    /**
     * @param  Collection<int, OrganizationSubscription>  $subscriptions
     * @param  Collection<int, SubscriptionPayment>|null  $payments  os pagamentos da organização, se quem chama já os tiver (o Backoffice, para não consultar por conta)
     */
    protected function exclusion(Organization $organization, ?User $owner, OrganizationSubscription $trial, Collection $subscriptions, CarbonImmutable $now, ?Collection $payments = null): ?string
    {
        if ($organization->type !== OrganizationType::Personal) {
            return TrialReminderState::EXCLUDED_NOT_PERSONAL;
        }

        if (self::isTestOrInternal($organization)) {
            return TrialReminderState::EXCLUDED_TEST_ACCOUNT;
        }

        if ($organization->isClosureRequested()
            || $owner === null
            || $owner->isDeactivated()
            || $owner->isClosureRequested()
            || $owner->anonymized_at !== null) {
            return TrialReminderState::EXCLUDED_CLOSING;
        }

        $suspended = $subscriptions->contains(fn (OrganizationSubscription $subscription): bool => $subscription->status === SubscriptionStatus::Suspended
            && $subscription->starts_at->lessThanOrEqualTo($now)
            && ($subscription->ends_at === null || $subscription->ends_at->greaterThan($now)));

        if ($suspended) {
            return TrialReminderState::EXCLUDED_SUSPENDED;
        }

        // Outro Pro, ou o Institucional, em vigor ou já agendado: aderiu (ou
        // tem direitos equivalentes). Um intervalo colapsado (fim = início) é
        // uma mudança anulada e não conta.
        $otherPaidPlan = $subscriptions->contains(fn (OrganizationSubscription $subscription): bool => ! $subscription->is($trial)
            && $subscription->status !== SubscriptionStatus::Trial
            && $subscription->status->grantsAccess()
            && in_array($subscription->plan?->key, ['pro', 'institutional'], true)
            && ($subscription->ends_at === null
                || ($subscription->ends_at->greaterThan($now) && $subscription->ends_at->greaterThan($subscription->starts_at))));

        if ($otherPaidPlan) {
            return TrialReminderState::EXCLUDED_CONVERTED;
        }

        $paidUntil = $payments === null
            ? $this->standing->paidCoverage($organization)
            : $this->standing->paidCoverageFrom($payments);

        if ($paidUntil !== null && CarbonImmutable::instance($paidUntil)->endOfDay()->greaterThan($now)) {
            return TrialReminderState::EXCLUDED_PAID;
        }

        return null;
    }

    protected function grantsAt(OrganizationSubscription $subscription, CarbonImmutable $now): bool
    {
        return $subscription->status->grantsAccess()
            && $subscription->starts_at->lessThanOrEqualTo($now)
            && ($subscription->ends_at === null || $subscription->ends_at->greaterThan($now));
    }

    /**
     * O percurso de adesão existente (o checkout por transferência) está aberto
     * a quem vê? As mesmas condições da página do Plano: dono da conta, a
     * transferência ligada, com IBAN, e um preço para o Pro.
     */
    protected function checkoutAvailable(Organization $organization, User $viewer): bool
    {
        return $viewer->can('subscribe', $organization)
            && (bool) config('billing.bank_transfer.enabled')
            && filled(config('billing.bank_transfer.iban'))
            && config('billing.prices.pro') !== null;
    }

    /**
     * A referência comercial, sempre da configuração em vigor: a condição
     * Membro Fundador enquanto está de facto disponível para esta conta (o
     * mesmo orçamento que o checkout faria), e a oferta regular quando não
     * está. Sem contagem de lugares nem prazos: nada de falsa urgência.
     *
     * @return array{kind: string, title: string, text: string}|null
     */
    protected function offer(Organization $organization, bool $afterEnd = false): ?array
    {
        $plan = Plan::query()->where('key', 'pro')->first();

        if ($plan === null) {
            return null;
        }

        try {
            $quote = $this->transfers->quoteFor($organization, $plan);
        } catch (CheckoutUnavailable) {
            return null;
        }

        $months = (int) config('billing.period_months', 12);
        $price = CommercialOffer::money($quote->cents);

        if ($quote->kind === Quote::FOUNDER) {
            return [
                'kind' => 'founder',
                'title' => 'Ainda pode tornar-se Membro Fundador',
                // Depois do fim já não se «continua»: volta-se ao Pro.
                'text' => $afterEnd
                    ? "Aproveite as condições especiais de lançamento e volte ao Lapispro Pro por apenas {$price} nos primeiros {$months} meses, preço final, sem renovação automática."
                    : "Aproveite as condições especiais de lançamento e continue a utilizar o Lapispro Pro por apenas {$price} nos primeiros {$months} meses, preço final, sem renovação automática.",
            ];
        }

        return [
            'kind' => 'regular',
            'title' => 'Plano Pro',
            'text' => "O plano Pro custa {$price} por {$months} meses, preço final, sem renovação automática.",
        ];
    }

    /**
     * Os botões aprovados para cada etapa. «Aderir» leva ao checkout existente;
     * sem checkout disponível, ao Plano. Com um pedido em validação, nenhum
     * botão de adesão (o aviso mostra o pedido).
     *
     * @return list<array{label: string, href?: string, dismiss?: bool, primary: bool, id: string}>
     */
    protected function actions(TrialReminderStage $stage, bool $mayAdhere, bool $checkout): array
    {
        $adhereHref = $checkout ? '/settings/plan/checkout' : '/settings/plan';
        $adhere = fn (string $label, string $id): array => $checkout
            ? ['label' => $label, 'href' => $adhereHref, 'primary' => true, 'id' => $id]
            : ['label' => 'Ver o plano', 'href' => $adhereHref, 'primary' => true, 'id' => $id];

        $advantages = ['label' => 'Conhecer as vantagens do Pro', 'href' => '/planos#comparar', 'primary' => false, 'id' => 'advantages'];

        return array_values(array_filter(match ($stage) {
            TrialReminderStage::SevenDays => [$advantages, $mayAdhere ? $adhere('Aderir ao Pro', 'adhere') : null],
            TrialReminderStage::ThreeDays => [$mayAdhere ? $adhere('Continuar com o Pro', 'adhere') : null],
            TrialReminderStage::OneDay => [$mayAdhere ? $adhere('Aderir ao Pro', 'adhere') : null],
            TrialReminderStage::Ended => [
                $mayAdhere ? $adhere('Voltar ao Pro', 'adhere') : null,
                ['label' => 'Continuar no Base', 'dismiss' => true, 'primary' => false, 'id' => 'stay-base'],
            ],
        }));
    }
}
