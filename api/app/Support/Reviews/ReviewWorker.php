<?php

namespace App\Support\Reviews;

use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * One step of the reviews queue (AI.md, "Flow" 4): claim the oldest queued
 * review through review_claim() (its own committed statement), ask the
 * provider with no transaction open, check the answer, and store it through
 * review_finish(). A 429, a 5xx or an answer the checker refused is tried
 * once more; a second failure, or any other, ends the review as failed with
 * its named reason. A cancelled or expired review is not written over (its
 * tokens are still counted). The kill switch (REVIEW_ENABLED) holds here too.
 * Nothing here logs, and no input, answer or name leaves in an exception.
 */
class ReviewWorker
{
    public function __construct(private readonly Http $http) {}

    /** Whether a review was claimed. */
    public function runOnce(): bool
    {
        $db = DB::connection('pgsql_worker');
        $claimed = json_decode((string) $db->selectOne('SELECT review_claim() AS job')->job, true);
        if (! is_array($claimed)) {
            return false;
        }
        try {
            $outcome = $this->review($claimed);
        } catch (Throwable) {
            $outcome = ['status' => 'failed', 'failure' => 'worker_error'];
        }
        $db->selectOne('SELECT review_finish(?::uuid, ?::jsonb) AS done', [
            $claimed['id'], json_encode($outcome, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ]);

        return true;
    }

    /** @return array<string, mixed> review_finish's payload */
    private function review(array $claimed): array
    {
        $input = is_array($claimed['input'] ?? null) ? $claimed['input'] : null;
        $version = (string) ($claimed['prompt_version'] ?? '');
        $provider = $this->provider((string) ($claimed['provider'] ?? ''));
        if ($input === null || preg_match('/^v[0-9]+$/', $version) !== 1 || ! is_file(resource_path("reviews/{$version}/system.txt"))) {
            return ['status' => 'failed', 'failure' => 'invalid_job'];
        }
        // The kill switch holds the worker too: a review queued before it was thrown is never sent.
        if (! config('reviews.enabled')) {
            return ['status' => 'failed', 'failure' => 'disabled'];
        }
        if ($provider === null || ! $provider->available()) {
            return ['status' => 'failed', 'failure' => 'unavailable'];
        }
        $system = (string) file_get_contents(resource_path("reviews/{$version}/system.txt"));
        $schema = json_decode((string) file_get_contents(resource_path("reviews/{$version}/schema.json")), true, 64, JSON_THROW_ON_ERROR);
        $checker = new ReviewResultChecker(new ReviewScrubber((string) ($claimed['name'] ?? ''), array_filter([(string) ($claimed['phone'] ?? '')])));
        $inputText = ReviewInputBuilder::text($input);

        $tokens = [0, 0];
        $failure = 'unavailable';
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $answer = $provider->ask($input, $system, $schema);
            $tokens = [$tokens[0] + $answer->inputTokens, $tokens[1] + $answer->outputTokens];
            if ($answer->ok) {
                $checked = $checker->check((string) $answer->text, $inputText);
                if ($checked['ok']) {
                    return ['status' => 'done', 'result' => $checked['result'], 'model' => $provider->model(),
                        'input_tokens' => $tokens[0], 'output_tokens' => $tokens[1]];
                }
                // A rejected answer is tried once more.
                $failure = $checked['reason'];

                continue;
            }
            $failure = (string) $answer->reason;
            if (! $answer->retryable) {
                break;
            }
        }

        return ['status' => 'failed', 'failure' => $failure, 'model' => $provider->model(),
            'input_tokens' => $tokens[0], 'output_tokens' => $tokens[1]];
    }

    private function provider(string $name): ?ReviewProvider
    {
        return match ($name) {
            // The deterministic provider never answers a real clinic.
            'fake' => app()->environment('local', 'testing') ? new FakeReviewProvider : null,
            'anthropic' => new AnthropicReviewProvider($this->http, config('reviews.key'), config('reviews.model'),
                (int) config('reviews.max_tokens'), (string) config('reviews.base_url'), (string) config('reviews.api_version'),
                (int) config('reviews.timeout_seconds')),
            default => null,
        };
    }
}
