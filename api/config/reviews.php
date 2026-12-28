<?php

/*
 * The visit-review assistant (AI.md). Off for every clinic until the owner of
 * Clintra turns a clinic on from the panel; REVIEW_ENABLED is the kill switch
 * over all of them. The provider's key is read only by the worker, from its
 * own env file in the deploy kit, never by the web app or the API pool.
 * No model default: with no key or no model the feature reports itself
 * unavailable.
 */
return [
    'enabled' => (bool) env('REVIEW_ENABLED', false),
    // No default: `fake` answers only in a local or testing environment (ReviewController, ReviewWorker).
    'provider' => env('REVIEW_PROVIDER'),
    'model' => env('REVIEW_MODEL'),
    'key' => env('REVIEW_PROVIDER_KEY'),
    'max_tokens' => (int) env('REVIEW_MAX_TOKENS', 2000),
    'base_url' => env('REVIEW_PROVIDER_URL', 'https://api.anthropic.com'),
    'api_version' => env('REVIEW_PROVIDER_VERSION', '2023-06-01'),
    'timeout_seconds' => 45,
    'prompt_version' => 'v1',
    'per_visit_cap' => 5,
    'default_monthly_cap' => 500,
    /* A review that never finished within this many seconds becomes expired. */
    'expire_after_seconds' => 120,
];
