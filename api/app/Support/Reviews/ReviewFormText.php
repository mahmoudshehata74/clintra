<?php

namespace App\Support\Reviews;

/**
 * A specialty form's values as `label => text` for a review's input (AI.md,
 * "Input": `specialty: {label: value}`), pure: fields in the schema's
 * order, headings and empty values left out, never a value the schema does
 * not describe.
 */
final class ReviewFormText
{
    private const FINDINGS = [
        'caries' => 'تسوس', 'filled' => 'حشو', 'root_canal' => 'علاج عصب', 'crown' => 'تركيبة',
        'implant' => 'زرعة', 'to_extract' => 'للخلع', 'missing' => 'مش موجودة',
    ];

    /**
     * @param  array<string, mixed>  $schema  a form definition's schema (FormSchema, version 2)
     * @param  array<string, mixed>  $data  the visit's values for it
     * @return array<string, string>
     */
    public static function lines(array $schema, array $data): array
    {
        $lines = [];
        foreach ($schema['fields'] ?? [] as $field) {
            $type = $field['type'] ?? null;
            $key = $field['key'] ?? null;
            if ($type === 'heading' || ! is_string($key) || ! array_key_exists($key, $data)) {
                continue;
            }
            $text = self::text($field, $data[$key]);
            if ($text !== null && $text !== '') {
                $lines[(string) $field['label']] = $text;
            }
        }

        return $lines;
    }

    private static function text(array $field, mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $unit = is_string($field['unit'] ?? null) && $field['unit'] !== '' ? ' '.$field['unit'] : '';

        return match ($field['type']) {
            'text', 'textarea', 'choice' => is_string($value) ? trim($value) : null,
            'number' => is_int($value) || is_float($value) ? self::number($value).$unit : null,
            'scale' => is_int($value) ? $value.' من 10' : null,
            'multi' => is_array($value) ? implode('، ', array_filter($value, 'is_string')) : null,
            'yesno' => is_bool($value) ? ($value ? 'أيوه' : 'لأ') : null,
            'measures' => is_array($value) ? self::measures($value, $unit) : null,
            'tooth_chart' => is_array($value) ? self::teeth($value) : null,
            default => null,
        };
    }

    private static function number(int|float $value): string
    {
        return is_int($value) ? (string) $value : rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    private static function measures(array $rows, string $unit): string
    {
        $parts = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_string($row['label'] ?? null) || ! (is_int($row['value'] ?? null) || is_float($row['value'] ?? null))) {
                continue;
            }
            $side = match ($row['side'] ?? null) {
                'right' => ' يمين', 'left' => ' شمال', default => '',
            };
            $parts[] = $row['label'].$side.': '.self::number($row['value']).$unit;
        }

        return implode('، ', $parts);
    }

    private static function teeth(array $chart): string
    {
        $parts = [];
        foreach ($chart as $tooth => $findings) {
            $names = [];
            foreach (is_array($findings) ? $findings : [] as $entry) {
                $name = self::FINDINGS[$entry['finding'] ?? ''] ?? null;
                if ($name !== null) {
                    $names[] = $name.(isset($entry['surfaces']) && is_array($entry['surfaces']) && $entry['surfaces'] !== [] ? ' ('.implode('', $entry['surfaces']).')' : '');
                }
            }
            if ($names !== []) {
                $parts[] = $tooth.': '.implode(' و', $names);
            }
        }

        return implode('، ', $parts);
    }
}
