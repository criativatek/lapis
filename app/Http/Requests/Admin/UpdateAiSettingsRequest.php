<?php

namespace App\Http\Requests\Admin;

use App\Models\PlatformSetting;
use App\Services\Ai\AiModelCatalog;
use App\Services\Ai\AiTextProviders;
use App\Services\Ai\Budget\AiBudgetPriceBook;
use App\Services\Ai\Gateway\AiCapability;
use App\Services\Ai\Gateway\AiQuota;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The AI engine's configuration, as an operator types it.
 *
 * THE CREDENTIAL IS NOT IN THIS REQUEST AT ALL, and that is the design rather
 * than an omission (§4 of the AI Core brief). Storing a key is a separate route,
 * a separate action and a separate audit event, because it is a separate kind of
 * act: changing a model is a settings change an operator makes casually and
 * often; putting a credential into the system is a thing that happens twice in
 * the life of an installation and has to be visible in the trail both times.
 * Keeping them apart also means the ordinary «guardar» round-trip has no field
 * anywhere in it that could carry a secret — not in the request, not in
 * validation errors, not in old input flashed back to the session.
 *
 * `provider` IS VALIDATED AGAINST A LIST, not accepted as free text. An unknown
 * driver resolves to «unavailable» anyway (AiTextProviders), so this is not the
 * security boundary — it is so an operator gets a field error instead of a
 * screen that says the engine is off for no visible reason.
 *
 * `fake` IS OFFERABLE OUTSIDE PRODUCTION ONLY. It is how a developer gets the
 * whole flow without an account anywhere; on a live installation it would look
 * exactly like a feature that works, so it is not even a valid value there.
 *
 * A change to a listable provider's model (or enabling it) needs a current
 * catalogue confirmation. During an outage, preserve the saved configuration
 * and allow unrelated edits and switching off. Providers without a standard
 * catalogue remain free-text. Automatic mode never persists a typed model.
 *
 * NULLABLE MEANS «FALL BACK TO THE ENVIRONMENT». A blank timeout is not zero: it
 * is the operator declining to decide here, and the stored null lets
 * config/lapis.php answer instead.
 */
class UpdateAiSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isPlatformAdmin() === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'ai_enabled' => ['required', 'boolean'],

            'ai_provider' => ['nullable', Rule::in($this->availableProviders())],

            // Long enough for any vendor's naming scheme, short enough that the
            // column holds it. Never used to build a shell command; it does
            // become a URL path segment, and GeminiProvider escapes it there.
            'ai_model' => ['nullable', 'string', 'max:64'],

            // In automatic mode the model above is ignored (see the controller).
            'ai_model_mode' => ['sometimes', Rule::in([PlatformSetting::MODEL_MANUAL, PlatformSetting::MODEL_AUTOMATIC])],

            // Seconds. Floor of 1 because zero means «no timeout» to most HTTP
            // clients, which is the opposite of what an operator typing 0 wants.
            // Ceiling of 120 because a teacher waiting two minutes on a
            // suggestion has already given up, and PHP's own limits are near.
            'ai_timeout_seconds' => ['nullable', 'integer', 'min:1', 'max:120'],

            // The one setting that is directly a bill. The ceiling is generous
            // and deliberate: it is a guard against a typed zero-too-many, not a
            // product decision.
            'ai_max_output_tokens' => ['nullable', 'integer', 'min:64', 'max:32768'],

            'ai_per_minute' => ['nullable', 'integer', 'min:1', 'max:600'],
            'ai_organization_per_minute' => ['nullable', 'integer', 'min:1', 'max:6000'],

            // Per capability, per window. Null is a real value here and means
            // «no ceiling of this kind» — see config/lapis.php — so `nullable`
            // is load-bearing rather than lenient.
            //
            // THE KEYS ARE CLOSED, and were not before. This column is written
            // straight over `config('lapis.ai.quotas')` at boot, so an
            // unrecognised key used to become a config entry nothing reads —
            // silent, permanent, and invisible on the screen. The list is
            // derived from the enum rather than typed out, so a capability
            // added to `AiCapability` becomes configurable the same day.
            'ai_quotas' => ['nullable', 'array:'.implode(',', $this->configurableQuotaKeys())],
            'ai_quotas.*.user_daily' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'ai_quotas.*.organization_monthly' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            // The pool's own second window — the ceiling one member may take out
            // of the organization's plafond. Only meaningful under `ai_pool`;
            // harmless elsewhere, because `AppServiceProvider` reads the pool
            // windows only out of the pool key.
            'ai_quotas.*.user_monthly' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            // Each user's monthly token allowance, under its own reserved key
            // with the one window it has. Tokens, so a larger ceiling than the
            // request counts above.
            'ai_quotas.'.AiQuota::USER_TOKENS_LIMIT_KEY => ['nullable', 'array:monthly'],
            'ai_quotas.'.AiQuota::USER_TOKENS_LIMIT_KEY.'.monthly' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(AiModelCatalog $catalog): array
    {
        return [function (Validator $validator) use ($catalog): void {
            // Any error at all, not only on these three fields: the confirmation below is a
            // consultation of the vendor, and a request that is going to be refused anyway
            // (a timeout out of range, a malformed quota) has no reason to make it.
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $settings = PlatformSetting::query()->first();
            $storedProvider = $settings?->ai_provider;
            $storedModel = $settings?->ai_model;
            $providerInput = $this->input('ai_provider', $storedProvider);
            $modelInput = $this->input('ai_model', $storedModel);
            $provider = $providerInput ?? config('lapis.ai.environment_provider', config('lapis.ai.driver'));
            $model = (string) ($modelInput ?? config('lapis.ai.environment_model', config('lapis.ai.model')));
            $enabled = $this->boolean('ai_enabled');

            // NENHUM FORNECEDOR ANTES DA DATA DA LISTA. LIGAR a IA, ou mudar para um fornecedor,
            // que a lista de subcontratantes em vigor ainda não identifica é recusado antes de
            // qualquer consulta ao fornecedor. Gravar o resto com a IA já ligada continua aceite
            // (o motor fica indisponível na mesma, com o motivo `provider_not_listed`), e
            // desligar também.
            $switchingOn = $settings?->ai_enabled !== true;
            $changingProvider = $providerInput !== $storedProvider;

            if ($enabled && ($switchingOn || $changingProvider) && is_string($provider) && ! app(AiTextProviders::class)->isListed($provider)) {
                $validator->errors()->add('ai_provider', 'O fornecedor escolhido ainda não consta da lista de subcontratantes em vigor e não pode ser ativado antes da data dessa lista.');

                return;
            }

            $previousMode = $settings->ai_model_mode ?? PlatformSetting::MODEL_MANUAL;
            $mode = $this->input('ai_model_mode', $previousMode);

            if ($mode === PlatformSetting::MODEL_AUTOMATIC) {
                if ($provider !== 'anthropic') {
                    $validator->errors()->add('ai_model_mode', 'O modo automático só está disponível com a Anthropic (Claude).');
                } elseif ($providerInput !== $storedProvider && filled($storedModel)
                    && $storedProvider !== null && $storedProvider !== 'anthropic') {
                    $validator->errors()->add('ai_model_mode', 'Valide primeiro um modelo Anthropic em modo manual antes de ligar o modo automático.');
                } elseif ($enabled && $settings?->ai_enabled !== true) {
                    $baseline = (string) ($storedModel ?? config('lapis.ai.environment_model', config('lapis.ai.model')));

                    if (! $catalog->isAnthropicId($baseline) || ! $catalog->enabling(fn () => $catalog->for('anthropic', refresh: true))->has($baseline)) {
                        $validator->errors()->add('ai_model_mode', 'Confirme primeiro um modelo Anthropic no catálogo antes de ativar a IA em modo automático.');
                    }
                }

                // The typed model is not saved in this mode.
                return;
            }

            $changingModel = $providerInput !== $storedProvider || $modelInput !== $storedModel;
            $enabling = $enabled && $settings?->ai_enabled !== true;
            $takingManualControl = $enabled && $previousMode === PlatformSetting::MODEL_AUTOMATIC;

            // A MODEL THE APPLICATION HAS NO PRICE FOR IS NOT SAVED: its cost cannot be
            // known, and a name typed by hand («Sonnet») would only fail at the first
            // request. Asked whenever the model is being chosen or put to use — never
            // when the request is switching the engine off.
            $switchingOff = ! $enabled && $settings?->ai_enabled === true;
            $mustBePriced = ($changingModel || $enabling || $takingManualControl) && ! $switchingOff
                && $provider !== 'fake' && $model !== '';
            $requirePrice = function () use ($validator, $model): void {
                // The same price book the global budget trusts: what it cannot price it will not send.
                if (app(AiBudgetPriceBook::class)->priceFor($model) === null) {
                    $validator->errors()->add('ai_model', 'O modelo «'.$model.'» não tem preço conhecido pela aplicação e não pode ser usado. Modelos aceites: '.implode(', ', array_keys((array) config('lapis.ai.prices'))).'.');
                }
            };

            // Switching off is always allowed, also while changing the model in the same request:
            // nothing is sent with the engine off, and switching it back on confirms the model again.
            if (! $enabled
                || (! $changingModel && ! $enabling && ! $takingManualControl)
                || ! in_array($provider, AiModelCatalog::LISTABLE, strict: true)) {
                if ($mustBePriced) {
                    $requirePrice();
                }

                return;
            }

            if ($model === '') {
                $validator->errors()->add('ai_model', 'Escolha um identificador confirmado pelo fornecedor antes de ativar a IA.');

                return;
            }

            // The request is turning the engine on: the stored switch is still
            // off, and this is the consultation that confirms the model.
            $list = $catalog->enabling(fn () => $catalog->for($provider, refresh: true));
            $wellFormed = $provider !== 'anthropic' || $catalog->isAnthropicId($model);

            if (! $list->isAvailable()) {
                $validator->errors()->add('ai_model', $wellFormed
                    ? 'Não foi possível confirmar o modelo no catálogo. A configuração guardada não foi alterada. Tente novamente quando o catálogo estiver disponível.'
                    : 'Indique o identificador do modelo (por exemplo, claude-sonnet-5-5), não o nome da família.');

                return;
            }

            if ($wellFormed && $list->has($model)) {
                if ($mustBePriced) {
                    $requirePrice();
                }

                return;
            }

            $suggestion = $list->suggestionFor($model);

            $validator->errors()->add('ai_model', 'O modelo «'.$model.'» não existe neste fornecedor. '
                .($suggestion === null ? 'Escolha um modelo da lista.' : 'Quis dizer «'.$suggestion.'»?'));
        }];
    }

    /**
     * The top-level keys `ai_quotas` may contain: every METERED capability,
     * plus the two reserved keys (pool and per-user tokens).
     *
     * NOT `AiCapability::cases()`. `ai_governance` and `ai_institutional_pool`
     * never reach an engine, so a ceiling on either would be a number nothing
     * could ever be compared against — see `AiCapability::isMetered()`.
     *
     * @return list<string>
     */
    protected function configurableQuotaKeys(): array
    {
        return [
            ...array_map(fn (AiCapability $capability): string => $capability->value, AiCapability::metered()),
            AiQuota::POOL_LIMIT_KEY,
            AiQuota::USER_TOKENS_LIMIT_KEY,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'ai_provider.in' => 'O fornecedor indicado não está aprovado para utilização.',
        ];
    }

    /**
     * @return list<string>
     */
    protected function availableProviders(): array
    {
        $approved = app(AiTextProviders::class);
        $providers = array_values(array_filter(
            ['gemini', 'anthropic', 'chat-completions', 'fake'],
            fn (string $provider): bool => $approved->isApproved($provider),
        ));

        // Um fornecedor já guardado e entretanto não aprovado não impede DESLIGAR a IA.
        $stored = PlatformSetting::query()->first()?->ai_provider;

        if ($stored !== null && ! $this->boolean('ai_enabled')) {
            $providers[] = $stored;
        }

        return $providers;
    }
}
