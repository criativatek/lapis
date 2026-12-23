<?php

namespace App\Services\Ai;

/**
 * What a vendor answered when asked which models it offers — or why there is no
 * such answer.
 *
 * ONLY `ok` CAN CONFIRM A MODEL NAME. When the list is unavailable, the
 * caller must preserve the last valid configuration rather than guess.
 *
 * @phpstan-type ListedModel array{
 *     id: string,
 *     name: string,
 *     family: string,
 *     version: string,
 *     created_at: ?string,
 *     eligible: bool,
 *     latest: bool,
 *     recommended: bool,
 * }
 */
class AiModelList
{
    public const OK = 'ok';

    public const UNSUPPORTED = 'unsupported';

    public const NO_CREDENTIAL = 'no_credential';

    public const FAILED = 'failed';

    /** The global AI switch is off: the vendor was not asked. */
    public const SUSPENDED = 'suspended';

    /**
     * @param  list<ListedModel>  $models  newest first within each family
     */
    public function __construct(
        public readonly ?string $provider,
        public readonly string $status,
        public readonly array $models = [],
        public readonly ?string $message = null,
        public readonly ?string $fetchedAt = null,
        public readonly bool $cached = false,
        public readonly bool $suspended = false,
    ) {}

    public function isAvailable(): bool
    {
        return $this->status === self::OK;
    }

    /**
     * Whether the vendor would serve this name: a listed id, or the undated
     * alias of a listed dated one (`claude-haiku-4-5` for
     * `claude-haiku-4-5-20251001`), which the listing does not repeat.
     */
    public function has(string $model): bool
    {
        return $this->find($model) !== null;
    }

    /**
     * The listed entry a name stands for, by the same rule as `has()`.
     *
     * @return ListedModel|null
     */
    public function find(string $model): ?array
    {
        foreach ($this->models as $listed) {
            if ($listed['id'] === $model || preg_match('/^'.preg_quote($model, '/').'-\d{8}$/', $listed['id']) === 1) {
                return $listed;
            }
        }

        return null;
    }

    /**
     * What the operator probably meant by a name that is not listed: the model
     * with that readable name, else the newest of the family the text mentions,
     * else the recommended one.
     */
    public function suggestionFor(string $typed): ?string
    {
        $squash = static fn (string $text): string => (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower($text));
        $wanted = $squash($typed);

        foreach ($this->models as $listed) {
            if ($squash($listed['name']) === $wanted || $squash($listed['id']) === $wanted) {
                return $listed['id'];
            }
        }

        $best = null;
        $bestLength = 0;
        $recommended = null;

        foreach ($this->models as $listed) {
            $family = $squash($listed['family']);
            // The longest family wins, so that «flash lite» is not read as «flash».
            if ($listed['latest'] && strlen($family) > $bestLength && str_contains($wanted, $family)) {
                $best = $listed['id'];
                $bestLength = strlen($family);
            }

            if ($listed['recommended']) {
                $recommended = $listed['id'];
            }
        }

        return $best ?? $recommended;
    }

    /**
     * @return array{provider: ?string, status: string, models: list<ListedModel>, message: ?string, fetched_at: ?string, suspended: bool}
     */
    public function toArray(): array
    {
        return [
            'provider' => $this->provider,
            'status' => $this->status,
            'models' => $this->models,
            'message' => $this->message,
            'fetched_at' => $this->fetchedAt,
            'suspended' => $this->suspended,
        ];
    }
}
