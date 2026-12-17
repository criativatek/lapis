<?php

namespace App\Services\Diagnostics\Ai;

use App\Models\PlatformSetting;
use App\Services\Ai\AiModelCatalog;
use App\Services\Ai\AiModelList;
use App\Services\Ai\AiRequestFailed;
use App\Services\Ai\AiUnavailable;
use App\Services\Ai\Gateway\AiAsk;
use App\Services\Ai\Gateway\AiGateway;
use App\Services\Ai\Gateway\AiPriceTable;
use App\Services\Ai\Gateway\AiUseCase;
use App\Services\Audit\AuditLog;
use App\Support\Privacy\AiPayloadSanitizer;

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
 * Otherwise it is set aside as «awaiting validation», for one click to accept.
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
        $candidate = $this->candidate($list, $current);

        if ($candidate === null) {
            return $this->failed($settings, 'no_candidate');
        }

        $listed = $list->find($current);

        // The same model, or one older than a current model that is still served.
        if ($listed !== null && ($listed['id'] === $candidate['id'] || version_compare($candidate['version'], $listed['version'], '<'))) {
            $this->checked($settings, pending: null);

            return self::CURRENT;
        }

        if ($this->reasonToAsk($current, $candidate['id']) !== null) {
            $this->checked($settings, pending: $candidate['id']);

            return self::PENDING;
        }

        return $this->adopt($settings, $candidate['id'], 'automatic');
    }

    /** An administrator accepts the model that was set aside. It is still tested. */
    public function accept(string $model): string
    {
        $settings = $this->active();

        if ($settings === null || $settings->ai_model_pending !== $model) {
            return self::SKIPPED;
        }

        return $this->adopt($settings, $model, 'accepted');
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

        $active = $settings !== null
            && $settings->ai_model_mode === PlatformSetting::MODEL_AUTOMATIC
            && $settings->ai_enabled
            && ($settings->ai_provider ?? config('lapis.ai.driver')) === 'anthropic'
            && filled($settings->aiCredential() ?? config('lapis.ai.key'));

        return $active ? $settings : null;
    }

    protected function currentModel(PlatformSetting $settings): string
    {
        return $settings->ai_model ?? (string) config('lapis.ai.model');
    }

    /**
     * The newest stable model of the family in use. A name that is not a Claude
     * id at all (nothing, or «Sonnet») stands for the default family.
     *
     * @return array{id: string, version: string}|null
     */
    protected function candidate(AiModelList $list, string $current): ?array
    {
        $family = str_starts_with($current, 'claude-') ? $this->catalog->familyOf($current) : self::DEFAULT_FAMILY;

        foreach ($list->models as $model) {
            if ($model['latest'] && $model['family'] === $family) {
                return ['id' => $model['id'], 'version' => $model['version']];
            }
        }

        return null;
    }

    protected function adopt(PlatformSetting $settings, string $model, string $trigger): string
    {
        $from = $this->currentModel($settings);
        $failure = $this->trial($settings, $model);

        // Somebody may have saved the screen while the test was running.
        $settings = $this->active();

        if ($settings === null || $this->currentModel($settings) !== $from) {
            return self::SKIPPED;
        }

        if ($failure !== null) {
            return $this->failed($settings, $failure);
        }

        $settings->forceFill(['ai_model' => $model, 'ai_model_changed_at' => now()]);
        $this->checked($settings, pending: null);

        config(['lapis.ai.model' => $model]);

        $this->audit->recordPlatform(
            'ai.model_updated',
            summary: $trigger === 'accepted'
                ? 'Modelo de IA aceite e atualizado.'
                : 'Modelo de IA atualizado automaticamente.',
            properties: ['from' => $from, 'to' => $model, 'trigger' => $trigger],
        );

        return self::UPDATED;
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
        } catch (AiUnavailable) {
            return 'unusable_answer';
        } catch (AiRequestFailed $failure) {
            report($failure);

            return $failure->category();
        }

        // Another model may have answered in its place (refusal fallback).
        if (! str_starts_with($answer->model, $model)) {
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
        $settings->forceFill([
            'ai_model_checked_at' => now(),
            'ai_model_failure' => $category,
            'ai_model_failed_at' => now(),
        ])->save();

        return self::FAILED;
    }
}
