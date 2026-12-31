<?php

namespace App\Support\Messages;

/**
 * The deterministic provider (tests, local): nothing leaves the machine. It
 * remembers what it was asked in this process, so a test can see the
 * parameters, and a phone ending in 0000 fails on purpose.
 */
final class FakeMessageProvider implements MessageProvider
{
    /** @var list<array{to: string, kind: string, parameters: list<string>}> */
    public static array $sent = [];

    public function available(): bool
    {
        return true;
    }

    /** Kinds a test takes away, as a missing approved template would. */
    public static array $unsupported = [];

    public function supports(string $kind): bool
    {
        return ! in_array($kind, self::$unsupported, true);
    }

    public function send(string $to, string $kind, array $parameters): SendResult
    {
        if (str_ends_with($to, '0000')) {
            return SendResult::failed('http');
        }
        self::$sent[] = ['to' => $to, 'kind' => $kind, 'parameters' => $parameters];

        return new SendResult(true, 'wamid.fake-'.bin2hex(random_bytes(8)));
    }
}
