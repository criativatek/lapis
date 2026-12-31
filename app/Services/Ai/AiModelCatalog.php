<?php

namespace App\Services\Ai;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use App\Models\PlatformSetting;
use App\Services\Ai\Providers\AnthropicProvider;
use Closure;
use GuzzleHttp\Client as HttpClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Which models a vendor offers, asked of the vendor itself.
 *
 * NO MODEL NAME IS WRITTEN IN THIS CLASS. Model names change without warning, so
 * «the newest Sonnet» is derived from what the API returned: the family from the
 * shape of the id, the order from the creation date (or the version, when the
 * API gives no date).
 *
 * READ ONLY, AND IT NEVER CHANGES A SETTING. It informs the backoffice screen,
 * the validation of what is typed there, and `AiModelUpdater`, which is the one
 * that decides whether anything changes.
 *
 * NOTHING SECRET LEAVES IT. The key travels in a header, the cache key holds a
 * keyed hash of it, and a failure is reduced to a category before it is logged
 * or shown — the vendors' exceptions and error bodies are never passed on.
 *
 * @phpstan-import-type ListedModel from AiModelList
 */
class AiModelCatalog
{
    /** The drivers whose vendor can be asked. `chat-completions` has no standard list. */
    public const LISTABLE = ['anthropic', 'gemini'];

    protected const TTL_HOURS = 6;

    /** A screen is waiting, so shorter than a generation may take. */
    protected const TIMEOUT_SECONDS = 10;

    protected const MAX_PAGES = 10;

    /** The family recommended by default on each vendor — a family, never a model. */
    protected const RECOMMENDED_FAMILY = ['anthropic' => 'sonnet', 'gemini' => 'flash'];

    /** Id parts that say «this is not a stable release». */
    protected const UNSTABLE_MARKERS = ['preview', 'exp', 'experimental', 'latest', 'beta'];

    /** Gemini ids that answer `generateContent` but are not text engines. */
    protected const NOT_TEXT_MARKERS = ['image', 'tts', 'audio', 'live', 'embedding', 'robotics', 'computer', 'customtools'];

    /**
     * @param  Closure|null  $anthropicHandler  a Guzzle handler, to stand in for the network in tests
     */
    public function __construct(protected ?Closure $anthropicHandler = null, protected ?AiExternalCommunication $external = null) {}

    /** How many `enabling()` scopes are open. */
    protected int $enablingScopes = 0;

    /**
     * Runs `$work` for a request that is itself turning the engine on, so that
     * confirming the model it names is the one consultation the stored (still
     * off) switch does not refuse.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function enabling(Closure $work): mixed
    {
        $this->enablingScopes++;

        try {
            return $work();
        } finally {
            $this->enablingScopes--;
        }
    }

    public function for(?string $provider, bool $refresh = false): AiModelList
    {
        // Um fornecedor não aprovado, ou que a lista de subcontratantes em vigor ainda não
        // identifica, não é consultado: a lista também leva a credencial.
        if (! in_array($provider, self::LISTABLE, strict: true)
            || ! app(AiTextProviders::class)->isApproved($provider)
            || ! app(AiTextProviders::class)->isListed($provider)) {
            return new AiModelList($provider, AiModelList::UNSUPPORTED);
        }

        $key = $this->credential();

        // THE GLOBAL SWITCH, BEFORE ANYTHING LEAVES THE SERVER. While it is off
        // the vendor is not asked — refreshed or not — and what was already
        // cached stays readable, with the reason it cannot be refreshed.
        if ($this->enablingScopes === 0 && ! $this->external()->allowed()) {
            $cached = $key === null ? null : Cache::get($this->cacheKey($provider, $key));

            return $cached === null
                ? new AiModelList($provider, AiModelList::SUSPENDED, message: $this->external()->message(), suspended: true)
                : new AiModelList($provider, AiModelList::OK, $cached['models'], $this->external()->message(), $cached['fetched_at'], cached: true, suspended: true);
        }

        if ($key === null) {
            return new AiModelList($provider, AiModelList::NO_CREDENTIAL, message: __('Guarde uma credencial para poder confirmar o identificador no catálogo.'));
        }

        $cacheKey = $this->cacheKey($provider, $key);

        if (! $refresh) {
            /** @var array{models: list<ListedModel>, fetched_at: string}|null $cached */
            $cached = Cache::get($cacheKey);

