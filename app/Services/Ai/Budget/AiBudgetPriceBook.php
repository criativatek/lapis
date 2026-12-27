<?php

namespace App\Services\Ai\Budget;

/**
 * The prices the BUDGET trusts (`config('lapis.ai.prices')`).
 *
 * A model that is not listed has no price, and a call that cannot be priced is
 * not made. There is no default entry and no wildcard.
 */
class AiBudgetPriceBook
{
    public function priceFor(string $model): ?AiModelPrice
    {
        // Read as a whole array: model names contain dots.
        $prices = config('lapis.ai.prices');
        $entry = is_array($prices) ? ($prices[$model] ?? null) : null;

        return is_array($entry) ? AiModelPrice::fromArray($entry) : null;
    }
}
