<?php

namespace App\Support\Reviews;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;

/**
 * The Messages API through Laravel's HTTP client, no SDK (AI.md, "Provider"),
 * written from the current documentation:
 * - https://platform.claude.com/docs/en/build-with-claude/structured-outputs:
 *   the schema goes in `output_config.format` as `{type: "json_schema",
 *   schema}`; the JSON comes back in the response's text content block;
 *   string lengths are not enforced, so ReviewResultChecker checks them; the
 *   stop reason is checked before parsing (a refusal or the token limit can
 *   end the answer early).
 * - https://platform.claude.com/docs/en/api/messages: `POST /v1/messages`
 *   with `x-api-key` and `anthropic-version`; `model`, `max_tokens`,
 *   `system`, `messages`; `content[]`, `stop_reason`, `usage.input_tokens`,
 *   `usage.output_tokens`.
 * - https://platform.claude.com/docs/en/api/errors: 429 `rate_limit_error`,
 *   500 `api_error`, 504 `timeout_error`, 529 `overloaded_error` may be
 *   retried; any other 4xx is a failure of this request.
 *
 * No model default: with no key or no model it reports itself unavailable.
 * The key is read only by the worker. Nothing here logs, and no exception
 * leaves with the input, the answer or the key in it.
 */
final class AnthropicReviewProvider implements ReviewProvider
{
    public function __construct(
        private readonly Http $http,
        private readonly ?string $key,
        private readonly ?string $modelName,
        private readonly int $maxTokens,
        private readonly string $baseUrl,
        private readonly string $version,
        private readonly int $timeoutSeconds = 45,
    ) {}

    public function available(): bool
    {
        return $this->key !== null && $this->key !== '' && $this->modelName !== null && $this->modelName !== '';
    }

    public function model(): ?string
    {
        return $this->modelName;
    }

    public function ask(array $input, string $system, array $schema): ProviderAnswer
    {
        if (! $this->available()) {
            return ProviderAnswer::failed('unavailable');
        }
        try {
            $response = $this->http->withHeaders([
                'x-api-key' => $this->key,
                'anthropic-version' => $this->version,
                'content-type' => 'application/json',
            ])->timeout($this->timeoutSeconds)->post(rtrim($this->baseUrl, '/').'/v1/messages', [
                'model' => $this->modelName,
                'max_tokens' => $this->maxTokens,
                'system' => $system,
                // The user message is the input JSON and nothing else (review-prompt v1).
                'messages' => [['role' => 'user', 'content' => json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]],
                'output_config' => ['format' => ['type' => 'json_schema', 'schema' => $schema]],
            ]);
        } catch (ConnectionException) {
            return ProviderAnswer::failed('timeout', retryable: true);
        }

        $status = $response->status();
        if ($status !== 200) {
            return match (true) {
                $status === 429 => ProviderAnswer::failed('rate_limited', retryable: true),
                in_array($status, [500, 504, 529], true) || $status >= 500 => ProviderAnswer::failed('server', retryable: $response->header('x-should-retry') !== 'false'),
                default => ProviderAnswer::failed('http'),
            };
        }

        $body = $response->json();
        $inputTokens = (int) ($body['usage']['input_tokens'] ?? 0);
        $outputTokens = (int) ($body['usage']['output_tokens'] ?? 0);
        $stop = $body['stop_reason'] ?? null;
        if ($stop === 'refusal') {
            return ProviderAnswer::failed('refused', false, $inputTokens, $outputTokens);
        }
        if ($stop !== 'end_turn') {
            // max_tokens or anything else: a cut answer is a failure, never a partial result.
            return ProviderAnswer::failed('cut', false, $inputTokens, $outputTokens);
        }
        $text = null;
        foreach (array_reverse($body['content'] ?? []) as $block) {
            if (($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                $text = $block['text'];
                break;
            }
        }

        return $text === null
            ? ProviderAnswer::failed('cut', false, $inputTokens, $outputTokens)
            : new ProviderAnswer(true, $text, null, false, $inputTokens, $outputTokens);
    }
}
