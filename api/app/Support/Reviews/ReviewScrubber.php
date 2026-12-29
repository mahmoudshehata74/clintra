<?php

namespace App\Support\Reviews;

/**
 * Takes out of a review's text what could name the patient (AI.md, "Input"):
 * the patient's name and each part of it of 3 letters or more, Arabic letter
 * variants folded and a joined prefix (و ف ب ل ك ال and their combinations)
 * allowed; the phones on the record; any run of 7 or more digits in either
 * digit set, spaces or dashes between them allowed; emails and links. Each
 * becomes "[محذوف]". It errs on removing: a word that is also a part of the
 * name goes, even when it was meant as a common word, and so does a word
 * holding a part of 4 letters or more.
 */
final class ReviewScrubber
{
    public const REMOVED = '[محذوف]';

    /** Joined prefixes, longest first, a word may carry before a name. */
    private const PREFIXES = ['وبال', 'وال', 'بال', 'فال', 'كال', 'لل', 'ال', 'و', 'ف', 'ب', 'ل', 'ك'];

    /** @var list<string> */
    private array $nameParts;

    /** @var list<string> */
    private array $phoneDigits;

    /**
     * @param  list<string>  $phones  the phones on the record, in any form
     */
    public function __construct(string $patientName, array $phones = [])
    {
        $parts = preg_split('/\s+/u', self::fold($patientName), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $this->nameParts = array_values(array_unique(array_filter(
            array_map(fn (string $part) => self::stripPrefix($part, keepBare: true), $parts),
            fn (string $part) => mb_strlen($part) >= 3,
        )));
        $this->phoneDigits = array_values(array_filter(array_map(
            fn (string $phone) => ltrim(self::latinDigits(preg_replace('/\D+/u', '', self::latinDigits($phone)) ?? ''), '0'),
            $phones,
        ), fn (string $digits) => strlen($digits) >= 7));
    }

    public function scrub(string $text): string
    {
        $text = $this->scrubNumbersAndAddresses($text);
        if ($this->nameParts === []) {
            return $text;
        }

        return preg_replace_callback('/[\p{L}\p{M}]+/u', function (array $match) {
            $word = self::fold($match[0]);
            foreach ([$word, self::stripPrefix($word, keepBare: false)] as $candidate) {
                if (in_array($candidate, $this->nameParts, true)) {
                    return self::REMOVED;
                }
            }
            // Not sure is removed: a word holding a part of 4 letters or more ("عبدالرحمن", "لسلماوي").
            foreach ($this->nameParts as $part) {
                if (mb_strlen($part) >= 4 && str_contains($word, $part)) {
                    return self::REMOVED;
                }
            }

            return $match[0];
        }, $text) ?? $text;
    }

    /**
     * Whether an answer still holds a link, an email, a run of 7 or more
     * digits or a phone on the record: the result checker's test. The name is
     * not looked for: the provider never saw it, so a word that is also a part
     * of it ("سليمة" for "سليم") is a coincidence, not a leak.
     */
    public function answerWouldChange(string $text): bool
    {
        return $this->scrubNumbersAndAddresses($text) !== $text;
    }

    private function scrubNumbersAndAddresses(string $text): string
    {
        // Links and emails first: their parts could look like words.
        $text = preg_replace('~(?:https?://|www\.)\S+~iu', self::REMOVED, $text) ?? $text;
        $text = preg_replace('/[^\s@]+@[^\s@]+\.[^\s@]+/u', self::REMOVED, $text) ?? $text;
        // Runs of 7 or more digits (Latin or Arabic-Indic), single spaces or dashes between them.
        $text = preg_replace_callback('/[0-9٠-٩](?:[ \-]?[0-9٠-٩]){6,}/u', fn () => self::REMOVED, $text) ?? $text;
        foreach ($this->phoneDigits as $digits) {
            // A phone on the record written in pieces the run rule did not catch (its last 7 digits are enough).
            $tail = substr($digits, -7);
            $pattern = '/'.implode('[ \-]*', array_map(fn (string $digit) => '['.$digit.self::arabicDigit($digit).']', str_split($tail))).'/u';
            $text = preg_replace($pattern, self::REMOVED, $text) ?? $text;
        }

        return $text;
    }

    /** Whether scrubbing would still change the text. */
    public function wouldChange(string $text): bool
    {
        return $this->scrub($text) !== $text;
    }

    /** Arabic letter variants folded (أ إ آ ٱ → ا, ى → ي, ة → ه, ؤ → و, ئ → ي), marks and tatweel dropped, Latin lowered. */
    public static function fold(string $text): string
    {
        $text = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $text) ?? $text;

        return mb_strtolower(strtr($text, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي', 'ة' => 'ه', 'ؤ' => 'و', 'ئ' => 'ي']));
    }

    /**
     * A word without one joined prefix, if what is left is still 3 letters.
     * With $keepBare, a name part keeps "ال" only when it is all there is to
     * strip (a name written "السيد" is matched as "سيد" and as itself).
     */
    private static function stripPrefix(string $word, bool $keepBare): string
    {
        foreach (self::PREFIXES as $prefix) {
            if (str_starts_with($word, $prefix) && mb_strlen($word) - mb_strlen($prefix) >= 3) {
                return $keepBare && $prefix !== 'ال' ? $word : mb_substr($word, mb_strlen($prefix));
            }
        }

        return $word;
    }

    private static function latinDigits(string $text): string
    {
        return strtr($text, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
    }

    private static function arabicDigit(string $digit): string
    {
        return ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'][(int) $digit];
    }
}
