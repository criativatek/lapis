<?php

namespace App\Services\Ai;

use App\Models\PlatformSetting;
use App\Services\Ai\Providers\AnthropicProvider;
use App\Services\Ai\Providers\ChatCompletionsProvider;
use App\Services\Ai\Providers\FakeAiTextProvider;
use App\Services\Ai\Providers\GeminiProvider;
use App\Support\Legal\AiProviderListing;
use Closure;
use Illuminate\Contracts\Foundation\Application;

/**
 * Whether there is an engine at all, and if so which one.
 *
 * «NOT CONFIGURED» IS A FIRST-CLASS ANSWER, not an exception waiting to happen.
 * Lapispro ships with no vendor chosen, so the ordinary state of this class on a
 * fresh installation is `isConfigured() === false` — and every feature that uses
 * an engine has to keep working in exactly that state (§8). Screens ask this
 * before they offer anything, so nobody is shown a button that can only fail
 * (§41).
 *
 * A HALF-CONFIGURED INSTALLATION IS NOT CONFIGURED. An endpoint without a key,
 * a key without a model, a driver nobody implemented: all of them resolve to
 * unavailable rather than to a request that will 401 in front of a teacher.
 * `unavailableReason()` says WHICH of those it is, so the backoffice can tell an
 * operator what is missing instead of «não configurada» (§4 of the AI Core
 * brief).
 *
 * ONE MATCH, AND IT IS THE ONLY PLACE A DRIVER NAME IS COMPARED TO ANYTHING.
 * There is no `if ($provider === 'gemini')` anywhere else in the application; a
 * new engine is a case here, a binding in AppServiceProvider and a class in
 * Providers/, and nothing above this line changes (§2).
 *
 * Resolved fresh each time rather than memoized: config can be overridden inside
 * a request (tests, and the platform backoffice pattern already used for SMTP
 * and now for the AI settings themselves), and a cached «no» that outlived its
 * config would be a support ticket nobody could reproduce.
 */
class AiTextProviders
{
    public function __construct(protected Application $app) {}

    public function isConfigured(): bool
    {
        return $this->driver() !== null;
    }

    /**
     * The configured driver name, whether or not it resolves to anything —
     * what the operator chose, as opposed to what works.
     */
    public function configuredDriver(): ?string
    {
        $configured = config('lapis.ai.driver');

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : null;
    }

    /** Se o fornecedor está expressamente aprovado (`lapis.ai.approved_providers`). */
    public function isApproved(?string $provider): bool
    {
        if ($provider === 'fake') {
            return ! $this->app->isProduction();
        }

        return in_array($provider, (array) config('lapis.ai.approved_providers'), strict: true);
    }

    /**
     * Se a lista de subcontratantes em vigor hoje identifica o fornecedor
     * (`AiProviderListing`). Um fornecedor aprovado só recebe pedidos a partir
     * da data da versão da lista que o identifica: antes dela, ou sem data
     * nenhuma, falha fechado. O motor simulado não é um fornecedor.
     */
    public function isListed(?string $provider): bool
    {
        return $provider === 'fake' || AiProviderListing::listsInForce($provider);
    }

    /**
     * Why there is no engine, as a slug a screen turns into a sentence — or
     * null when there is one.
     *
     * `off` is not a fault, and the backoffice says so differently: it is the
     * intended state of a fresh installation, not something an operator broke.
     */
    public function unavailableReason(): ?string
    {
        $configured = $this->configuredDriver();

        if ($configured === null) {
            return 'off';
        }

        // Conhecido mas não aprovado: nada é construído nem enviado.
        if (in_array($configured, ['anthropic', 'gemini', 'chat-completions'], strict: true) && ! $this->isApproved($configured)) {
            return 'provider_not_approved';
        }

        // Aprovado, mas a lista de subcontratantes em vigor ainda não o identifica: também nada.
        if (in_array($configured, ['anthropic', 'gemini', 'chat-completions'], strict: true) && ! $this->isListed($configured)) {
            return 'provider_not_listed';
        }

        return match ($configured) {
            'gemini', 'anthropic' => $this->missingSetting(['key', 'model']) ?? $this->sharedCredentialReason(),
            'chat-completions' => $this->missingSetting(['endpoint', 'key', 'model']) ?? $this->sharedCredentialReason(),
            'fake' => $this->app->isProduction() ? 'fake_in_production' : null,
            default => 'unknown_driver',
        };
    }

    /**
     * @throws AiUnavailable when nothing is configured. Callers that can avoid
     *                       this ask isConfigured() first; the throw is the
     *                       backstop for a request that arrived anyway.
     */
    public function make(): AiTextProvider
    {
        $driver = $this->driver();

        if ($driver === null) {
            throw AiUnavailable::notConfigured();
        }

        // The drivers are registered as singletons in AppServiceProvider, so
        // two calls in one request see the same engine — which is what lets a
        // test script a sequence of answers and have them arrive in order.
        return $this->app->make($driver);
    }

