<?php

namespace App\Support\Trial;

use App\Models\CommercialCondition;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\PaymentStatus;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionStatus;
use App\Models\TrialReminder;
use App\Models\TrialReminderEmailStatus;
use App\Support\Usage\UsageClassification;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * O período experimental Pro visto do Backoffice: por conta (datas, dias que
 * faltam, avisos comunicados, próximo aviso, resultado) e em agregado
 * (ativos, terminados, conversões, regresso ao Base), por intervalo de datas.
 *
 * SÓ DADOS QUE JÁ EXISTEM: as subscrições (o período experimental, o que veio
 * depois) e o registo dos avisos. Não há rastreamento novo — nada sobre o que
 * a pessoa abriu, clicou ou leu. «Aderiu ao Pro» quer dizer que a conta teve
 * depois um Pro (ou o Institucional) que entrou em vigor; é o mesmo facto que a
 * ficha comercial já mostra.
 *
 * Fora da tenancy, como o resto do Backoffice: cada leitura diz
 * `withoutGlobalScope('organization')`.
 */
final class TrialBackoffice
{
    /** As janelas do filtro «termina…»: horas, ou dias civis. */
    public const ENDING_WINDOWS = ['24h' => 'hours:24', '3d' => 'days:3', '7d' => 'days:7'];

    /** Até quando vai uma janela do filtro, a partir de agora. */
    public static function endingWindowUntil(string $window, CarbonInterface $now): CarbonInterface
    {
        [$unit, $amount] = explode(':', self::ENDING_WINDOWS[$window] ?? 'hours:0');

        return $unit === 'hours'
            ? CarbonImmutable::instance($now)->addHours((int) $amount)
            : CarbonImmutable::instance($now)->setTimezone((string) config('app.timezone'))->addDays((int) $amount)->endOfDay();
    }

    public function __construct(
        protected TrialNotices $notices,
        protected TrialReminderSchedule $schedule,
    ) {}

    /**
     * Uma linha por organização que teve um período experimental Pro.
     *
     * @param  Collection<int, Organization>  $organizations  com `owner` carregado
     * @return array<int, array<string, mixed>> por id de organização
     */
    public function rows(Collection $organizations): array
    {
        $ids = $organizations->map(fn (Organization $organization): int => $organization->getKey())->values()->all();

        if ($ids === []) {
            return [];
        }

        $subscriptions = OrganizationSubscription::query()
            ->withoutGlobalScope('organization')
            ->whereIn('organization_id', $ids)
            ->with('plan')
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get()
            ->groupBy('organization_id');

        $trials = $subscriptions->map(fn (Collection $rows) => $rows->last(fn (OrganizationSubscription $subscription): bool => $subscription->status === SubscriptionStatus::Trial))
            ->filter();

        if ($trials->isEmpty()) {
            return [];
        }

        $reminders = TrialReminder::query()
            ->withoutGlobalScope('organization')
            ->whereIn('organization_subscription_id', $trials->map(fn (OrganizationSubscription $trial): int => $trial->getKey())->values()->all())
            ->get()
            ->groupBy('organization_subscription_id');

        // Os pagamentos de todas as contas da página numa consulta: servem a
        // exclusão «Pro já pago» e o resultado, sem uma consulta por conta.
        $payments = SubscriptionPayment::query()
            ->withoutGlobalScope('organization')
            ->whereIn('organization_id', $trials->keys()->all())
            ->orderBy('paid_at')
            ->orderBy('id')
            ->get()
            ->groupBy('organization_id');

        $now = CarbonImmutable::now();
        $rows = [];

        foreach ($organizations as $organization) {
            /** @var OrganizationSubscription|null $trial */
            $trial = $trials->get($organization->getKey());

            if ($trial === null || $trial->ends_at === null) {
                continue;
            }

            $all = $subscriptions->get($organization->getKey());
            $theirPayments = $payments->get($organization->getKey(), new EloquentCollection);
            $state = $this->notices->assess($organization, $trial, $now, $all, $theirPayments);
            // Pelo dia civil (Lisboa): um pagamento datado do dia em que o período começou conta.
            $startDay = $trial->starts_at->copy()->setTimezone('Europe/Lisbon')->format('Y-m-d');
            $paidAfterStart = $theirPayments->contains(fn (SubscriptionPayment $payment): bool => $payment->status === PaymentStatus::Paid
                && $payment->paid_at !== null
                && $payment->paid_at->copy()->setTimezone('Europe/Lisbon')->format('Y-m-d') >= $startDay);
            $outcome = TrialNotices::outcomeOf($trial, $all, $paidAfterStart, $now);
            $rows[$organization->getKey()] = $this->row($state, $outcome, $reminders->get($trial->getKey(), collect()));
        }

        return $rows;
    }

