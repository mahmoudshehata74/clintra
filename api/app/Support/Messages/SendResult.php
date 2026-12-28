<?php

namespace App\Support\Messages;

/** One send's outcome: the provider's message id, or a named reason (`rate_limited`, `server`, `http`, `timeout`, `unavailable`). */
final class SendResult
{
    public function __construct(
        public readonly bool $ok,
        public readonly ?string $messageId = null,
        public readonly ?string $reason = null,
    ) {}

    public static function failed(string $reason): self
    {
        return new self(false, null, $reason);
    }
}
