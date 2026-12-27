<?php

namespace App\Services\Ai\Providers;

use Anthropic\Beta\Messages\BetaFallbackBlock;
use Anthropic\Beta\Messages\BetaFallbackMessageIterationUsage;
use Anthropic\Beta\Messages\BetaMessage;
use Anthropic\Beta\Messages\BetaMessageIterationUsage;
use Anthropic\Beta\Messages\BetaTextBlock;
use Anthropic\Beta\Messages\BetaUsage;
use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use App\Services\Ai\AiRequestFailed;
use App\Services\Ai\AiTextProvider;
use App\Services\Ai\AiTextRequest;
use App\Services\Ai\AiTextResponse;
use App\Services\Ai\Budget\DeclaresBillableAttempts;
use Closure;
use GuzzleHttp\Client as HttpClient;
use RuntimeException;
use Throwable;

/**
 * Anthropic's Messages API, through the official PHP SDK.
 *
 * THE INSTRUCTION AND THE TEXT TRAVEL SEPARATELY, as in the other drivers (§30).
 * `system` carries what Lapispro asks for; the single `user` message carries the
 * material Lapispro is holding on somebody else's behalf. Never concatenated.
 *
 * NO SAMPLING PARAMETERS. `AiTextRequest::temperature` is deliberately ignored:
 * the current models answer `temperature`, `top_p` and `top_k` with a 400.
 *
 * THINKING IS PAID FOR OUT OF `maxTokens`, so it is asked for at low effort —
 * the request budget is short and every prompt here is a closed instruction over
 * facts already computed. The parameters are only sent to the models listed
 * below: a model name is operator-typed configuration, and sending nothing is
 * always a valid request (the same rule as `GeminiThinking`).
 *
 * A REFUSAL MAY BE RETRIED BY THE VENDOR, SERVER-SIDE, on the models that offer
 * it. It is still one request from here, and the answer is recorded under the
 * model that actually wrote it.
 *
 * WHAT IS COUNTED IS WHAT IS BILLED. `output_tokens` already includes thinking.
 * The top-level `usage` describes only the attempt that produced the message, so
 * a declined attempt is added from `usage.iterations`. A refusal that arrived
 * before any output is billed only in some categories; the others count nothing.
 * One call is one row, so a declined attempt is priced with the model that
 * answered.
 *
 * THE TIMEOUT LIVES ON THE HTTP CLIENT. The SDK only applies its own `timeout`
 * option to a client it discovered by itself, so this driver builds the client
 * and hands it over with the limit already set.
 *
 * ONE ATTEMPT, NO RETRY (`maxRetries: 0`), for the same reason as the other
 * drivers. And nothing else is asked of the API: no tools, no streaming.
 *
 * NOTHING FROM THE SDK'S EXCEPTIONS IS PASSED ON. They hold the request, with the
 * key in a header, and their message quotes the response body — so only the
 * status and the kind of failure leave this class.
 */
class AnthropicProvider implements AiTextProvider, DeclaresBillableAttempts
{
    /**
     * Explicit so that the SDK does not take a destination from the process
     * environment (`ANTHROPIC_BASE_URL`): where the text goes is not ambient.
     */
    public const BASE_URL = 'https://api.anthropic.com';

    /** Models that accept adaptive thinking together with `effort`. Exact ids, no guessing. */
    protected const ADAPTIVE_THINKING_MODELS = [
        'claude-fable-5-2',
        'claude-fable-5-1',
        'claude-fable-5',
        'claude-mythos-5-2',
        'claude-mythos-5-1',
        'claude-mythos-5',
        'claude-opus-5-5',
        'claude-opus-5',
        'claude-opus-4-8',
        'claude-opus-4-7',
        'claude-opus-4-6',
        'claude-sonnet-5-5',
        'claude-sonnet-5',
        'claude-sonnet-4-6',
        'claude-haiku-5-5',
    ];

    /** Models for which the server-side refusal fallback is asked for. */
    protected const REFUSAL_FALLBACK_MODELS = ['claude-sonnet-5-5', 'claude-opus-5-5'];

    protected const REFUSAL_FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    /** Where the server-side fallback may send a declined request. */
    protected const REFUSAL_FALLBACK_TARGETS = ['claude-sonnet-5', 'claude-opus-5', 'claude-opus-4-8'];

