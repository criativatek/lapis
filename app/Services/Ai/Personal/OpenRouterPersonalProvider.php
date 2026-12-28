<?php

namespace App\Services\Ai\Personal;

use App\Services\Ai\AiRequestFailed;
use App\Services\Ai\AiTextProvider;
use App\Services\Ai\AiTextRequest;
use App\Services\Ai\AiTextResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;

/**
 * Um pedido pago pela conta OpenRouter do próprio professor (ADR-0024).
 *
 * Construído POR PEDIDO, com a chave da ligação: não é singleton, não lê a
 * configuração do motor da plataforma e o endereço é uma constante. O corpo fixa
 * o destino — um só modelo, sem `models`, `provider.only`, sem substitutos, sem
 * recolha de dados e só ZDR. Sem cabeçalhos de atribuição (`HTTP-Referer`,
 * `X-Title`). Uma tentativa.
 */
class OpenRouterPersonalProvider implements AiTextProvider
{
    /**
     * @param  array{id: string, label: string, providers: list<string>, max_price: array{prompt: int|float, completion: int|float}}  $model
     */
    public function __construct(
        #[SensitiveParameter] protected string $key,
        protected array $model,
        protected int $timeout,
        protected int $maxOutputTokens,
    ) {}

    public function name(): string
    {
        return 'openrouter';
    }

    public function model(): string
    {
        return $this->model['id'];
    }

    public function complete(AiTextRequest $request): AiTextResponse
    {
        $startedAt = hrtime(true);

        try {
            $response = Http::withToken($this->key)
                ->timeout($this->timeout)
                ->connectTimeout(min(5, $this->timeout))
                ->acceptJson()
                ->asJson()
                ->withOptions(['allow_redirects' => false])
                ->post(OpenRouterEndpoints::CHAT_COMPLETIONS, [
                    'model' => $this->model['id'],
                    'temperature' => $request->temperature,
                    'max_tokens' => $request->maxOutputTokens ?? $this->maxOutputTokens,
                    'messages' => [
                        ['role' => 'system', 'content' => $request->instruction],
                        ['role' => 'user', 'content' => $request->content],
                    ],
                    'provider' => [
                        'only' => $this->model['providers'],
                        'allow_fallbacks' => false,
                        'data_collection' => 'deny',
                        'zdr' => true,
                        'max_price' => $this->model['max_price'],
                    ],
                ]);
        } catch (ConnectionException $exception) {
            // A exceção não é relançada nem reportada: os seus rastos levariam a chave.
            throw str_contains(strtolower($exception->getMessage()), 'timed out')
                ? AiRequestFailed::timedOut($this->timeout)
                : AiRequestFailed::unreachable();
        }

        // PRIMEIRO O ERRO, por estado ou no corpo: o fornecedor também responde 200 com `error`.
        $error = $response->json('error');

        if (! $response->successful() || $error !== null) {
            $status = ! $response->successful()
                ? $response->status()
                : (is_array($error) && is_int($error['code'] ?? null) ? $error['code'] : 502);

            throw AiRequestFailed::personalRefused($status);
        }

        $inputTokens = $this->count($response->json('usage.prompt_tokens'));
        $outputTokens = $this->count($response->json('usage.completion_tokens'));
        $cost = $response->json('usage.cost');
        $costMicros = is_int($cost) || is_float($cost) ? max(0, (int) round($cost * 1_000_000)) : null;
        $billed = fn (AiRequestFailed $exception): AiRequestFailed => $exception
            ->withUsage($inputTokens, $outputTokens)
            ->withReportedCost($costMicros);

        $destination = $response->json('provider');

        // Sem destino declarado não há prova, mas também não há incidente: só se recusa.
        if (! is_string($destination) || $destination === '') {
            throw $billed(AiRequestFailed::unusableAnswer('no destination declared'));
        }

        if (! $this->isApproved($destination)) {
            throw $billed(UnapprovedDestination::answered());
        }

        if ($response->json('choices.0.finish_reason') === 'length') {
            throw $billed(AiRequestFailed::truncatedAnswer('finish_reason length'));
        }

        // Um erro a meio da geração deixa texto parcial: não é uma resposta.
        if ($response->json('choices.0.finish_reason') === 'error') {
            throw $billed(AiRequestFailed::unusableAnswer('finish_reason error'));
        }

        $text = $response->json('choices.0.message.content');

        if (! is_string($text) || trim($text) === '') {
            throw $billed(AiRequestFailed::unusableAnswer('no text in the first choice'));
        }

        return new AiTextResponse(
            text: $text,
            provider: $this->name(),
            model: $this->model['id'],
            inputTokens: $inputTokens,
            outputTokens: $outputTokens,
            latencyMilliseconds: (int) round((hrtime(true) - $startedAt) / 1_000_000),
            reportedCostMicros: $costMicros,
        );
    }

    /**
     * O OpenRouter devolve o nome do destino («Anthropic», «Amazon Bedrock»);
     * a lista usa identificadores.
     */
    protected function isApproved(string $destination): bool
    {
        $slug = strtolower(str_replace(' ', '-', trim($destination)));

        return in_array($slug, $this->model['providers'], true);
    }

    protected function count(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;
    }
}
