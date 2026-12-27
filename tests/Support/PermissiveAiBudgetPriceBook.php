<?php

namespace Tests\Support;

use App\Services\Ai\Budget\AiBudgetPriceBook;
use App\Services\Ai\Budget\AiModelPrice;

/**
 * Gives any made-up model a price, so that tests about other things are not
 * stopped by the budget. Test code only: production has no such fallback.
 */
class PermissiveAiBudgetPriceBook extends AiBudgetPriceBook
{
    public function priceFor(string $model): ?AiModelPrice
    {
        return parent::priceFor($model) ?? new AiModelPrice(1.0, 1.0, 1.0);
    }
}