    /** Refusal categories billed even when nothing was produced. */
    protected const BILLED_REFUSAL_CATEGORIES = ['bio', 'frontier_llm', 'reasoning_extraction'];

    /**
     * @param  Closure|null  $handler  a Guzzle handler, to stand in for the network in tests
     */
    public function __construct(
        #[\SensitiveParameter]
        protected string $key,
        protected string $model,
        protected int $timeout,
        protected int $maxOutputTokens,
        protected ?Closure $handler = null,
    ) {}

    /** Whether the model is one this driver sends its full set of parameters to. */
    public static function knows(string $model): bool
    {
        return in_array($model, self::ADAPTIVE_THINKING_MODELS, strict: true);
    }

    public function name(): string
    {
        return 'anthropic';
    }

    public function model(): string
    {
        return $this->model;
    }

    /** The declined attempt and every model it may fall back to can all be charged. */
    public function billableAttempts(): array
    {
        $attempts = [[$this->model]];

        if (in_array($this->model, self::REFUSAL_FALLBACK_MODELS, strict: true)) {
            foreach (self::REFUSAL_FALLBACK_TARGETS as $target) {
                $attempts[] = [$target];
            }
        }

        return $attempts;
    }

    public function complete(AiTextRequest $request): AiTextResponse
    {
        $startedAt = hrtime(true);
        $message = $this->send($request);
        [$inputTokens, $outputTokens] = $this->billedTokensOf($message);

        // The model that ANSWERED, which after a fallback is not the one asked.
        $model = $message->model ?? null;
        $model = is_string($model) && $model !== '' ? $model : $this->model;

        try {
            $text = $this->textOf($message);
        } catch (AiRequestFailed $failure) {
            throw $failure->withUsage($inputTokens, $outputTokens, $model);
        }

        return new AiTextResponse(
            text: $text,
            provider: $this->name(),
            model: $model,
            inputTokens: $inputTokens,
            outputTokens: $outputTokens,
            latencyMilliseconds: (int) round((hrtime(true) - $startedAt) / 1_000_000),
        );
    }

    protected function send(AiTextRequest $request): BetaMessage
    {
        $thinks = in_array($this->model, self::ADAPTIVE_THINKING_MODELS, strict: true);
        $fallsBack = in_array($this->model, self::REFUSAL_FALLBACK_MODELS, strict: true);

        try {
            return $this->client()->beta->messages->create(
                maxTokens: $this->budgetFor($request),
                messages: [['role' => 'user', 'content' => $request->content]],
                model: $this->model,
                system: $request->instruction,
                thinking: $thinks ? ['type' => 'adaptive'] : null,
                outputConfig: $thinks ? ['effort' => 'low'] : null,
                fallbacks: $fallsBack ? 'default' : null,
                betas: $fallsBack ? [self::REFUSAL_FALLBACK_BETA] : null,
            );
        } catch (APIStatusException $exception) {
            throw AiRequestFailed::refused((int) $exception->status);
        } catch (APIConnectionException $exception) {
            report(new RuntimeException('Anthropic could not be reached.'));

            throw $this->timedOut($exception)
                ? AiRequestFailed::timedOut($this->timeout)
                : AiRequestFailed::unreachable();
        } catch (Throwable $exception) {
            // Anything else is a body the SDK could not turn into a message.
            throw AiRequestFailed::unusableAnswer('the response could not be read ('.$exception::class.')');
        }
    }

    protected function client(): Client
    {
        $seconds = max(1, $this->timeout);

        $options = ['timeout' => $seconds, 'connect_timeout' => min(5, $seconds)];

        if ($this->handler !== null) {
            $options['handler'] = $this->handler;
        }

        return new Client(
            apiKey: $this->key,
            baseUrl: static::BASE_URL,
            requestOptions: ['transporter' => new HttpClient($options), 'maxRetries' => 0],
            // No spans: an application-wide tracer must not pick these calls up.
            openTelemetry: false,
        );
    }

    /**
     * The same resolution as the other drivers: a budget on the request was put
     * there by `AiGateway`, anything else gets the installation default.
     */
    protected function budgetFor(AiTextRequest $request): int
    {
        return $request->maxOutputTokens !== null && $request->maxOutputTokens > 0
            ? $request->maxOutputTokens
            : $this->maxOutputTokens;
    }

