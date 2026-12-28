<?php

namespace App\Support\Reviews;

/**
 * Builds what a review sends the provider (AI.md, "Input"), pure: from the
 * visit's own rows, never from text the device sent. Unknown values are left
 * out, never guessed. Past visits are the last 5 completed ones the
 * practitioner may read; a specialty form goes in as `specialty: {label:
 * value}`. Every string then passes the scrubber, and the whole text is held
 * to 12,000 characters by dropping the oldest past visits first.
 */
final class ReviewInputBuilder
{
    public const TEXT_CAP = 12000;

    public const PAST_VISITS = 5;

    private const VITALS = ['systolic', 'diastolic', 'pulse', 'temperature', 'weight', 'height'];

    /**
     * @param  array{birth_year: ?int, gender: ?string}  $patient
     * @param  array{allergies?: list<string>, no_known_allergies?: bool, chronic_conditions?: list<string>, current_medications?: list<array{name: string, dose?: ?string}>}|null  $profile
     * @param  array<string, mixed>  $form  the visit's general form data
     * @param  array<string, string>  $specialty  label => value, already read as text
     * @param  list<array{visit_date: string, form: array<string, mixed>}>  $pastVisits  completed, newest first
     * @return array<string, mixed>
     */
    public function build(array $patient, ?array $profile, array $form, array $specialty, array $pastVisits, string $today, ReviewScrubber $scrubber): array
    {
        $input = [];
        if (is_int($patient['birth_year'] ?? null)) {
            $input['age'] = ((int) substr($today, 0, 4) - $patient['birth_year']).' سنة';
        }
        if (in_array($patient['gender'] ?? null, ['male', 'female'], true)) {
            $input['sex'] = $patient['gender'];
        }
        if (in_array($form['pregnancy'] ?? null, ['yes', 'no', 'unknown'], true)) {
            $input['pregnant'] = $form['pregnancy'];
        }
        foreach (['complaint', 'exam', 'investigations'] as $key) {
            $text = trim((string) ($form[$key] ?? ''));
            if ($text !== '') {
                $input[$key] = $text;
            }
        }
        $vitals = $this->vitals($form);
        if ($vitals !== []) {
            $input['vitals'] = $vitals;
        }
        if ($profile !== null) {
            $input['chronic'] = array_values($profile['chronic_conditions'] ?? []);
            $input['allergies'] = array_values($profile['allergies'] ?? []);
            $input['no_known_allergies'] = (bool) ($profile['no_known_allergies'] ?? false);
            $input['current_meds'] = array_map(
                fn (array $med) => array_filter(['name' => $med['name'] ?? '', 'dose' => $med['dose'] ?? null], fn ($value) => $value !== null && $value !== ''),
                $profile['current_medications'] ?? [],
            );
        }
        $input['past_visits'] = array_map(fn (array $visit) => $this->pastVisit($visit, $today), array_slice($pastVisits, 0, self::PAST_VISITS));
        if ($specialty !== []) {
            $input['specialty'] = $specialty;
        }
        $impression = trim((string) ($form['diagnosis'] ?? ''));
        if ($impression !== '') {
            $input['doctor_impression'] = $impression;
        }

        $input = $this->scrubbed($input, $scrubber);
        // The oldest past visits go first until the text fits.
        while (self::textLength($input) > self::TEXT_CAP && $input['past_visits'] !== []) {
            array_pop($input['past_visits']);
        }

        return $input;
    }

    /** Every string of an input, joined: what a dose in the answer may repeat (ReviewResultChecker). */
    public static function text(array $input): string
    {
        $strings = [];
        array_walk_recursive($input, function ($value) use (&$strings) {
            if (is_string($value)) {
                $strings[] = $value;
            }
        });

        return implode("\n", $strings);
    }

    private static function textLength(array $input): int
    {
        return mb_strlen(self::text($input));
    }

    /** @return array<string, int|float> */
    private function vitals(array $form): array
    {
        $vitals = [];
        foreach (self::VITALS as $key) {
            if (is_int($form[$key] ?? null) || is_float($form[$key] ?? null)) {
                $vitals[$key] = $form[$key];
            }
        }

        return $vitals;
    }

    /** @return array<string, mixed> */
    private function pastVisit(array $visit, string $today): array
    {
        $months = (int) floor((strtotime($today) - strtotime($visit['visit_date'])) / (30.44 * 86400));
        $row = ['months_ago' => max(0, $months)];
        foreach (['complaint', 'diagnosis'] as $key) {
            $text = trim((string) ($visit['form'][$key] ?? ''));
            if ($text !== '') {
                $row[$key] = $text;
            }
        }
        if (is_int($visit['form']['weight'] ?? null) || is_float($visit['form']['weight'] ?? null)) {
            $row['weight'] = $visit['form']['weight'];
        }

        return $row;
    }

    private function scrubbed(mixed $value, ReviewScrubber $scrubber): mixed
    {
        if (is_string($value)) {
            return $scrubber->scrub($value);
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                // Labels of a specialty form are the clinic's own words: scrubbed like the values.
                $out[is_string($key) ? $scrubber->scrub($key) : $key] = $this->scrubbed($item, $scrubber);
            }

            return $out;
        }

        return $value;
    }
}
