<?php

namespace App\Support\Reviews;

/**
 * The deterministic provider (tests, local, the demo): the same input gives
 * the same answer, built only from words of the input, never a dose. A
 * complaint naming a scenario makes it misbehave on purpose, so the worker's
 * paths can be driven: "fake:timeout", "fake:429", "fake:malformed",
 * "fake:refusal", "fake:dose", "fake:cut".
 */
final class FakeReviewProvider implements ReviewProvider
{
    public function available(): bool
    {
        return true;
    }

    public function model(): ?string
    {
        return 'fake-1';
    }

    public function ask(array $input, string $system, array $schema): ProviderAnswer
    {
        $complaint = (string) ($input['complaint'] ?? '');
        foreach (['timeout' => [false, 'timeout', false], '429' => [false, 'rate_limited', true], 'refusal' => [false, 'refused', false], 'cut' => [false, 'cut', false]] as $scenario => [, $reason, $retryable]) {
            if (str_contains($complaint, 'fake:'.$scenario)) {
                return ProviderAnswer::failed($reason, $retryable, 100, 0);
            }
        }
        if (str_contains($complaint, 'fake:malformed')) {
            return new ProviderAnswer(true, '{"enough_info": tr', null, false, 100, 5);
        }
        $impression = (string) ($input['doctor_impression'] ?? '');
        $thin = mb_strlen($complaint) < 8 && ! isset($input['exam']);
        $answer = [
            'enough_info' => ! $thin,
            'red_flags' => [],
            'suggestions' => $thin ? [] : [[
                'diagnosis' => mb_substr($impression !== '' ? $impression : 'تشخيص للمراجعة', 0, 80),
                'rank' => 'likely',
                'for' => [mb_substr('مكتوب: '.$complaint, 0, 160)],
                'against' => str_contains($complaint, 'fake:dose') ? ['خد 500 مجم كل 8 ساعات'] : [],
            ]],
            'ask_or_check' => ['من إمتى بدأت الأعراض؟'],
            'tests' => $thin ? [] : ['CBC'],
        ];

        return new ProviderAnswer(true, json_encode($answer, JSON_UNESCAPED_UNICODE), null, false, 100 + mb_strlen($complaint), 60);
    }
}