    /**
     * @param  Collection<int, TrialReminder>  $reminders
     * @return array<string, mixed>
     */
    protected function row(TrialReminderState $state, string $outcome, Collection $reminders): array
    {
        $timezone = $state->timezone;
        // Só se prevê um aviso que vai mesmo aparecer: com os avisos ligados e a conta elegível.
        $next = $state->inForce && $state->exclusion === null && TrialNotices::enabled()
            ? $this->schedule->next($state->endsAt(), $timezone, $state->now)
            : null;
        $emailPossible = TrialNotices::emailsEnabled() && $state->owner?->hasVerifiedEmail() === true;

        return [
            'starts_at' => $this->schedule->date($state->trial->starts_at, $timezone),
            'ends_at' => $this->schedule->date($state->endsAt(), $timezone),
            'in_force' => $state->inForce,
            'days_left' => $state->inForce ? max(0, $state->daysLeft) : null,
            'current_stage' => $state->stage?->label(),
            'sent' => $reminders
                ->sortBy(fn (TrialReminder $reminder): int => $reminder->stage->order())
                ->map(fn (TrialReminder $reminder): array => [
                    'stage' => $reminder->stage->value,
                    'label' => $reminder->stage->label(),
                    'at' => $this->schedule->date($reminder->notified_at, $timezone),
                    'email' => $this->emailLabel($reminder, $timezone),
                    'email_status' => $reminder->email_status?->value,
                    'dismissed' => $reminder->dismissed_at !== null || $reminder->strip_dismissed_at !== null,
                ])
                ->values()
                ->all(),
            'next' => $next === null ? null : [
                'label' => $next['stage']->label(),
                'at' => $this->schedule->date($next['at'], $timezone),
                'email' => $next['stage']->sendsEmail() && $emailPossible,
            ],
            'outcome' => $outcome,
            'outcome_label' => self::outcomeLabel($outcome),
            // Porque não recebe avisos — só quando não é por já ter aderido (que o resultado já diz).
            // (Uma conta que pagou ainda durante o período experimental continua «Em curso»
            // e diz aqui porque não recebe avisos.)
            'excluded' => $state->exclusion === null || in_array($outcome, ['converted', 'voucher', 'institutional', 'granted', 'unpaid_pro'], true)
                ? null
                : self::exclusionLabel($state->exclusion),
        ];
    }

    /**
     * O estado do email de uma etapa para o Backoffice e o CSV. Uma falha ou um
     * envio em curso diz-se sempre (com o envio anterior a seguir, se houve);
     * de resto, havendo envio, a data dele.
     */
    protected function emailLabel(TrialReminder $reminder, string $timezone): ?string
    {
        $sentAt = $reminder->email_sent_at === null ? null : $this->schedule->date($reminder->email_sent_at, $timezone);

        if (in_array($reminder->email_status, [TrialReminderEmailStatus::Failed, TrialReminderEmailStatus::Sending], true)) {
            return $reminder->email_status->label().($sentAt === null ? '' : ', enviado antes em '.$sentAt);
        }

        return $sentAt === null ? $reminder->email_status?->label() : 'Enviado em '.$sentAt;
    }

