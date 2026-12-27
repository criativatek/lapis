<?php

namespace App\Services\Ai\Budget;

use App\Models\AiBudgetMonth;
use App\Models\AiBudgetOperation;
use App\Models\Organization;
use App\Models\User;
use App\Services\Ai\AiTextProvider;
use App\Services\Ai\AiTextRequest;
use App\Services\Ai\Gateway\AiAsk;
use App\Services\Audit\AuditLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * THE GLOBAL MONTHLY BUDGET: reserve the maximum, then settle what was charged.
 *
 * ONE CEILING FOR THE WHOLE PLATFORM, across every organization, user, provider
 * and model. There is no top-up and no switching to another provider: when the
 * balance cannot cover the dearest possible outcome of a request, the request is
 * not sent.
 *
 * EVERY WRITE HAPPENS WHILE HOLDING THE MONTH'S ROW (`lockForUpdate`), so the
 * last of the balance goes to one request only.
 *
 * THE CHOICES THAT ARE CONSERVATIVE ON PURPOSE:
 *
 *   - input is estimated as one token per BYTE, which no tokenizer exceeds, plus
 *     a fixed overhead; output is the full ceiling; extra reasoning is added;
 *   - a reservation that was never settled stays committed for ever, until
 *     somebody reconciles it — it is never released by the passing of time;
 *   - an unsettled reservation of an earlier month stays in its own month AND
 *     also weighs on the current one, until reconciled;
 *   - settlement takes the dearer of the price reserved and the price in force.
 */
class AiBudgetLedger
{
    /** Percentages of the budget that raise one administrative alert each month. */
    public const ALERT_THRESHOLDS = [50, 75, 90, 100];

    public function __construct(
        protected AiBudgetSettings $settings,
        protected AiBudgetPriceBook $prices,
        protected AuditLog $audit,
    ) {}

