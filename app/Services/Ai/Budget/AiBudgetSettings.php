<?php

namespace App\Services\Ai\Budget;

/**
 * The private numbers of the global budget, read from the server environment.
 *
 * NOTHING HERE HAS A USABLE DEFAULT FOR THE BUDGET ITSELF. An absent or
 * malformed value reads as «not configured», and not configured means that no
 * billable call leaves the building.
 *
 * Money is held as integer millionths of a euro.
 */
class AiBudgetSettings
{
    public const TIMEZONE = 'Europe/Lisbon';

    public const MICROS_PER_CENT = 10_000;

    /** The monthly budget, or null when it is not configured. */
    public function monthlyMicros(): ?int
    {
        $cents = config('lapis.ai.budget.monthly_cents');

        if (is_int($cents)) {
            $cents = (string) $cents;
        }

        if (! is_string($cents) || ! ctype_digit($cents) || strlen($cents) > 12) {
            return null;
        }

        return (int) $cents * self::MICROS_PER_CENT;
    }

    /** Euros per US dollar, deliberately on the high side. Null when unusable. */
    public function usdToEur(): ?float
    {
        $rate = config('lapis.ai.budget.usd_to_eur');

        return is_numeric($rate) && (float) $rate > 0 ? (float) $rate : null;
    }

    /** Taxes and other charges on top of the list price. Null when unusable. */
    public function surchargePercent(): ?float
    {
        $percent = config('lapis.ai.budget.surcharge_percent');

        return is_numeric($percent) && (float) $percent >= 0 ? (float) $percent : null;
    }

    /** Tokens added to every input estimate for the provider's own framing. */
    public function inputOverheadTokens(): int
    {
        return max(0, (int) config('lapis.ai.budget.input_overhead_tokens'));
    }

    /**
     * The most one user may commit in a day, as a percentage of what the month
     * still has. 100 turns the protection off.
     */
    public function userDailySharePercent(): int
    {
        return min(100, max(1, (int) config('lapis.ai.budget.user_daily_share_percent')));
    }

    /** Age after which an unsettled reservation is listed for reconciliation. */
    public function pendingAfterMinutes(): int
    {
        return max(1, (int) config('lapis.ai.budget.pending_after_minutes'));
    }
}
