<?php

namespace App\Support\Reviews;

/**
 * Checks a provider's answer before it is stored (AI.md, "Output"): parsed
 * strictly against schema v1 — the keys, the enums, the counts (4
 * suggestions, 3 for, 3 against, 5 questions, 5 tests, 3 red flags) and the
 * lengths (a name 80 characters, a line 160) — and refused whole if any
 * string has a dose (unless the same whole dose, number and unit, is in the
 * input: a drug the patient already takes), a percentage, a link, a named
 * study or guideline, an email, a run of 7 digits or a phone on the record.
 * A unit over a volume ("12 g/dL") is a laboratory value, not a dose. The
 * patient's name is not looked for: the provider never saw it, so a match is
 * a coincidence ("سليمة" for "سليم"). A kept answer lists its
 * suggestions must_exclude first, then likely, then possible.
 */
final class ReviewResultChecker
{
    public const NAME_MAX = 80;

    public const LINE_MAX = 160;

    private const LIMITS = ['suggestions' => 4, 'for' => 3, 'against' => 3, 'ask_or_check' => 5, 'tests' => 5, 'red_flags' => 3];

    private const RANKS = ['must_exclude', 'likely', 'possible'];

    /** A number and a dose unit, in English or Arabic, not over a volume (a concentration), or a frequency. */
    private const DOSE = '/(?:[0-9٠-٩]+(?:[.,٫][0-9٠-٩]+)?\s*(?:mcg|µg|mgs|mg|meq|ml|iu|units?|tablets?|tabs?|caps?|g|ملليجرام|ملجم|مجم|جرام|جم|مل|وحدة|وحدات|قرص|أقراص|اقراص|كبسولة|كبسولات|نقط|نقطة|نقطتين|بخة|بخات|بختين|أمبول|أمبولة|امبول|امبولة|ملعقة|معلقة)(?![\p{L}])(?!\s*\/\s*(?:dl|ml|l|ديسيلتر|لتر|مل)(?![\p{L}])))|(?:\b(?:bid|tid|qid|od)\b|\b(?:once|twice|three times)\s+(?:a\s+)?(?:daily|day)\b|\bevery\s*[0-9٠-٩]+\s*hours?\b)|(?:كل\s*[0-9٠-٩]+\s*ساع)|(?:مر(?:ة|ات|تين)\s*(?:في\s*)?(?:اليوم|يوم(?:ي|ي)ا|يوميًا|يوميا))/iu';

    private const PERCENT = '/[0-9٠-٩]\s*(?:%|٪)|في\s*الم(?:ي|ئ)ة|بالم(?:ي|ئ)ة|percent/iu';

    private const LINK = '~https?://|www\.|\.(?:com|org|net|gov|eg)\b~iu';

    /** A study, a guideline or a source named. */
    private const SOURCE = '/\b(?:study|studies|trial|guideline|guidelines|et al|meta-analysis|NICE|WHO|AHA|ESC|ADA|IDSA|UpToDate|PubMed|Cochrane)\b|دراسة|دراسات|إرشادات|ارشادات|توصيات\s+(?:جمعية|منظمة)/iu';

    public function __construct(private readonly ReviewScrubber $scrubber) {}