    /**
     * Os indicadores agregados. O intervalo aplica-se ao FIM do período
     * experimental: «terminados entre 1 e 31 de janeiro», e as conversões e os
     * regressos ao Base desses. Os ativos são os de agora. A regra do
     * resultado é a da linha de cada conta (`TrialNotices::outcomeOf`), e as
     * contas de teste, demonstração e internas não contam.
     *
     * «Conversões» são só as adesões com pagamento; o Pro por oferta (voucher)
     * conta à parte e fica fora da taxa.
     *
     * @return array{active: int, ended: int, converted: int, conversion_rate: float|null, voucher: int, returned_to_base: int, from: string|null, to: string|null}
     */
    public function metrics(?CarbonInterface $from = null, ?CarbonInterface $to = null): array
    {
        $now = CarbonImmutable::now();

        // POR AGREGAÇÃO EM SQL: nenhum período é carregado. Cada indicador é uma
        // contagem sobre os períodos experimentais das contas reais, com a mesma
        // regra de `TrialNotices::outcomeOf` escrita em subconsultas.
        $active = (clone $this->trialsOfRealAccounts())
            ->where('trials.starts_at', '<=', $now)
            ->where('trials.ends_at', '>', $now)
            ->count();

        $ended = $this->trialsOfRealAccounts()
            ->where('trials.ends_at', '<=', $now)
            ->when($from !== null, fn (QueryBuilder $query) => $query->where('trials.ends_at', '>=', $from))
            ->when($to !== null, fn (QueryBuilder $query) => $query->where('trials.ends_at', '<=', $to));

        $endedCount = (clone $ended)->count();
        $converted = (clone $ended)->where(fn (QueryBuilder $query) => $this->whereConverted($query, $now))->count();
        $voucher = (clone $ended)
            ->whereNot(fn (QueryBuilder $query) => $this->whereConverted($query, $now))
            ->whereExists(fn (QueryBuilder $query) => $this->laterPro($query, $now)->where('later.commercial_condition', CommercialCondition::Voucher->value))
            ->count();
        $returnedToBase = (clone $ended)
            ->whereNot(fn (QueryBuilder $query) => $this->whereConverted($query, $now))
            ->whereNotExists(fn (QueryBuilder $query) => $this->laterPro($query, $now)->where('later.commercial_condition', CommercialCondition::Voucher->value))
            ->whereExists(fn (QueryBuilder $query) => $this->inForce($query, $now)->where('plans.key', 'base'))
            ->whereNotExists(fn (QueryBuilder $query) => $this->inForce($query, $now)->where('plans.key', '!=', 'base'))
            ->count();

        return [
            'active' => $active,
            'ended' => $endedCount,
            'converted' => $converted,
            // Uma casa decimal; null, não zero, quando ainda nenhum terminou.
            'conversion_rate' => $endedCount > 0 ? round($converted / $endedCount * 100, 1) : null,
            'voucher' => $voucher,
            'returned_to_base' => $returnedToBase,
            'from' => $from === null ? null : $this->schedule->date($from, (string) config('app.timezone')),
            'to' => $to === null ? null : $this->schedule->date($to, (string) config('app.timezone')),
        ];
    }

    /** Os períodos experimentais das contas que não são de teste, demonstração nem internas. */
    protected function trialsOfRealAccounts(): QueryBuilder
    {
        return DB::table('organization_subscriptions as trials')
            ->join('organizations', 'organizations.id', '=', 'trials.organization_id')
            ->where('trials.status', SubscriptionStatus::Trial->value)
            ->whereNotNull('trials.ends_at')
            ->where('organizations.is_test_account', false)
            ->where('organizations.is_internal_demo', false)
            ->whereNull('organizations.sandbox_of_user_id')
            ->whereNotIn('organizations.usage_classification', [UsageClassification::Test->value, UsageClassification::Internal->value]);
    }

