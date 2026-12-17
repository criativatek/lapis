<?php

namespace App\Services\Ai\Gateway;

/**
 * O preço de tabela de um modelo (`config('lapis.ai.prices')`), em USD por milhão
 * de tokens.
 *
 * O QUE SAI DAQUI É UMA ESTIMATIVA. Conta só os tokens registados e ignora
 * descontos, cache e o que o fornecedor não devolveu. Um modelo sem preço dá
 * null — nunca zero, que leria como «não custou nada».
 */
class AiPriceTable
{
    /** O custo em USD, ou null quando o modelo não tem preço. */
    public function estimate(string $model, int $inputTokens, int $outputTokens): ?float
    {
        $price = $this->price($model);

        return $price === null
            ? null
            : ($inputTokens * $price['input'] + $outputTokens * $price['output']) / 1_000_000;
    }

    /**
     * USD por milhão de tokens, ou null quando o modelo não tem preço.
     *
     * @return array{input: float, output: float}|null
     */
    public function price(string $model): ?array
    {
        // Lido como array inteiro e não por `config('lapis.ai.prices.'.$model)`:
        // há nomes de modelo com pontos, que a notação de pontos partiria.
        $prices = config('lapis.ai.prices');
        $price = is_array($prices) ? ($prices[$model] ?? null) : null;

        if (! is_array($price) || ! is_numeric($price['input'] ?? null) || ! is_numeric($price['output'] ?? null)) {
            return null;
        }

        return ['input' => (float) $price['input'], 'output' => (float) $price['output']];
    }
}
