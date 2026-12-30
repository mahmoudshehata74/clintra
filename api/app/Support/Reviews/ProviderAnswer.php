<?php

namespace App\Support\Reviews;

/**
 * One call's outcome. `reason` names a failure: `timeout`, `rate_limited`,
 * `server`, `refused` (the model's refusal), `cut` (max tokens), `http`
 * (any other status), `unavailable`. `retryable` says whether one more try
 * may help (AI.md: a 429, a 5xx or an answer the checker refused).
 */
final class ProviderAnswer
{
    public function __construct(
        public readonly bool $ok,
        public readonly ?string $text = null,
        public readonly ?string $reason = null,
        public readonly bool $retryable = false,
        public readonly int $inputTokens = 0,
        public readonly int $outputTokens = 0,
    ) {}

    public static function failed(string $reason, bool $retryable = false, int $inputTokens = 0, int $outputTokens = 0): self
    {
        return new self(false, null, $reason, $retryable, $inputTokens, $outputTokens);
    }
}