    /**
     * Aderiu com pagamento: um pagamento recebido no dia civil do início do
     * período ou depois. As datas guardam-se na hora de Lisboa (a da aplicação),
     * por isso DATE() dá o dia civil nos dois motores.
     */
    protected function whereConverted(QueryBuilder $query, CarbonImmutable $now): void
    {
        $query->whereExists(fn (QueryBuilder $payments) => $payments->select(DB::raw(1))
            ->from('subscription_payments')
            ->whereColumn('subscription_payments.organization_id', 'trials.organization_id')
            ->where('subscription_payments.status', PaymentStatus::Paid->value)
            ->whereNotNull('subscription_payments.paid_at')
            ->whereRaw('DATE(subscription_payments.paid_at) >= DATE(trials.starts_at)'));
    }

    /** Um Pro que entrou em vigor depois do início do período (sem os intervalos anulados). */
    protected function laterPro(QueryBuilder $query, CarbonImmutable $now): QueryBuilder
    {
        return $query->select(DB::raw(1))
            ->from('organization_subscriptions as later')
            ->join('plans as later_plans', 'later_plans.id', '=', 'later.plan_id')
            ->whereColumn('later.organization_id', 'trials.organization_id')
            ->whereColumn('later.id', '!=', 'trials.id')
            ->where('later.status', '!=', SubscriptionStatus::Trial->value)
            ->where('later_plans.key', 'pro')
            ->whereColumn('later.starts_at', '>=', 'trials.starts_at')
            ->where('later.starts_at', '<=', $now)
            ->where(fn (QueryBuilder $window) => $window->whereNull('later.ends_at')->orWhereColumn('later.ends_at', '>', 'later.starts_at'));
    }

    /** As subscrições em vigor agora, da conta do período. */
    protected function inForce(QueryBuilder $query, CarbonImmutable $now): QueryBuilder
    {
        return $query->select(DB::raw(1))
            ->from('organization_subscriptions as current')
            ->join('plans', 'plans.id', '=', 'current.plan_id')
            ->whereColumn('current.organization_id', 'trials.organization_id')
            ->whereIn('current.status', [SubscriptionStatus::Active->value, SubscriptionStatus::Trial->value])
            ->where('current.starts_at', '<=', $now)
            ->where(fn (QueryBuilder $window) => $window->whereNull('current.ends_at')->orWhere('current.ends_at', '>', $now));
    }

    public static function outcomeLabel(string $outcome): string
    {
        return match ($outcome) {
            'ongoing' => 'Em curso',
            'converted' => 'Aderiu ao Pro',
            'base' => 'Regressou ao Base',
            'institutional' => 'Passou ao Institucional',
            'granted' => 'Pro por concessão administrativa',
            'voucher' => 'Pro por oferta (voucher)',
            'unpaid_pro' => 'Pro sem pagamento registado',
            'suspended' => 'Conta suspensa',
            default => 'Sem plano em vigor',
        };
    }

    public static function exclusionLabel(string $exclusion): string
    {
        return match ($exclusion) {
            TrialReminderState::EXCLUDED_NOT_PERSONAL => 'Sem avisos: não é conta pessoal',
            TrialReminderState::EXCLUDED_TEST_ACCOUNT => 'Sem avisos: conta de teste',
            TrialReminderState::EXCLUDED_CLOSING => 'Sem avisos: conta em encerramento ou desativada',
            TrialReminderState::EXCLUDED_SUSPENDED => 'Sem avisos: conta suspensa',
            // «Pro já pago» só quando há mesmo pagamento.
            TrialReminderState::EXCLUDED_PAID => 'Sem avisos: Pro já pago',
            default => 'Sem avisos: já tem o Pro ou o Institucional',
        };
    }

    /** @return list<array{value: string, label: string}> */
    public static function endingOptions(): array
    {
        return [
            ['value' => '24h', 'label' => 'Termina nas próximas 24 horas'],
            ['value' => '3d', 'label' => 'Termina nos próximos 3 dias'],
            ['value' => '7d', 'label' => 'Termina nos próximos 7 dias'],
        ];
    }
}