    /**
     * Commit the most this request could cost, or refuse it. Nothing may be sent
     * without the operation this returns.
     *
     * @throws AiBudgetExceeded
     */
    public function reserve(
        AiTextProvider $provider,
        AiTextRequest $request,
        AiAsk $ask,
        ?Organization $organization,
        ?User $user,
        AiFundingSource $funding = AiFundingSource::Platform,
    ): AiBudgetOperation {
        $budget = $this->settings->monthlyMicros();
        $rate = $this->settings->usdToEur();
        $surcharge = $this->settings->surchargePercent();

        if ($budget === null || $rate === null || $surcharge === null || $request->maxOutputTokens === null) {
            throw AiBudgetExceeded::unconfigured();
        }

        $inputTokens = strlen($request->instruction) + strlen($request->content) + $this->settings->inputOverheadTokens();
        [$microUsd, $priceList] = $this->maximumCost($provider, $inputTokens, $request->maxOutputTokens);
        $amount = $this->toEuroMicros($microUsd, $rate, $surcharge);

        $now = $this->now();
        $month = $now->format('Y-m');
        $day = $now->toDateString();

        // Outside the transaction: inserting under a gap lock deadlocks on MySQL.
        AiBudgetMonth::query()->insertOrIgnore([
            'month' => $month, 'reserved_micros' => 0, 'settled_micros' => 0, 'alert_level' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $outcome = DB::transaction(function () use ($provider, $ask, $organization, $user, $funding, $budget, $rate, $surcharge, $amount, $priceList, $inputTokens, $request, $month, $day): AiBudgetOperation|string {
            $ledger = $this->locked($month);
            $committed = $ledger->reserved_micros + $ledger->settled_micros + $this->carriedOverMicros($month);

            if ($committed + $amount > $budget) {
                $this->noteExhausted($ledger);

                return AiBudgetExceeded::EXHAUSTED;
            }

            if ($user !== null && $this->concentrates($user, $day, $amount, $budget - $committed)) {
                return AiBudgetExceeded::CONCENTRATION;
            }

            $operation = AiBudgetOperation::create([
                'operation_id' => (string) Str::ulid(),
                'month' => $month,
                'day' => $day,
                'funding_source' => $funding->value,
                'provider' => mb_substr($provider->name(), 0, 32),
                'model' => mb_substr($provider->model(), 0, 64),
                'capability' => $ask->useCase->capabilityColumn(),
                'use_case' => $ask->useCase->value,
                'organization_id' => $organization?->getKey(),
                'user_id' => $user?->getKey(),
                'status' => AiBudgetOperation::RESERVED,
                'reserved_micros' => $amount,
                'pricing' => [
                    'models' => $priceList,
                    'usd_to_eur' => $rate,
                    'surcharge_percent' => $surcharge,
                    'estimated_input_tokens' => $inputTokens,
                    'max_output_tokens' => $request->maxOutputTokens,
                ],
                'created_at' => now(),
            ]);

            $ledger->reserved_micros += $amount;
            $this->raiseAlerts($ledger, $budget);
            $ledger->save();

            return $operation;
        }, attempts: 3);

        if ($outcome instanceof AiBudgetOperation) {
            return $outcome;
        }

        throw $outcome === AiBudgetExceeded::CONCENTRATION
            ? AiBudgetExceeded::concentration()
            : AiBudgetExceeded::exhausted();
    }

    /**
     * The vendor answered (usefully or not) and said what it counted. With
     * either count missing, or an answering model nobody priced, the whole
     * reservation is charged.
     */
    public function settle(AiBudgetOperation $operation, ?string $answeringModel, ?int $inputTokens, ?int $outputTokens): void
    {
        if ($inputTokens === null || $outputTokens === null) {
            $this->settleMaximum($operation);

            return;
        }

        $answeringModel ??= $operation->model;
        $price = $this->settlementPrice($operation, $answeringModel);

        if ($price === null) {
            $this->settleMaximum($operation);

            return;
        }

        $rate = max((float) $operation->pricing['usd_to_eur'], $this->settings->usdToEur() ?? 0.0);
        $surcharge = max((float) $operation->pricing['surcharge_percent'], $this->settings->surchargePercent() ?? 0.0);
        $amount = $this->toEuroMicros($price->microUsd($inputTokens, $outputTokens), $rate, $surcharge);

        if ($amount > $operation->reserved_micros) {
            // Recorded as charged: under-counting would be the worse error.
            Log::warning('AI budget: a call cost more than was reserved for it.', ['operation' => $operation->operation_id]);
        }

        $this->close($operation, AiBudgetOperation::SETTLED, AiBudgetOperation::BASIS_USAGE, $amount, [
            'settled_model' => mb_substr($answeringModel, 0, 64),
            'input_tokens' => $inputTokens,
            'output_tokens' => $outputTokens,
        ]);
    }

    /** The vendor may have charged and did not say how much. */
    public function settleMaximum(AiBudgetOperation $operation): void
    {
        $this->close($operation, AiBudgetOperation::SETTLED, AiBudgetOperation::BASIS_MAXIMUM, $operation->reserved_micros);
    }

    /** The vendor certainly charged nothing. */
    public function release(AiBudgetOperation $operation): void
    {
        $this->close($operation, AiBudgetOperation::RELEASED, AiBudgetOperation::BASIS_NOT_BILLED, 0);
    }

    /** Unsettled reservations of months before `$month`. */
    public function carriedOverMicros(string $month): int
    {
        return (int) AiBudgetOperation::query()
            ->where('status', AiBudgetOperation::RESERVED)
            ->where('month', '<', $month)
            ->sum('reserved_micros');
    }

    public function currentMonth(): string
    {
        return $this->now()->format('Y-m');
    }

    public function now(): Carbon
    {
        return Carbon::now()->setTimezone(AiBudgetSettings::TIMEZONE);
    }

    /**
     * Idempotent: only an operation still reserved moves money, so settling the
     * same one twice counts it once.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function close(AiBudgetOperation $operation, string $status, string $basis, int $amount, array $attributes = []): void
    {
        DB::transaction(function () use ($operation, $status, $basis, $amount, $attributes): void {
            $ledger = $this->locked($operation->month);
            $live = AiBudgetOperation::query()->lockForUpdate()->find($operation->getKey());

            if ($live === null || $live->status !== AiBudgetOperation::RESERVED) {
                return;
            }

            $live->fill($attributes + [
                'status' => $status,
                'basis' => $basis,
                'settled_micros' => $amount,
                'settled_at' => now(),
            ])->save();

            $ledger->reserved_micros = max(0, $ledger->reserved_micros - $live->reserved_micros);
            $ledger->settled_micros += $amount;

            $budget = $this->settings->monthlyMicros();

            if ($budget !== null && $ledger->month === $this->currentMonth()) {
                $this->raiseAlerts($ledger, $budget);
            }

            $ledger->save();
        }, attempts: 3);
    }

    protected function locked(string $month): AiBudgetMonth
    {
        return AiBudgetMonth::query()->where('month', $month)->lockForUpdate()->firstOrFail();
    }

    /**
     * The dearest this call could be, in millionths of a USD, and the prices it
     * was computed from.
     *
     * @return array{float, array<string, array<string, float|int>>}
     *
     * @throws AiBudgetExceeded when any model that could be billed has no price
     */
    protected function maximumCost(AiTextProvider $provider, int $inputTokens, int $maxOutputTokens): array
    {
        $attempts = $provider instanceof DeclaresBillableAttempts
            ? $provider->billableAttempts()
            : [[$provider->model()]];

        $total = 0.0;
        $priceList = [];

        foreach ($attempts as $candidates) {
            $dearest = 0.0;

            foreach ($candidates as $model) {
                $price = $this->prices->priceFor($model) ?? throw AiBudgetExceeded::priceUnknown($model);
                $priceList[$model] = $price->toArray();
                $dearest = max($dearest, $price->microUsd($inputTokens, $maxOutputTokens, $price->extraThinkingTokens));
            }

            $total += $dearest;
        }

        return [$total, $priceList];
    }

    /**
     * The model that was asked is priced as itself. When another one answered,
     * the tokens may mix attempts, so the dearest price in play applies.
     */
    protected function settlementPrice(AiBudgetOperation $operation, string $answeringModel): ?AiModelPrice
    {
        /** @var array<string, array<string, mixed>> $reserved */
        $reserved = $operation->pricing['models'];

        $price = isset($reserved[$answeringModel]) ? AiModelPrice::fromArray($reserved[$answeringModel]) : null;
        $current = $this->prices->priceFor($answeringModel);

        if ($price === null && $current === null) {
            return null;
        }

        $price = $price === null ? $current : ($current === null ? $price : $price->max($current));

        if ($answeringModel !== $operation->model) {
            foreach ($reserved as $values) {
                $other = AiModelPrice::fromArray($values);
                $price = $other === null ? $price : $price->max($other);
            }
        }

        return $price;
    }

    protected function toEuroMicros(float $microUsd, float $rate, float $surchargePercent): int
    {
        return (int) ceil($microUsd * $rate * (1 + $surchargePercent / 100));
    }

    /**
     * Whether this request would take this user's day past their share of what
     * the month still has for them.
     */
    protected function concentrates(User $user, string $day, int $amount, int $remaining): bool
    {
        $share = $this->settings->userDailySharePercent();

        if ($share >= 100) {
            return false;
        }

        $today = (int) AiBudgetOperation::query()
            ->where('user_id', $user->getKey())
            ->where('day', $day)
            ->where('status', '!=', AiBudgetOperation::RELEASED)
            ->sum(DB::raw('COALESCE(settled_micros, reserved_micros)'));

        return $today + $amount > intdiv(($remaining + $today) * $share, 100);
    }

    /** Called with the month row locked, so each threshold is raised once. */
    protected function raiseAlerts(AiBudgetMonth $ledger, int $budget): void
    {
        $committed = $ledger->reserved_micros + $ledger->settled_micros + $this->carriedOverMicros($ledger->month);

        foreach (self::ALERT_THRESHOLDS as $threshold) {
            if ($threshold <= $ledger->alert_level || $committed * 100 < $budget * $threshold) {
                continue;
            }

            $ledger->alert_level = $threshold;

            $this->audit->recordPlatformWithoutCauser(
                'ai.budget_alert',
                summary: "Orçamento global de IA: atingidos {$threshold} % da capacidade do mês.",
                properties: ['month' => $ledger->month, 'threshold' => $threshold],
            );
        }
    }

    /** One record a month of the first request the balance could not cover. */
    protected function noteExhausted(AiBudgetMonth $ledger): void
    {
        if ($ledger->exhausted_at !== null) {
            return;
        }

        $ledger->exhausted_at = now();
        $ledger->save();

        $this->audit->recordPlatformWithoutCauser(
            'ai.budget_refusing',
            summary: 'Orçamento global de IA: há pedidos a ser recusados por falta de saldo.',
            properties: ['month' => $ledger->month],
        );
    }
}