    /**
     * A 200 IS NOT AN ANSWER. A refusal and a truncated reply both arrive with
     * HTTP 200, and only text blocks are the answer — thinking and fallback
     * markers are not.
     *
     * @throws AiRequestFailed when there is no usable text in the message.
     */
    protected function textOf(BetaMessage $message): string
    {
        $stopReason = $message->stopReason ?? null;

        if ($stopReason === 'refusal') {
            throw AiRequestFailed::unusableAnswer('the request was refused');
        }

        $text = '';

        foreach ($message->content ?? [] as $block) {
            if ($block instanceof BetaTextBlock) {
                $text .= $block->text;
            }
        }

        if ($stopReason === 'max_tokens') {
            throw AiRequestFailed::truncatedAnswer(
                'max_tokens, '.(trim($text) === '' ? 'no text produced' : 'partial text discarded')
            );
        }

        if (! in_array($stopReason, ['end_turn', 'stop_sequence'], strict: true)) {
            throw AiRequestFailed::unusableAnswer('the answer did not end normally');
        }

        if (trim($text) === '') {
            throw AiRequestFailed::unusableAnswer('no text in the answer');
        }

        return $text;
    }

    /**
     * Input and output billed for this request, across every attempt.
     *
     * @return array{int|null, int|null}
     */
    protected function billedTokensOf(BetaMessage $message): array
    {
        $attempts = $this->declinedAttemptsBilled($message);

        if (! $this->wasRefusedWithoutCharge($message)) {
            $attempts[] = [$this->inputTokensOf($message->usage ?? null), $message->usage->outputTokens ?? null];
        }

        $input = array_filter(array_column($attempts, 0), is_int(...));
        $output = array_filter(array_column($attempts, 1), is_int(...));

        // An absent count stays absent.
        return [
            $input === [] ? null : array_sum($input),
            $output === [] ? null : array_sum($output),
        ];
    }

    /**
     * The attempts that declined before another model answered.
     *
     * Only when a fallback model ran (`fallback_message`): otherwise the one
     * `message` entry is the attempt the top-level `usage` already describes.
     * Each hop has its `fallback` block, in the same order, naming why.
     *
     * @return list<array{int|null, int|null}>
     */
    protected function declinedAttemptsBilled(BetaMessage $message): array
    {
        $iterations = $message->usage->iterations ?? [];

        if (array_filter($iterations, fn (object $entry): bool => $entry instanceof BetaFallbackMessageIterationUsage) === []) {
            return [];
        }

        $hops = array_values(array_filter($message->content ?? [], fn (object $block): bool => $block instanceof BetaFallbackBlock));
        $declined = array_values(array_filter($iterations, fn (object $entry): bool => $entry instanceof BetaMessageIterationUsage));
        $billed = [];

        foreach ($declined as $index => $entry) {
            $category = isset($hops[$index]) ? ($hops[$index]->trigger->category ?? null) : null;

            if (($entry->outputTokens ?? 0) > 0 || in_array($category, self::BILLED_REFUSAL_CATEGORIES, strict: true)) {
                $billed[] = [$this->inputTokensOf($entry), $entry->outputTokens ?? null];
            }
        }

        return $billed;
    }

    /** A refusal before any output, in a category that is not charged. */
    protected function wasRefusedWithoutCharge(BetaMessage $message): bool
    {
        if (($message->stopReason ?? null) !== 'refusal' || ($message->usage->outputTokens ?? 0) > 0) {
            return false;
        }

        return ! in_array($message->stopDetails->category ?? null, self::BILLED_REFUSAL_CATEGORIES, strict: true);
    }

    /** Everything that went into one attempt, cached or not. */
    protected function inputTokensOf(BetaUsage|BetaMessageIterationUsage|null $usage): ?int
    {
        $input = $usage->inputTokens ?? null;

        if ($input === null) {
            return null;
        }

        return $input
            + ($usage->cacheCreationInputTokens ?? 0)
            + ($usage->cacheReadInputTokens ?? 0);
    }

    /** Whether the transport gave up waiting, as opposed to never getting there. */
    protected function timedOut(Throwable $exception): bool
    {
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if (str_contains(strtolower($cause->getMessage()), 'timed out')) {
                return true;
            }
        }

        return false;
    }
}
