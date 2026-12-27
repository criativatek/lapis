<?php

namespace App\Services\Diagnostics\Ai;

use App\Models\PlatformSetting;
use App\Services\Ai\AiModelCatalog;
use App\Services\Ai\AiModelList;
use App\Services\Ai\AiRequestFailed;
use App\Services\Ai\AiUnavailable;
use App\Services\Ai\Budget\AiBudgetExceeded;
use App\Services\Ai\Gateway\AiAsk;
use App\Services\Ai\Gateway\AiGateway;
use App\Services\Ai\Gateway\AiPriceTable;
use App\Services\Ai\Gateway\AiUseCase;
use App\Services\Audit\AuditLog;
use App\Support\Privacy\AiPayloadSanitizer;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * The automatic model selection: the newest stable model of the family in use
 * (Claude Sonnet by default), as the vendor's own list reports it.
 *
 * IT DOES NOTHING unless an administrator chose the automatic mode, the engine
 * is switched on and the vendor is Anthropic. Run by `ai:update-model` once a
 * day and when the mode is turned on — never as part of a teacher's request.
 *
 * A MODEL REPLACES THE CURRENT ONE ONLY AFTER IT ANSWERED the capability probe
 * (a fixed synthetic record, the real instruction and parser, no organization,
 * no person, no quota). Any failure leaves the current model where it is.
 *
 * WITHOUT A PERSON, ONLY WHEN IT CANNOT COST MORE. The vendor's list carries no
 * prices, so both models must be in `lapis.ai.prices`, the new one no dearer on
 * input or output, and the application must already know how to request it.
 * If no newer eligible model fits, the newest remains pending for explicit
 * approval. An outage never changes the configured model or the pending choice.
 */
class AiModelUpdater
{
    public const SKIPPED = 'skipped';

    public const CURRENT = 'current';

    public const UPDATED = 'updated';

    public const PENDING = 'pending';

    public const FAILED = 'failed';

    protected const DEFAULT_FAMILY = 'sonnet';

    public function __construct(
        protected AiModelCatalog $catalog,
        protected AiGateway $gateway,
        protected AiPayloadSanitizer $sanitizer,
        protected AiPriceTable $prices,
        protected AuditLog $audit,
    ) {}

    public function check(): string
    {
        $settings = $this->active();

        if ($settings === null) {
            return self::SKIPPED;
        }

        $list = $this->catalog->for('anthropic', refresh: true);

        if (! $list->isAvailable()) {
            return $this->failed($settings, 'list_unavailable');
        }

        $current = $this->currentModel($settings);
        $candidates = $this->stableFamily($list, $current);

        if ($candidates === []) {
            return $this->failed($settings, 'no_candidate');
        }

        $currentVersion = $this->currentVersion($list, $current);
        $newer = array_values(array_filter($candidates, fn (array $candidate): bool => $this->isNewer(
            $candidate['id'],
            $candidate['version'],
            $current,
            $currentVersion,
        )));

        foreach ($newer as $candidate) {
            if ($this->reasonToAsk($current, $candidate['id']) === null) {
                return $this->adopt($settings, $candidate['id'], 'automatic');
            }
        }

        $pending = $newer[0]['id'] ?? null;

        return $this->withCurrent($settings, function (PlatformSetting $current) use ($pending): string {
            $this->checked($current, pending: $pending);

            return $pending === null ? self::CURRENT : self::PENDING;
        });
    }

    /** An administrator accepts the model that was set aside. It is still tested. */
    public function accept(string $model): string
    {
        $settings = $this->active();

        if ($settings === null || $settings->ai_model_pending !== $model) {
            return self::SKIPPED;
        }

        // A pending item is approval to try that model, not to ignore catalog
        // changes since it was offered or to fall through to a different one.
        $list = $this->catalog->for('anthropic', refresh: true);

        if (! $list->isAvailable()) {
            return $this->failed($settings, 'list_unavailable');
        }

        $current = $this->currentModel($settings);
        $currentVersion = $this->currentVersion($list, $current);

        foreach ($this->stableFamily($list, $current) as $candidate) {
            if ($candidate['id'] === $model && $this->isNewer($model, $candidate['version'], $current, $currentVersion)) {
                return $this->adopt($settings, $model, 'accepted');
            }
        }

        return $this->failed($settings, 'no_candidate');
    }

    /** Why this change needs a person, or null when it does not. */
    public function reasonToAsk(string $current, string $candidate): ?string
    {
        $new = $this->prices->price($candidate);
        $old = $this->prices->price($current);

        return match (true) {
            $new === null => 'price_unknown',
            $old === null => 'current_price_unknown',
            $new['input'] > $old['input'] || $new['output'] > $old['output'] => 'more_expensive',
            ! $this->catalog->knowsHowToRequest($candidate) => 'unknown_to_application',
            default => null,
        };
    }

    /** The settings row, only while the automatic mode has something to do. */
    protected function active(): ?PlatformSetting
    {
        $settings = PlatformSetting::query()->first();

        return $settings !== null && $this->isActive($settings) ? $settings : null;
    }

    protected function isActive(PlatformSetting $settings): bool
    {
        return $settings->ai_model_mode === PlatformSetting::MODEL_AUTOMATIC
            && $settings->ai_enabled
            && ($settings->ai_provider ?? config('lapis.ai.driver')) === 'anthropic'
            && filled($settings->aiCredential() ?? config('lapis.ai.key'));
    }

