<?php

namespace App\Services\Ai\Budget;

/**
 * What one model charges, in USD per million tokens, plus whatever is billed
 * beside the tokens.
 */
readonly class AiModelPrice
{
    public function __construct(
        public float $input,
        public float $output,
        /** Reasoning («thinking») tokens. */
        public float $thinking,
        /** Reasoning tokens that may be billed ON TOP of the output ceiling. */
        public int $extraThinkingTokens = 0,
        /** Fixed USD charged per request for auxiliary billable operations. */
        public float $perRequest = 0.0,
    ) {}

    /** The dearer of two prices, component by component. */
    public function max(self $other): self
    {
        return new self(
            max($this->input, $other->input),
            max($this->output, $other->output),
            max($this->thinking, $other->thinking),
            max($this->extraThinkingTokens, $other->extraThinkingTokens),
            max($this->perRequest, $other->perRequest),
        );
    }

    /**
     * Cost in millionths of a USD. Output tokens are priced at the dearer of the
     * output and reasoning rates, since the vendors report them added together.
     */
    public function microUsd(int $inputTokens, int $outputTokens, int $thinkingTokens = 0): float
    {
        return $inputTokens * $this->input
            + $outputTokens * max($this->output, $this->thinking)
            + $thinkingTokens * $this->thinking
            + $this->perRequest * 1_000_000;
    }

    /** @return array{input: float, output: float, thinking: float, extra_thinking_tokens: int, per_request: float} */
    public function toArray(): array
    {
        return [
            'input' => $this->input,
            'output' => $this->output,
            'thinking' => $this->thinking,
            'extra_thinking_tokens' => $this->extraThinkingTokens,
            'per_request' => $this->perRequest,
        ];
    }

    /** @param  array<string, mixed>  $values */
    public static function fromArray(array $values): ?self
    {
        foreach (['input', 'output'] as $required) {
            if (! is_numeric($values[$required] ?? null) || (float) $values[$required] < 0) {
                return null;
            }
        }

        $output = (float) $values['output'];

        return new self(
            input: (float) $values['input'],
            output: $output,
            thinking: is_numeric($values['thinking'] ?? null) ? max(0.0, (float) $values['thinking']) : $output,
            extraThinkingTokens: max(0, (int) ($values['extra_thinking_tokens'] ?? 0)),
            perRequest: max(0.0, (float) ($values['per_request'] ?? 0)),
        );
    }
}
