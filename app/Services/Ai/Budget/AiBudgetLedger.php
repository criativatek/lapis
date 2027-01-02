<?php

namespace App\Services\Ai\Budget;

use App\Models\AiBudgetMonth;
use App\Models\AiBudgetOperation;
use App\Models\Organization;
use App\Models\User;
use App\Services\Ai\AiTextProvider;
use App\Services\Ai\AiTextRequest;
use App\Services\Ai\Gateway\AiAsk;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;

/**
 * THE MONTHLY BUDGET OF THE REGULAR USERS: reserve the maximum, then settle what was charged.
 *
 * ONE CEILING FOR THE WHOLE PLATFORM, across every organization, user, provider
 * and model. There is no top-up and no switching to another provider: when the
 * balance cannot cover the dearest possible outcome of a request, the request is
 * not sent.
 *
 * THE EXEMPT ACCOUNTS ARE A SECOND SET OF TOTALS in the same month row
 * (`AiFundingSource::Exempt`): same reservation, settlement and reconciliation,
 * but no money limit of any kind here; they neither spend the budget nor count
 * in anybody's daily share. Their warnings only inform.
 *
 * EVERY WRITE HAPPENS WHILE HOLDING THE MONTH'S ROW (`lockForUpdate`), so the
 * last of the balance goes to one request only.
 *
 * THE CHOICES THAT ARE CONSERVATIVE ON PURPOSE:
 *
 *   - input is estimated as one token per BYTE, which no tokenizer exceeds, plus
 *     a fixed overhead; output is the full ceiling; extra reasoning is added;
 *   - what the call itself reports always prevails over a manual release;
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
        protected AiBudgetAlerts $alerts,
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
        if ($funding === AiFundingSource::Personal) {
            // Defesa em profundidade: o dinheiro do professor nunca entra no livro da plataforma.
            throw new LogicException('A personally funded request never touches the platform ledger.');
        }

        $budget = $this->settings->monthlyMicros();
        $rate = $this->settings->usdToEur();
        $surcharge = $this->settings->surchargePercent();

        // The budget is the regular users'; an exempt call does not depend on it.
        // It does depend on a price, so that it can be accounted for.
        $exempt = $funding === AiFundingSource::Exempt;

        if ((! $exempt && $budget === null) || $rate === null || $surcharge === null || $request->maxOutputTokens === null) {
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

        $outcome = DB::transaction(function () use ($provider, $ask, $organization, $user, $funding, $exempt, $budget, $rate, $surcharge, $amount, $priceList, $inputTokens, $request, $month, $day): AiBudgetOperation|string {
            $ledger = $this->locked($month);
            $refusal = $exempt ? null : $this->budgetRefusal($ledger, $user, $day, $amount, (int) $budget);

            if ($refusal !== null) {
                return $refusal;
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

            if ($exempt) {
                $ledger->exempt_reserved_micros += $amount;
                $this->raiseExemptAlerts($ledger);
            } else {
                $ledger->reserved_micros += $amount;
                $this->raiseAlerts($ledger, (int) $budget);
            }

            $ledger->save();

            return $operation;
        }, attempts: 3);

        if ($outcome instanceof AiBudgetOperation) {
            return $outcome;
        }

        throw match ($outcome) {
            AiBudgetExceeded::CONCENTRATION => AiBudgetExceeded::concentration(),
            AiBudgetExceeded::BUSY => AiBudgetExceeded::busy(),
            default => AiBudgetExceeded::exhausted(),
        };
    }

    /** Why the budget does not cover this regular request, or null when it does. */
    protected function budgetRefusal(AiBudgetMonth $ledger, ?User $user, string $day, int $amount, int $budget): ?string
    {
        $committed = $ledger->reserved_micros + $ledger->settled_micros + $this->carriedOverMicros($ledger->month);

        if ($committed + $amount > $budget) {
            // Calls still in flight give balance back when they settle;
            // stale reservations do not, so they count as spent here.
            if ($ledger->settled_micros + $this->staleMicros($ledger->month) + $amount <= $budget) {
                return AiBudgetExceeded::BUSY;
            }

            $this->noteExhausted($ledger);

            return AiBudgetExceeded::EXHAUSTED;
        }

        return $user === null ? null : $this->concentration($user, $day, $amount, $budget - $committed);
    }

    /**
     * The vendor answered (usefully or not) and said what it counted. With
     * either count missing, or an answering model nobody priced, the whole
     * reservation is charged.
     */
    public function settle(AiBudgetOperation $operation, ?string $answeringModel, ?int $inputTokens, ?int $outputTokens): void
    {
        if ($inputTokens === null || $outputTokens === null) {
            // Whatever is known is kept: a later correction never goes below it.
            $this->close($operation, AiBudgetOperation::SETTLED, AiBudgetOperation::BASIS_MAXIMUM, $operation->reserved_micros, [
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
            ]);

            return;
        }

        $answeringModel ??= $operation->model;
        $price = $this->settlementPrice($operation, $answeringModel);

        if ($price === null) {
            // The maximum, but what was counted is kept: a correction made once
            // the model has a price never goes below it.
            $this->close($operation, AiBudgetOperation::SETTLED, AiBudgetOperation::BASIS_MAXIMUM, $operation->reserved_micros, [
                'settled_model' => mb_substr($answeringModel, 0, 64),
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
            ]);

            return;
        }

        $amount = $this->usageCost($operation, $price, $inputTokens, $outputTokens);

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

    /**
     * Manual reconciliation of a reservation that was never settled, after the
     * operator checked the vendor's console. With token counts the call is
     * priced; without them the reserved maximum is consumed.
     *
     * Returns false when the operation may not be reconciled yet (it could still
     * be with the vendor) or is not pending.
     */
    public function reconcilePending(AiBudgetOperation $operation, bool $charged, ?int $inputTokens = null, ?int $outputTokens = null): bool
    {
        if ($operation->status !== AiBudgetOperation::RESERVED
            || $operation->created_at->gt(now()->subMinutes($this->settings->pendingAfterMinutes()))) {
            return false;
        }

        if (! $charged) {
            $this->close($operation, AiBudgetOperation::RELEASED, AiBudgetOperation::BASIS_MANUAL_RELEASE, 0);
        } elseif ($inputTokens !== null && $outputTokens !== null) {
            $this->correct($operation, $inputTokens, $outputTokens);
        } else {
            $this->close($operation, AiBudgetOperation::SETTLED, AiBudgetOperation::BASIS_MANUAL_MAXIMUM, $operation->reserved_micros);
        }

        return true;
    }

    /**
     * Lower (or confirm) an operation that was charged at the maximum because
     * nothing better was known. Never below the usage the call itself reported.
     * Null counts mean the vendor charged nothing.
     *
     * Returns false for an operation that was settled from real usage, released
     * automatically, or is still pending.
     */
    public function correctMaximum(AiBudgetOperation $operation, ?int $inputTokens, ?int $outputTokens): bool
    {
        $maximum = [AiBudgetOperation::BASIS_MAXIMUM, AiBudgetOperation::BASIS_MANUAL_MAXIMUM];

        if (! in_array($operation->basis, $maximum, true)) {
            return false;
        }

        $this->correct($operation, $inputTokens, $outputTokens);

        return true;
    }

    protected function correct(AiBudgetOperation $operation, ?int $inputTokens, ?int $outputTokens): void
    {
        $knownInput = $operation->input_tokens;
        $knownOutput = $operation->output_tokens;

        if ($inputTokens === null && $outputTokens === null && $knownInput === null && $knownOutput === null) {
            $this->close($operation, AiBudgetOperation::RELEASED, AiBudgetOperation::BASIS_MANUAL_RELEASE, 0);

            return;
        }

        $input = max((int) $inputTokens, (int) $knownInput);
        $output = max((int) $outputTokens, (int) $knownOutput);
        $price = $operation->settled_model === null
            ? $this->dearestPrice($operation)
            : $this->settlementPrice($operation, $operation->settled_model);

        $this->close(
            $operation,
            AiBudgetOperation::SETTLED,
            AiBudgetOperation::BASIS_MANUAL_USAGE,
            $price === null ? $operation->reserved_micros : $this->usageCost($operation, $price, $input, $output),
            ['input_tokens' => $input, 'output_tokens' => $output],
        );
    }

    protected function usageCost(AiBudgetOperation $operation, AiModelPrice $price, int $inputTokens, int $outputTokens): int
    {
        $rate = max((float) $operation->pricing['usd_to_eur'], $this->settings->usdToEur() ?? 0.0);
        $surcharge = max((float) $operation->pricing['surcharge_percent'], $this->settings->surchargePercent() ?? 0.0);

        return $this->toEuroMicros($price->microUsd($inputTokens, $outputTokens), $rate, $surcharge);
    }

    /** This month's reservations too old to still be in flight, and earlier months'. */
    protected function staleMicros(string $month): int
    {
        return $this->carriedOverMicros($month) + (int) AiBudgetOperation::query()
            ->where('funding_source', AiFundingSource::Platform->value)
            ->where('status', AiBudgetOperation::RESERVED)
            ->where('month', $month)
            ->where('created_at', '<=', now()->subMinutes($this->settings->pendingAfterMinutes()))
            ->sum('reserved_micros');
    }

    /** Unsettled reservations of months before `$month`, of one account of the ledger. */
    public function carriedOverMicros(string $month, AiFundingSource $funding = AiFundingSource::Platform): int
    {
        return (int) AiBudgetOperation::query()
            ->where('funding_source', $funding->value)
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
     * Idempotent: settling the same operation twice counts it once. A closed
     * operation only moves again when (a) the call reports what an operator had
     * meanwhile released or charged by hand, or (b) an operator corrects a
     * maximum (see `correctMaximum`).
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function close(AiBudgetOperation $operation, string $status, string $basis, int $amount, array $attributes = []): void
    {
        DB::transaction(function () use ($operation, $status, $basis, $amount, $attributes): void {
            $ledger = $this->locked($operation->month);
            $live = AiBudgetOperation::query()->whereKey($operation->getKey())->lockForUpdate()->first();

            if ($live === null || ! $this->mayClose($live, $basis)) {
                return;
            }

            $held = $live->status === AiBudgetOperation::RESERVED ? $live->reserved_micros : 0;
            $previous = (int) $live->settled_micros;

            $live->fill($attributes + [
                'status' => $status,
                'basis' => $basis,
                'settled_micros' => $amount,
                'settled_at' => now(),
            ])->save();

            $current = $ledger->month === $this->currentMonth();

            if ($live->funding_source === AiFundingSource::Exempt->value) {
                $ledger->exempt_reserved_micros = max(0, $ledger->exempt_reserved_micros - $held);
                $ledger->exempt_settled_micros = max(0, $ledger->exempt_settled_micros - $previous + $amount);

                if ($current) {
                    $this->raiseExemptAlerts($ledger);
                }
            } else {
                $ledger->reserved_micros = max(0, $ledger->reserved_micros - $held);
                $ledger->settled_micros = max(0, $ledger->settled_micros - $previous + $amount);

                $budget = $this->settings->monthlyMicros();

                if ($budget !== null && $current) {
                    $this->raiseAlerts($ledger, $budget);
                }
            }

            $ledger->save();
        }, attempts: 3);
    }

    protected function mayClose(AiBudgetOperation $live, string $basis): bool
    {
        if ($live->status === AiBudgetOperation::RESERVED) {
            return true;
        }

        return match ($basis) {
            AiBudgetOperation::BASIS_USAGE => in_array($live->basis, [AiBudgetOperation::BASIS_MANUAL_RELEASE, AiBudgetOperation::BASIS_MANUAL_MAXIMUM], true),
            AiBudgetOperation::BASIS_MAXIMUM => $live->basis === AiBudgetOperation::BASIS_MANUAL_RELEASE,
            AiBudgetOperation::BASIS_MANUAL_USAGE, AiBudgetOperation::BASIS_MANUAL_RELEASE => in_array($live->basis, [AiBudgetOperation::BASIS_MAXIMUM, AiBudgetOperation::BASIS_MANUAL_MAXIMUM], true),
            default => false,
        };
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
        $attempts = $this->billableAttemptsOf($provider);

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
     * The first model that could be billed and has no price — with one, every
     * call is refused (`priceUnknown`). Null when every one of them is priced.
     */
    public function unpricedModel(AiTextProvider $provider): ?string
    {
        foreach ($this->billableAttemptsOf($provider) as $candidates) {
            foreach ($candidates as $model) {
                if ($this->prices->priceFor($model) === null) {
                    return $model;
                }
            }
        }

        return null;
    }

    /** @return list<list<string>> */
    private function billableAttemptsOf(AiTextProvider $provider): array
    {
        return $provider instanceof DeclaresBillableAttempts
            ? $provider->billableAttempts()
            : [[$provider->model()]];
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

    /**
     * The dearest of every model that could have served the call, at the price
     * reserved or in force: for when nobody knows which one answered.
     */
    protected function dearestPrice(AiBudgetOperation $operation): ?AiModelPrice
    {
        /** @var array<string, array<string, mixed>> $reserved */
        $reserved = $operation->pricing['models'];
        $dearest = null;

        foreach ($reserved as $model => $values) {
            foreach ([AiModelPrice::fromArray($values), $this->prices->priceFor((string) $model)] as $price) {
                if ($price !== null) {
                    $dearest = $dearest === null ? $price : $dearest->max($price);
                }
            }
        }

        return $dearest;
    }

    protected function toEuroMicros(float $microUsd, float $rate, float $surchargePercent): int
    {
        return (int) ceil($microUsd * $rate * (1 + $surchargePercent / 100));
    }

    /**
     * Why this request may not take more of this user's day, or null when it
     * may. `BUSY` when only the user's own calls still in flight are in the way.
     */
    protected function concentration(User $user, string $day, int $amount, int $remaining): ?string
    {
        $share = $this->settings->userDailySharePercent();

        if ($share >= 100) {
            return null;
        }

        $mine = fn () => AiBudgetOperation::query()
            ->where('funding_source', AiFundingSource::Platform->value)
            ->where('user_id', $user->getKey())
            ->where('day', $day);

        $today = (int) $mine()
            ->where('status', '!=', AiBudgetOperation::RELEASED)
            ->sum(DB::raw('COALESCE(settled_micros, reserved_micros)'));

        // The share never falls below the request itself, so the first request
        // of a user's day that fits the balance always goes through.
        $cap = max($amount, intdiv(($remaining + $today) * $share, 100));

        if ($today + $amount <= $cap) {
            return null;
        }

        $inFlight = (int) $mine()
            ->where('status', AiBudgetOperation::RESERVED)
            ->where('created_at', '>', now()->subMinutes($this->settings->pendingAfterMinutes()))
            ->sum('reserved_micros');

        return $today - $inFlight + $amount <= $cap ? AiBudgetExceeded::BUSY : AiBudgetExceeded::CONCENTRATION;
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

            $this->alerts->thresholdReached($ledger->month, $threshold);
        }
    }

    /**
     * A warning at one, two, … times the configured step, once each per month;
     * a single call that crosses several raises the highest. It informs and
     * nothing else. Called with the month row locked.
     */
    protected function raiseExemptAlerts(AiBudgetMonth $ledger): void
    {
        $step = $this->settings->exemptAlertMicros();

        if ($step === null) {
            return;
        }

        $committed = $ledger->exempt_reserved_micros + $ledger->exempt_settled_micros
            + $this->carriedOverMicros($ledger->month, AiFundingSource::Exempt);
        $multiple = intdiv($committed, $step);

        if ($multiple * $step <= $ledger->exempt_alerted_micros) {
            return;
        }

        $ledger->exempt_alerted_micros = $multiple * $step;

        $this->alerts->exemptThresholdReached($ledger->month, $multiple);
    }

    /** One record a month of the first request the balance could not cover. */
    protected function noteExhausted(AiBudgetMonth $ledger): void
    {
        if ($ledger->exhausted_at !== null) {
            return;
        }

        $ledger->exhausted_at = Carbon::now();
        $ledger->save();

        $this->alerts->refusing($ledger->month);
    }
}