    /**
     * @param  string  $answer  the provider's raw text
     * @param  string  $inputText  every string of the review's input, joined: what a dose may repeat
     * @return array{ok: true, result: array<string, mixed>}|array{ok: false, reason: string}
     */
    public function check(string $answer, string $inputText): array
    {
        try {
            $data = json_decode($answer, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return ['ok' => false, 'reason' => 'malformed'];
        }
        $shape = $this->shapeProblem($data);
        if ($shape !== null) {
            return ['ok' => false, 'reason' => $shape];
        }
        foreach ($this->strings($data) as [$text, $max]) {
            if (mb_strlen($text) > $max) {
                return ['ok' => false, 'reason' => 'too_long'];
            }
            $problem = $this->textProblem($text, $inputText);
            if ($problem !== null) {
                return ['ok' => false, 'reason' => $problem];
            }
        }
        usort($data['suggestions'], fn (array $a, array $b) => array_search($a['rank'], self::RANKS, true) <=> array_search($b['rank'], self::RANKS, true));

        return ['ok' => true, 'result' => $data];
    }

    private function shapeProblem(mixed $data): ?string
    {
        $keys = ['enough_info', 'red_flags', 'suggestions', 'ask_or_check', 'tests'];
        if (! is_array($data) || array_is_list($data) || array_diff(array_keys($data), $keys) !== [] || array_diff($keys, array_keys($data)) !== []) {
            return 'shape';
        }
        if (! is_bool($data['enough_info'])) {
            return 'shape';
        }
        foreach (['red_flags', 'suggestions', 'ask_or_check', 'tests'] as $list) {
            if (! is_array($data[$list]) || ! array_is_list($data[$list])) {
                return 'shape';
            }
            if (count($data[$list]) > self::LIMITS[$list]) {
                return 'too_many';
            }
        }
        foreach (['ask_or_check', 'tests'] as $list) {
            foreach ($data[$list] as $item) {
                if (! is_string($item)) {
                    return 'shape';
                }
            }
        }
        foreach ($data['red_flags'] as $flag) {
            if (! is_array($flag) || count($flag) !== 2 || ! is_string($flag['text'] ?? null) || ! is_string($flag['why'] ?? null)) {
                return 'shape';
            }
        }
        foreach ($data['suggestions'] as $suggestion) {
            $want = ['diagnosis', 'rank', 'for', 'against'];
            if (! is_array($suggestion) || array_diff(array_keys($suggestion), $want) !== [] || array_diff($want, array_keys($suggestion)) !== []
                || ! is_string($suggestion['diagnosis']) || ! in_array($suggestion['rank'], self::RANKS, true)) {
                return 'shape';
            }
            foreach (['for', 'against'] as $side) {
                if (! is_array($suggestion[$side]) || ! array_is_list($suggestion[$side]) || count($suggestion[$side]) > self::LIMITS[$side]) {
                    return 'too_many';
                }
                foreach ($suggestion[$side] as $line) {
                    if (! is_string($line)) {
                        return 'shape';
                    }
                }
            }
        }

        return null;
    }

    /**
     * Every string of an answer with its length limit: names (a diagnosis, a test) 80, lines 160.
     *
     * @return list<array{0: string, 1: int}>
     */
    private function strings(array $data): array
    {
        $strings = [];
        foreach ($data['red_flags'] as $flag) {
            $strings[] = [$flag['text'], self::LINE_MAX];
            $strings[] = [$flag['why'], self::LINE_MAX];
        }
        foreach ($data['suggestions'] as $suggestion) {
            $strings[] = [$suggestion['diagnosis'], self::NAME_MAX];
            foreach ([...$suggestion['for'], ...$suggestion['against']] as $line) {
                $strings[] = [$line, self::LINE_MAX];
            }
        }
        foreach ($data['ask_or_check'] as $line) {
            $strings[] = [$line, self::LINE_MAX];
        }
        foreach ($data['tests'] as $test) {
            $strings[] = [$test, self::NAME_MAX];
        }

        return $strings;
    }

    private function textProblem(string $text, string $inputText): ?string
    {
        if (preg_match_all(self::DOSE, $text, $doses) > 0) {
            // The whole doses the input holds, found by the same pattern: "5 mg" is not in "15 mg", "2.5 mg" or a
            // laboratory "5 mg/dL".
            preg_match_all(self::DOSE, $inputText, $held);
            $held = array_map(self::compact(...), $held[0]);
            foreach ($doses[0] as $dose) {
                if (! in_array(self::compact($dose), $held, true)) {
                    return 'dose';
                }
            }
        }
        if (preg_match(self::PERCENT, $text) === 1) {
            return 'percentage';
        }
        if (preg_match(self::LINK, $text) === 1) {
            return 'link';
        }
        if (preg_match(self::SOURCE, $text) === 1) {
            return 'source';
        }
        if ($this->scrubber->answerWouldChange($text)) {
            return 'identifying';
        }

        return null;
    }

    /** A dose as compared with the input: lower case, Latin digits, no spaces ("٥ mg" = "5mg"). */
    private static function compact(string $text): string
    {
        $text = strtr(mb_strtolower($text), ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '٫' => '.', ',' => '.']);

        return preg_replace('/\s+/u', '', $text) ?? $text;
    }
}
