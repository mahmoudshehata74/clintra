<?php

namespace App\Support\Reviews;

/**
 * Who answers a review (AI.md, "Provider"): `fake` (deterministic, tests and
 * local) or `anthropic`. A provider never logs or throws with the input or
 * the answer in it.
 */
interface ReviewProvider
{
    /** Whether it can answer at all (a real provider needs its key and model); unavailable, the feature says so. */
    public function available(): bool;

    /** The model it asks, for the review row; null when it has none. */
    public function model(): ?string;

    /**
     * Asks once. A cut answer, a refusal or an HTTP failure is a ProviderAnswer
     * with `ok` false and a reason; the text is returned only with `ok` true.
     *
     * @param  array<string, mixed>  $input  the scrubbed input (ReviewInputBuilder)
     * @param  array<string, mixed>  $schema  the answer's JSON schema
     */
    public function ask(array $input, string $system, array $schema): ProviderAnswer;
}