            if ($cached !== null) {
                return new AiModelList($provider, AiModelList::OK, $cached['models'], fetchedAt: $cached['fetched_at'], cached: true);
            }
        }

        try {
            $found = $provider === 'anthropic' ? $this->fromAnthropic($key) : $this->fromGemini($key);
        } catch (AiRequestFailed $failure) {
            return $this->failed($provider, $failure->category());
        } catch (APIStatusException $exception) {
            return $this->failed($provider, AiRequestFailed::refused((int) $exception->status)->category());
        } catch (APIConnectionException|ConnectionException) {
            return $this->failed($provider, 'unreachable');
        } catch (Throwable) {
            return $this->failed($provider, 'unusable_answer');
        }

        // An empty list would declare every name invalid, so it is a failure.
        if ($found === []) {
            return $this->failed($provider, 'unusable_answer');
        }

        $entry = ['models' => $this->rank($provider, $found), 'fetched_at' => now()->toIso8601String()];

        Cache::put($cacheKey, $entry, now()->addHours(self::TTL_HOURS));

        return new AiModelList($provider, AiModelList::OK, $entry['models'], fetchedAt: $entry['fetched_at']);
    }

    /** The family a model id belongs to: `claude-sonnet-5-5` is «sonnet». */
    public function familyOf(string $model): string
    {
        return $this->describe($model)[0];
    }

    public function versionOf(string $model): string
    {
        return $this->describe($model)[1];
    }

    /** Syntax only: the account catalogue still has to confirm that the id exists. */
    public function isAnthropicId(string $model): bool
    {
        return preg_match('/\Aclaude-(?=[a-z0-9-]*[0-9])[a-z0-9]+(?:-[a-z0-9]+)*\z/', $model) === 1;
    }

    /** Whether the application already knows how to ask this Claude model for an answer. */
    public function knowsHowToRequest(string $model): bool
    {
        return AnthropicProvider::knows($model);
    }

    /**
     * What is stored wins over the environment, the same rule the engine follows.
     * Read here too because the boot override is skipped while the switch is off.
     */
    protected function credential(): ?string
    {
        $key = PlatformSetting::query()->first()?->aiCredential() ?? config('lapis.ai.key');

        return is_string($key) && trim($key) !== '' ? $key : null;
    }

    protected function cacheKey(string $provider, #[\SensitiveParameter] string $key): string
    {
        return 'ai-models:'.$provider.':'.hash_hmac('sha256', $key.'|'.config('lapis.ai.gemini.base_url'), (string) config('app.key'));
    }

    protected function external(): AiExternalCommunication
    {
        return $this->external ??= app(AiExternalCommunication::class);
    }

    protected function failed(string $provider, string $category): AiModelList
    {
        Log::warning('AI model list unavailable.', ['provider' => $provider, 'category' => $category]);

        $cause = match ($category) {
            'unauthorized' => __('O fornecedor rejeitou a credencial. Verifique se a chave guardada é deste fornecedor e tem permissão.'),
            'rate_limited' => __('O fornecedor está a limitar os pedidos. Tente novamente dentro de instantes.'),
            'timeout', 'unreachable' => __('Não foi possível contactar o fornecedor.'),
            'provider_error' => __('O fornecedor devolveu um erro.'),
            default => __('O fornecedor não devolveu uma lista de modelos utilizável.'),
        };

        return new AiModelList($provider, AiModelList::FAILED, message: $cause.' '.__('O modelo guardado não será substituído sem confirmação.'));
    }

    /**
     * @return list<array{id: string, name: string, created_at: ?string, deprecated: bool}>
     */
    protected function fromAnthropic(#[\SensitiveParameter] string $key): array
    {
        $options = ['timeout' => self::TIMEOUT_SECONDS, 'connect_timeout' => 5];

        if ($this->anthropicHandler !== null) {
            $options['handler'] = $this->anthropicHandler;
        }

        $client = new Client(
            apiKey: $key,
            baseUrl: AnthropicProvider::BASE_URL,
            requestOptions: ['transporter' => new HttpClient($options), 'maxRetries' => 0],
            openTelemetry: false,
        );

        $models = [];

        foreach ($client->models->list(limit: 1000)->pagingEachItem() as $model) {
            $models[] = [
                'id' => $model->id,
                'name' => $model->displayName ?? $model->id,
                'created_at' => ($model->createdAt ?? null)?->format(DATE_ATOM),
                'deprecated' => ($model->lifecycle ?? 'active') !== 'active',
            ];
        }

        return $models;
    }

    /**
     * @return list<array{id: string, name: string, created_at: ?string, deprecated: bool}>
     *
     * @throws AiRequestFailed when the vendor refuses the request
     */
    protected function fromGemini(#[\SensitiveParameter] string $key): array
    {
        $models = [];
        $pageToken = null;

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            // The key in a header, never in the URL — as in GeminiProvider.
            $response = Http::withHeaders(['x-goog-api-key' => $key])
                ->timeout(self::TIMEOUT_SECONDS)
                ->connectTimeout(5)
                ->acceptJson()
                ->get(config('lapis.ai.gemini.base_url').'/models', array_filter(['pageSize' => 1000, 'pageToken' => $pageToken]));

            if ($response->failed()) {
                // Google answers an invalid key with 400, and a listing has
                // nothing else in it that could be malformed.
                throw AiRequestFailed::refused($response->status() === 400 ? 401 : $response->status());
            }

            foreach ((array) $response->json('models') as $model) {
                if (! is_array($model) || ! is_string($model['name'] ?? null)
                    || ! in_array('generateContent', (array) ($model['supportedGenerationMethods'] ?? []), strict: true)) {
                    continue;
                }

                $id = (string) preg_replace('#^models/#', '', $model['name']);

                $models[] = [
                    'id' => $id,
                    'name' => is_string($model['displayName'] ?? null) ? $model['displayName'] : $id,
                    // The listing carries no date; the version in the id orders them.
                    'created_at' => null,
                    'deprecated' => false,
                ];
            }

            $pageToken = $response->json('nextPageToken');

            if (! is_string($pageToken) || $pageToken === '') {
                break;
            }
        }

        return $models;
    }

    /**
     * Family, version and «newest» — all derived from the ids and dates received.
     *
     * @param  list<array{id: string, name: string, created_at: ?string, deprecated: bool}>  $found
     * @return list<ListedModel>
     */
    protected function rank(string $provider, array $found): array
    {
        $models = [];

        foreach ($found as $model) {
            [$family, $version, $stable] = $this->describe($model['id']);

            $models[] = [
                'id' => $model['id'],
                'name' => $model['name'],
                'family' => $family,
                'version' => $version,
                'created_at' => $model['created_at'],
                'eligible' => $stable && ! $model['deprecated'],
                'latest' => false,
                'recommended' => false,
            ];
        }

        $recommended = self::RECOMMENDED_FAMILY[$provider];

        // The recommended family first, then by family; newest first inside each.
        usort($models, function (array $a, array $b) use ($recommended): int {
            return [$a['family'] !== $recommended, $a['family']] <=> [$b['family'] !== $recommended, $b['family']]
                ?: strtotime($b['created_at'] ?? '1970-01-01') <=> strtotime($a['created_at'] ?? '1970-01-01')
                ?: version_compare($b['version'], $a['version'])
                ?: strcmp($a['id'], $b['id']);
        });

        $seen = [];

        foreach ($models as $index => $model) {
            if ($model['eligible'] && ! isset($seen[$model['family']])) {
                $seen[$model['family']] = true;
                $models[$index]['latest'] = true;
                $models[$index]['recommended'] = $model['family'] === $recommended;
            }
        }

        return $models;
    }

    /**
     * `claude-sonnet-5-5` is family «sonnet», version 5.5; `gemini-3.5-flash-lite`
     * is family «flash-lite», version 3.5.
     *
     * @return array{string, string, bool} family, version, whether it is a stable undated text model
     */
    protected function describe(string $id): array
    {
        $parts = explode('-', strtolower($id));
        $vendor = array_shift($parts);

        // A date (`20251001`, `09-2025`) or a pinned revision (`001`).
        $dated = array_filter($parts, fn (string $part): bool => preg_match('/^(\d{3,}|0\d)$/', $part) === 1) !== [];
        $stable = ! $dated && array_intersect($parts, self::UNSTABLE_MARKERS) === [];

        $versions = array_values(array_filter($parts, fn (string $part): bool => preg_match('/^(\d{1,2}(\.\d+)?)$/', $part) === 1));
        $words = array_values(array_filter(
            $parts,
            fn (string $part): bool => preg_match('/^\d/', $part) !== 1 && ! in_array($part, self::UNSTABLE_MARKERS, strict: true),
        ));

        if ($vendor === 'claude') {
            return [$words[0] ?? 'claude', implode('.', $versions), $stable];
        }

        if ($vendor === 'gemini') {
            return [
                $words === [] ? 'gemini' : implode('-', $words),
                $versions[0] ?? '0',
                $stable && $versions !== [] && array_intersect($words, self::NOT_TEXT_MARKERS) === [],
            ];
        }

        // Another line sharing the API (e.g. open models): listed, never recommended.
        return [(string) $vendor, $versions[0] ?? '0', false];
    }
}
