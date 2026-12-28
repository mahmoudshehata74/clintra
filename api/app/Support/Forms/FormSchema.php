<?php

namespace App\Support\Forms;

/**
 * Specialty form definitions, schema version 2 (docs/design-phase-2-4.md,
 * P6), and the one validator every form's data goes through: the same rules
 * as web/src/domain/formSchema.ts, held to the same table of cases
 * (contract/form-schema-cases.json, tests/Unit/FormSchemaTest.php). A
 * problem is [kind, field, problem], kind 'definition' or 'data'; the sync
 * applier answers a data problem as `invalid_form_value`.
 */
final class FormSchema
{
    public const VERSION = 2;

    public const TYPES = ['text', 'textarea', 'number', 'scale', 'choice', 'multi', 'yesno', 'measures', 'heading', 'tooth_chart'];

    public const MAX_FIELDS = 30;

    public const MAX_LABEL = 80;

    private const MAX_UNIT = 20;

    private const MAX_SUGGESTIONS = 20;

    public const KEY_PATTERN = '/^[a-z][a-z0-9_]{0,39}$/';

    public const MAX_TEXT = 500;

    public const MAX_TEXTAREA = 4000;

    public const MAX_MEASURE_ROWS = 50;

    public const MAX_DATA_BYTES = 65536;

    public const FINDINGS = ['caries', 'filled', 'root_canal', 'crown', 'implant', 'to_extract', 'missing'];

    public const SURFACE_FINDINGS = ['caries', 'filled'];

    public const SURFACES = ['O', 'M', 'D', 'B', 'L'];

    /** @return list<string> FDI numbers: 32 permanent, 20 primary. */
    public static function teeth(): array
    {
        $teeth = [];
        foreach ([11, 21, 31, 41] as $first) {
            for ($i = 0; $i < 8; $i++) {
                $teeth[] = (string) ($first + $i);
            }
        }
        foreach ([51, 61, 71, 81] as $first) {
            for ($i = 0; $i < 5; $i++) {
                $teeth[] = (string) ($first + $i);
            }
        }

        return $teeth;
    }

    /** @return array{0: string, 1: ?string, 2: string}|null */
    public static function definitionProblem(mixed $schema, bool $system): ?array
    {
        if (! is_array($schema) || array_is_list($schema) || ($schema['version'] ?? null) !== self::VERSION
            || ! is_array($schema['fields'] ?? null) || ! array_is_list($schema['fields'])) {
            return ['definition', null, 'shape'];
        }
        $fields = $schema['fields'];
        if ($fields === [] || count($fields) > self::MAX_FIELDS) {
            return ['definition', null, 'field_count'];
        }
        $keys = [];
        foreach ($fields as $field) {
            if (! is_array($field) || array_is_list($field)) {
                return ['definition', null, 'shape'];
            }
            $key = $field['key'] ?? null;
            if (! is_string($key) || preg_match(self::KEY_PATTERN, $key) !== 1 || isset($keys[$key])) {
                return ['definition', is_string($key) ? $key : null, 'key'];
            }
            $keys[$key] = true;
            $label = $field['label'] ?? null;
            if (! is_string($label) || trim($label) === '' || mb_strlen($label) > self::MAX_LABEL) {
                return ['definition', $key, 'label'];
            }
            $type = $field['type'] ?? null;
            if (! in_array($type, self::TYPES, true)) {
                return ['definition', $key, 'type'];
            }
            if ($type === 'tooth_chart' && ! $system) {
                return ['definition', $key, 'tooth_chart_not_system'];
            }
            if (! self::validAttributes($field)) {
                return ['definition', $key, 'attributes'];
            }
            if ($type === 'choice' || $type === 'multi') {
                $options = $field['options'] ?? null;
                if (! is_array($options) || ! array_is_list($options) || count($options) < 2 || count($options) > 20
                    || count(array_unique($options, SORT_REGULAR)) !== count($options)) {
                    return ['definition', $key, 'options'];
                }
                foreach ($options as $option) {
                    if (! is_string($option) || trim($option) === '' || mb_strlen($option) > self::MAX_LABEL) {
                        return ['definition', $key, 'options'];
                    }
                }
            }
            if ($type === 'number' || $type === 'measures') {
                $min = $field['min'] ?? null;
                $max = $field['max'] ?? null;
                $step = $field['step'] ?? null;
                if (($min !== null && ! self::isNumber($min)) || ($max !== null && ! self::isNumber($max))
                    || ($min !== null && $max !== null && $min >= $max)
                    || (array_key_exists('step', $field) && (! self::isNumber($step) || $step <= 0))) {
                    return ['definition', $key, 'range'];
                }
            }
            if ($type === 'measures') {
                $rows = $field['rows'] ?? [];
                if (! is_array($rows) || ! array_is_list($rows) || count($rows) > self::MAX_MEASURE_ROWS) {
                    return ['definition', $key, 'rows'];
                }
                foreach ($rows as $row) {
                    if (! is_array($row) || ! is_string($row['label'] ?? null) || trim($row['label']) === ''
                        || mb_strlen($row['label']) > self::MAX_LABEL || (array_key_exists('side', $row) && ! is_bool($row['side']))) {
                        return ['definition', $key, 'rows'];
                    }
                }
            }
        }

        return null;
    }

