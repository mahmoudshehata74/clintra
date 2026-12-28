<?php

use App\Support\Reviews\AnthropicReviewProvider;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

/** The Messages API provider (AI.md, "Provider"), against a faked HTTP client: no call leaves the test. */
function anthropicProvider(?string $key = 'test-key', ?string $model = 'test-model'): AnthropicReviewProvider
{
    return new AnthropicReviewProvider(app(Factory::class), $key, $model, 2000, 'https://api.example.test', '2023-06-01');
}

test('with no key or no model it is unavailable and sends nothing', function () {
    Http::fake();
    expect(anthropicProvider(null)->available())->toBeFalse()
        ->and(anthropicProvider('k', null)->available())->toBeFalse()
        ->and(anthropicProvider(null)->ask([], 's', [])->reason)->toBe('unavailable');
    Http::assertNothingSent();
});

test('it sends the schema in output_config.format and the input as the only user message, and reads the text block', function () {
    Http::fake(['*' => Http::response(['content' => [['type' => 'text', 'text' => '{"ok":1}']], 'stop_reason' => 'end_turn',
        'usage' => ['input_tokens' => 120, 'output_tokens' => 40]])]);
    $answer = anthropicProvider()->ask(['complaint' => 'كحة'], 'system text', ['type' => 'object']);
    expect([$answer->ok, $answer->text, $answer->inputTokens, $answer->outputTokens])->toBe([true, '{"ok":1}', 120, 40]);
    Http::assertSent(function ($request) {
        $body = $request->data();

        return $request->url() === 'https://api.example.test/v1/messages'
            && $request->header('x-api-key') === ['test-key'] && $request->header('anthropic-version') === ['2023-06-01']
            && $body['output_config'] === ['format' => ['type' => 'json_schema', 'schema' => ['type' => 'object']]]
            && $body['system'] === 'system text' && $body['messages'] === [['role' => 'user', 'content' => '{"complaint":"كحة"}']];
    });
});

test('a refusal or a cut answer is a failure, never a partial result', function (string $stop, string $reason) {
    Http::fake(['*' => Http::response(['content' => [['type' => 'text', 'text' => '{"enough']], 'stop_reason' => $stop, 'usage' => []])]);
    $answer = anthropicProvider()->ask([], 's', []);
    expect([$answer->ok, $answer->reason, $answer->text])->toBe([false, $reason, null]);
})->with([['refusal', 'refused'], ['max_tokens', 'cut']]);

test('a timeout is a failure that is not tried again: two would outlast the review (AI.md, one retry on 429, 5xx or a rejected answer)', function () {
    Http::fake(fn () => throw new Illuminate\Http\Client\ConnectionException('timed out'));
    $answer = anthropicProvider()->ask([], 's', []);
    expect([$answer->ok, $answer->reason, $answer->retryable])->toBe([false, 'timeout', false]);
});

test('a 429 or a 5xx may be retried; another 4xx is a failure', function (int $status, string $reason, bool $retryable) {
    Http::fake(['*' => Http::response(['type' => 'error', 'error' => ['type' => 'x', 'message' => 'no']], $status)]);
    $answer = anthropicProvider()->ask([], 's', []);
    expect([$answer->ok, $answer->reason, $answer->retryable])->toBe([false, $reason, $retryable]);
})->with([[429, 'rate_limited', true], [529, 'server', true], [500, 'server', true], [400, 'http', false], [401, 'http', false]]);