    /**
     * Why the administration workspace cannot be used, or null when it can.
     *
     * IT IS JUDGED WITH ITS OWN CREDENTIAL ONLY, and there is no fallback in
     * either direction: without it the exempt accounts have no engine, and the
     * production credential is never lent to them. The credential belongs to
     * one vendor, so with any other vendor in force there is none to send.
     */
    public function administrationUnavailableReason(): ?string
    {
        $configured = $this->configuredDriver();

        if ($configured === null) {
            return 'off';
        }

        if ($configured === 'fake' && $this->app->isProduction()) {
            return 'fake_in_production';
        }

        if ($configured !== 'fake') {
            // A mesma lista fechada de fornecedores aprovados das contas regulares.
            if (in_array($configured, ['gemini', 'chat-completions', 'anthropic'], strict: true) && ! $this->isApproved($configured)) {
                return 'provider_not_approved';
            }

            // E a mesma regra da lista de subcontratantes em vigor.
            if (in_array($configured, ['gemini', 'chat-completions', 'anthropic'], strict: true) && ! $this->isListed($configured)) {
                return 'provider_not_listed';
            }

            // E a credencial é de um só fornecedor.
            if ($configured !== 'anthropic') {
                return 'credential_missing';
            }

            if (($reason = $this->missingSetting(['model'])) !== null) {
                return $reason;
            }
        }

        return $this->administrationKey() === null ? 'credential_missing' : null;
    }

    /**
     * An engine holding the administration credential. Built for the one call
     * and never shared: the engine regular users get cannot end up with it.
     *
     * @throws AiUnavailable when the administration workspace cannot be used
     */
    public function makeForAdministration(): AiTextProvider
    {
        if ($this->administrationUnavailableReason() !== null) {
            throw AiUnavailable::administrationCredential();
        }

        return $this->configuredDriver() === 'fake'
            ? $this->app->make(FakeAiTextProvider::class)
            : $this->app->make(AnthropicProvider::class, ['key' => $this->administrationKey()]);
    }

    /** Whether this is the administration credential, stored or from the server. */
    public function isAdministrationKey(string $key): bool
    {
        foreach ([$this->storedAdministrationKey(), config('lapis.ai.admin_key')] as $administration) {
            $administration = trim((string) $administration);

            if ($administration !== '' && hash_equals($administration, trim($key))) {
                return true;
            }
        }

        return false;
    }

    /** The production engine never runs on the administration credential. */
    protected function sharedCredentialReason(): ?string
    {
        return $this->isAdministrationKey((string) config('lapis.ai.key')) ? 'credential_shared' : null;
    }

    /**
     * Stored in the backoffice, or from the private server setting. The same
     * value as the production one counts as none: it would bill the production
     * workspace.
     */
    protected function administrationKey(): ?string
    {
        $key = trim((string) ($this->storedAdministrationKey() ?? config('lapis.ai.admin_key')));

        return $key === '' || hash_equals(trim((string) config('lapis.ai.key')), $key) ? null : $key;
    }

    /** Null as well where there is no settings table to read yet. */
    protected function storedAdministrationKey(): ?string
    {
        return rescue(fn (): ?string => PlatformSetting::query()->first()?->aiAdminCredential(), null, report: false);
    }

    /**
     * Runs `$work` with another configuration in force, to try a model before
     * adopting it, and puts the previous one back. The driver instances are
     * singletons, so they are dropped on the way in and on the way out.
     *
     * @template T
     *
     * @param  array<string, mixed>  $overrides  config keys
     * @param  Closure(): T  $work
     * @return T
     */
    public function trying(array $overrides, Closure $work): mixed
    {
        $previous = [];

        foreach (array_keys($overrides) as $key) {
            $previous[$key] = config($key);
        }

        config($overrides);
        $this->forgetDrivers();

        try {
            return $work();
        } finally {
            config($previous);
            $this->forgetDrivers();
        }
    }

    protected function forgetDrivers(): void
    {
        foreach ([GeminiProvider::class, AnthropicProvider::class, ChatCompletionsProvider::class] as $driver) {
            $this->app->forgetInstance($driver);
        }
    }

    /**
     * The container binding key for the configured driver, or null.
     *
     * The bindings themselves are registered in AppServiceProvider — this only
     * decides which one applies, so that «is it available?» and «build it» can
     * never disagree.
     */
    protected function driver(): ?string
    {
        if ($this->unavailableReason() !== null) {
            return null;
        }

        return match ($this->configuredDriver()) {
            'gemini' => GeminiProvider::class,
            'anthropic' => AnthropicProvider::class,
            'chat-completions' => ChatCompletionsProvider::class,
            // Never in production — already refused by unavailableReason()
            // above; a fake that echoes text back on a live installation looks
            // exactly like a feature that works.
            'fake' => FakeAiTextProvider::class,
            default => null,
        };
    }

    /**
     * The first required setting this driver has not been given, as a slug —
     * `credential_missing` for the key, `<setting>_missing` for the rest.
     *
     * The key gets its own wording because it is the one an operator is
     * expected to be missing (there is no credential on a fresh installation)
     * and the one the backoffice offers a button for.
     *
     * @param  list<string>  $settings
     */
    protected function missingSetting(array $settings): ?string
    {
        foreach ($settings as $setting) {
            $value = config('lapis.ai.'.$setting);

            if (! is_string($value) || trim($value) === '') {
                return $setting === 'key' ? 'credential_missing' : $setting.'_missing';
            }
        }

        return null;
    }
}