    /**
     * The optional attributes the renderer reads, of their own type when present: `unit` text of at most 20
     * characters, `compare` and `lowerIsBetter` true or false, `suggestions` a list of at most 20 row labels.
     */
    private static function validAttributes(array $field): bool
    {
        if (array_key_exists('unit', $field) && (! is_string($field['unit']) || mb_strlen($field['unit']) > self::MAX_UNIT)) {
            return false;
        }
        foreach (['compare', 'lowerIsBetter'] as $flag) {
            if (array_key_exists($flag, $field) && ! is_bool($field[$flag])) {
                return false;
            }
        }
        if (! array_key_exists('suggestions', $field)) {
            return true;
        }
        $suggestions = $field['suggestions'];
        if (! is_array($suggestions) || ! array_is_list($suggestions) || count($suggestions) > self::MAX_SUGGESTIONS) {
            return false;
        }
        foreach ($suggestions as $suggestion) {
            if (! is_string($suggestion) || trim($suggestion) === '' || mb_strlen($suggestion) > self::MAX_LABEL) {
                return false;
            }
        }

        return true;
    }

    /** @return array{0: string, 1: ?string, 2: string}|null */
    public static function dataProblem(array $schema, mixed $data): ?array
    {
        if (! is_array($data) || ($data !== [] && array_is_list($data))) {
            return ['data', null, 'shape'];
        }
        if (strlen(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > self::MAX_DATA_BYTES) {
            return ['data', null, 'size'];
        }
        $fields = [];
        foreach ($schema['fields'] ?? [] as $field) {
            if (($field['type'] ?? null) !== 'heading') {
                $fields[$field['key']] = $field;
            }
        }
        foreach ($data as $key => $value) {
            $field = $fields[$key] ?? null;
            if ($field === null) {
                return ['data', (string) $key, 'unknown_key'];
            }
            $problem = self::valueProblem($field, $value);
            if ($problem !== null) {
                return ['data', (string) $key, $problem];
            }
        }

        return null;
    }

    private static function isNumber(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value);
    }

    private static function inRange(int|float $value, array $field): bool
    {
        return (! isset($field['min']) || $value >= $field['min']) && (! isset($field['max']) || $value <= $field['max']);
    }

    private static function valueProblem(array $field, mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return match ($field['type']) {
            'text' => is_string($value) && mb_strlen($value) <= self::MAX_TEXT ? null : 'text',
            'textarea' => is_string($value) && mb_strlen($value) <= self::MAX_TEXTAREA ? null : 'text',
            'number' => self::isNumber($value) && self::inRange($value, $field) && self::stepFits($value, $field) ? null : 'number',
            'scale' => is_int($value) && $value >= 0 && $value <= 10 ? null : 'scale',
            'choice' => is_string($value) && in_array($value, $field['options'] ?? [], true) ? null : 'choice',
            'multi' => self::validMulti($value, $field) ? null : 'multi',
            'yesno' => is_bool($value) ? null : 'yesno',
            'measures' => self::validMeasures($value, $field) ? null : 'measures',
            'tooth_chart' => self::validTeeth($value) ? null : 'tooth_chart',
            default => 'type',
        };
    }

    private static function stepFits(int|float $value, array $field): bool
    {
        if (! isset($field['step'])) {
            return true;
        }
        $units = ($value - ($field['min'] ?? 0)) / $field['step'];

        return abs($units - round($units)) < 1e-6;
    }

    private static function validMulti(mixed $value, array $field): bool
    {
        if (! is_array($value) || ! array_is_list($value) || count(array_unique($value, SORT_REGULAR)) !== count($value)) {
            return false;
        }
        foreach ($value as $option) {
            if (! is_string($option) || ! in_array($option, $field['options'] ?? [], true)) {
                return false;
            }
        }

        return true;
    }

    private static function validMeasures(mixed $value, array $field): bool
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) > self::MAX_MEASURE_ROWS) {
            return false;
        }
        foreach ($value as $row) {
            if (! is_array($row) || array_diff(array_keys($row), ['label', 'side', 'value']) !== []) {
                return false;
            }
            $label = $row['label'] ?? null;
            $side = $row['side'] ?? null;
            $measured = $row['value'] ?? null;
            if (! is_string($label) || trim($label) === '' || mb_strlen($label) > self::MAX_LABEL
                || ! in_array($side, [null, 'left', 'right'], true)
                || ($measured !== null && (! self::isNumber($measured) || ! self::inRange($measured, $field)))) {
                return false;
            }
        }

        return true;
    }

    private static function validTeeth(mixed $value): bool
    {
        // tooth number => its findings; an empty chart decodes as [].
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            return false;
        }
        $teeth = self::teeth();
        foreach ($value as $tooth => $findings) {
            if (! in_array((string) $tooth, $teeth, true) || ! is_array($findings) || ! array_is_list($findings)
                || count($findings) > count(self::FINDINGS)) {
                return false;
            }
            foreach ($findings as $entry) {
                if (! is_array($entry) || array_diff(array_keys($entry), ['finding', 'surfaces']) !== []
                    || ! in_array($entry['finding'] ?? null, self::FINDINGS, true)) {
                    return false;
                }
                if (! array_key_exists('surfaces', $entry)) {
                    continue;
                }
                $surfaces = $entry['surfaces'];
                if (! in_array($entry['finding'], self::SURFACE_FINDINGS, true) || ! is_array($surfaces) || ! array_is_list($surfaces)
                    || array_diff($surfaces, self::SURFACES) !== [] || count(array_unique($surfaces)) !== count($surfaces)) {
                    return false;
                }
            }
        }

        return true;
    }
}