    protected function currentModel(PlatformSetting $settings): string
    {
        return $settings->ai_model ?? (string) config('lapis.ai.model');
    }

    /**
     * Sonnet is the default when there is no verified Claude family in use.
     * An explicitly configured recognised family remains intentional.
     *
     * @return list<array{id: string, version: string}>
     */
    protected function stableFamily(AiModelList $list, string $current): array
    {
        $family = $this->catalog->isAnthropicId($current)
            && ($list->has($current) || $this->catalog->knowsHowToRequest($current))
            ? $this->catalog->familyOf($current)
            : self::DEFAULT_FAMILY;
        $matches = [];

        foreach ($list->models as $model) {
            if ($model['eligible'] && $model['family'] === $family) {
                $matches[] = ['id' => $model['id'], 'version' => $model['version']];
            }
        }

        return $matches;
    }

    protected function currentVersion(AiModelList $list, string $current): ?string
    {
        // A known model may have just disappeared from the account catalogue.
        // Do not turn that into approval to automatically downgrade.
        $listed = $list->find($current);

        return $listed['version'] ?? ($this->catalog->knowsHowToRequest($current) ? $this->catalog->versionOf($current) : null);
    }

    protected function isNewer(string $id, string $version, string $current, ?string $currentVersion): bool
    {
        if ($id === $current) {
            return false;
        }

        return $currentVersion === null || version_compare($version, $currentVersion, '>');
    }

    /**
     * Lock only the short local commit, never a request to Anthropic. Compare
     * the persisted revision fields, including the encrypted credential by
     * equality only; neither its value nor a fingerprint leaves this method.
     *
     * @param  Closure(PlatformSetting): string  $operation
     */
    protected function withCurrent(PlatformSetting $snapshot, Closure $operation): string
    {
        return DB::transaction(function () use ($snapshot, $operation): string {
            $live = PlatformSetting::query()->lockForUpdate()->find($snapshot->id);

            if ($live === null || ! $this->isActive($live)) {
                return self::SKIPPED;
            }

            foreach ([
                'ai_enabled', 'ai_provider', 'ai_model', 'ai_model_mode', 'ai_model_pending',
                'ai_api_key', 'ai_timeout_seconds', 'ai_max_output_tokens',
            ] as $field) {
                if ($snapshot->getRawOriginal($field) !== $live->getRawOriginal($field)) {
                    return self::SKIPPED;
                }
            }

            return $operation($live);
        });
    }

    protected function adopt(PlatformSetting $settings, string $model, string $trigger): string
    {
        $from = $this->currentModel($settings);
        $failure = $this->trial($settings, $model);

        if ($failure !== null) {
            return $this->failed($settings, $failure);
        }

        $outcome = $this->withCurrent($settings, function (PlatformSetting $live) use ($from, $model, $trigger): string {
            $live->forceFill(['ai_model' => $model, 'ai_model_changed_at' => now()]);
            $this->checked($live, pending: null);

            $this->audit->recordPlatform(
                'ai.model_updated',
                summary: $trigger === 'accepted'
                    ? 'Modelo de IA aceite e atualizado.'
                    : 'Modelo de IA atualizado automaticamente.',
                properties: ['from' => $from, 'to' => $model, 'trigger' => $trigger],
            );

            return self::UPDATED;
        });

        if ($outcome === self::UPDATED) {
            config(['lapis.ai.model' => $model]);
        }

        return $outcome;
    }

    /** Null when the model did the work; otherwise the failure category. */
    protected function trial(PlatformSetting $settings, string $model): ?string
    {
        $ask = new AiAsk(
            useCase: AiUseCase::AdminCapabilityProbe,
            instruction: AiCapabilityProbe::instruction(),
            content: $this->sanitizer->sanitise(AiCapabilityProbe::content()),
            promptVersion: AiCapabilityProbe::VERSION,
        );

        try {
            $answer = $this->gateway->askCandidate($ask, [
                'lapis.ai.driver' => 'anthropic',
                'lapis.ai.model' => $model,
                'lapis.ai.key' => $settings->aiCredential() ?? config('lapis.ai.key'),
            ]);
        } catch (AiBudgetExceeded $refusal) {
            return $refusal->scope();
        } catch (AiUnavailable) {
            return 'unusable_answer';
        } catch (AiRequestFailed $failure) {
            report($failure);

            return $failure->category();
        }

        // Another model may have answered in its place (refusal fallback).
        if ($answer->model !== $model) {
            return 'unusable_answer';
        }

        return AiCapabilityProbe::isUsable($answer->text) ? null : 'unparsable_answer';
    }

    protected function checked(PlatformSetting $settings, ?string $pending): void
    {
        $settings->forceFill([
            'ai_model_pending' => $pending,
            'ai_model_checked_at' => now(),
            'ai_model_failure' => null,
            'ai_model_failed_at' => null,
        ])->save();
    }

    /** The model, and anything awaiting validation, stay as they were. */
    protected function failed(PlatformSetting $settings, string $category): string
    {
        return $this->withCurrent($settings, function (PlatformSetting $live) use ($category): string {
            $live->forceFill([
                'ai_model_checked_at' => now(),
                'ai_model_failure' => $category,
                'ai_model_failed_at' => now(),
            ])->save();

            return self::FAILED;
        });
    }
}
