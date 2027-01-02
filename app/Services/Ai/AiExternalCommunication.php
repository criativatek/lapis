<?php

namespace App\Services\Ai;

use App\Models\PlatformSetting;
use App\Services\Ai\Budget\AiBudgetLedger;

/**
 * Whether anything in this application may talk to an AI vendor right now.
 *
 * THE GLOBAL SWITCH WINS OVER EVERYTHING ELSE: over the vendor, over a stored
 * credential and over whatever the environment configures. The engine itself is
 * already shut by it — `AppServiceProvider` nulls the driver while the switch is
 * off — but a path that does not go through the engine (the vendor's model list
 * is the one) never meets that null. This is the single question those paths
 * ask, so that «is the switch off?» is decided in one place and reads the same
 * state the boot override does.
 *
 * TWO READINGS, EITHER ONE SUSPENDS. The stored switch (an operator configured
 * the engine here and left it off — the very rule `applyPlatformAiSettings`
 * follows) and the effective driver (nothing is configured to be talked to).
 * The first is read from the row rather than inferred from the second so that a
 * change made after boot is not missed.
 *
 * LOCAL CONSULTATION IS NOT COMMUNICATION. Reading what is stored, or a list
 * already cached, never asks this: only a request that would leave the server
 * does.
 */
class AiExternalCommunication
{
    public function __construct(protected AiTextProviders $providers) {}

    public function allowed(): bool
    {
        return $this->suspension() === null;
    }

    /** `switched_off` (the stored switch), `no_engine` (no driver in force), or null. */
    public function suspension(): ?string
    {
        $settings = PlatformSetting::query()->first();

        if ($settings !== null && $settings->aiConfigured() && ! $settings->ai_enabled) {
            return 'switched_off';
        }

        return $this->providers->configuredDriver() === null ? 'no_engine' : null;
    }

    /**
     * Allowed AND a vendor credential is in place: what a page that only
     * announces AI (the commercial offer) needs to know, without reaching the
     * registry itself.
     */
    public function readyToServe(): bool
    {
        return $this->allowed() && $this->providers->isConfigured();
    }

    /**
     * Whether the model in force can be priced, by the ledger's own rule. Only
     * meaningful when `readyToServe()`; it builds the engine but sends nothing.
     */
    public function modelIsPriced(AiBudgetLedger $ledger): bool
    {
        return $ledger->unpricedModel($this->providers->make()) === null;
    }

    /** The sentence an operator reads when a refresh is refused. */
    public function message(): string
    {
        return __('A atualização da lista de modelos junto do fornecedor está indisponível: a IA está desativada. A lista já guardada continua disponível; ative a IA para voltar a consultar o fornecedor.');
    }
}
