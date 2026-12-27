<?php

namespace App\Services\Ai\Budget;

use App\Services\Ai\Gateway\AiQuotaExceeded;

/**
 * The global budget stopped the call before anything was sent.
 *
 * A KIND OF `AiQuotaExceeded` so that every screen that already tells a teacher
 * «not now» does so here too. NO MESSAGE EVER CARRIES AN AMOUNT, neither the one
 * for the teacher nor the one for the log.
 */
class AiBudgetExceeded extends AiQuotaExceeded
{
    public const EXHAUSTED = 'platform_budget';

    public const UNCONFIGURED = 'budget_unconfigured';

    public const PRICE_UNKNOWN = 'budget_price_unknown';

    public const CONCENTRATION = 'budget_concentration';

    /** Only calls still with the vendor stand in the way; they will free balance. */
    public const BUSY = 'budget_busy';

    public const SCOPES = [self::EXHAUSTED, self::UNCONFIGURED, self::PRICE_UNKNOWN, self::CONCENTRATION, self::BUSY];

    public static function exhausted(): self
    {
        return new self(
            'The global AI budget cannot cover this request.',
            __('A capacidade de utilização da inteligência artificial disponibilizada nesta fase experimental foi temporariamente atingida. Pode continuar a utilizar todas as restantes funcionalidades do LÁPISPRO.')
                .' '.__('A capacidade volta a estar disponível no início do próximo mês.'),
            self::EXHAUSTED,
        );
    }

    public static function busy(): self
    {
        return new self(
            'The global AI balance is momentarily held by calls in flight.',
            __('A inteligência artificial está a responder a outros pedidos neste momento. Tente novamente daqui a pouco. Pode continuar a utilizar todas as restantes funcionalidades do LÁPISPRO.'),
            self::BUSY,
        );
    }

    public static function unconfigured(): self
    {
        return new self(
            'The global AI budget is not configured; no billable call is allowed.',
            self::unavailableMessage(),
            self::UNCONFIGURED,
        );
    }

    public static function priceUnknown(string $model): self
    {
        return new self(
            "No price is known for the model [{$model}]; the call cannot be covered.",
            self::unavailableMessage(),
            self::PRICE_UNKNOWN,
        );
    }

    public static function concentration(): self
    {
        return new self(
            'One user reached the daily share of the remaining global AI capacity.',
            __('Atingiu o limite diário de utilização da inteligência artificial nesta fase experimental. Volte a tentar amanhã. Pode continuar a utilizar todas as restantes funcionalidades do LÁPISPRO.'),
            self::CONCENTRATION,
        );
    }

    private static function unavailableMessage(): string
    {
        return __('A inteligência artificial não está disponível neste momento. Pode continuar a utilizar todas as restantes funcionalidades do LÁPISPRO.');
    }
}
