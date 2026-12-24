<?php

namespace App\Support\Migrations;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Changes a function by replacing text in its stored definition
 * (pg_get_functiondef) and re-creating it; CREATE OR REPLACE keeps its owner
 * and grants.
 *
 * Each anchor must be found exactly once. Every run of whitespace in an
 * anchor matches any run of whitespace (CR, LF, spaces, tabs) in the body,
 * so a body stored with other line endings or indentation still matches; a
 * body whose text really differs (an older version of the function) fails
 * with the function, the count and the anchor's first line.
 */
final class FunctionDefinitionPatch
{
    /** @param  array<string, string>  $changes  anchor => replacement */
    public static function run(string $signature, array $changes): void
    {
        $definition = DB::selectOne('SELECT pg_get_functiondef(?::regprocedure) AS body', [$signature])->body;
        DB::unprepared(self::apply($signature, $definition, $changes));
    }

    /** @param  array<string, string>  $changes  anchor => replacement */
    public static function apply(string $signature, string $definition, array $changes): string
    {
        foreach ($changes as $before => $after) {
            // An empty anchor would match between any two characters (or, with
            // edge whitespace, between two spaces) and insert text anywhere.
            if (trim((string) $before) === '') {
                throw new RuntimeException("{$signature}: an anchor must contain text, not only whitespace.");
            }
            // Whitespace at an anchor's edges only says the text stands on
            // its own; the body keeps its own whitespace there.
            $leading = preg_match('/^\s/', $before) === 1;
            $trailing = preg_match('/\s$/', $before) === 1;
            if ($leading) {
                $after = ltrim($after);
            }
            if ($trailing) {
                $after = rtrim($after);
            }
            $pattern = '/'.($leading ? '(?<=\s)' : '').self::pattern(trim($before)).($trailing ? '(?=\s)' : '').'/';
            $count = preg_match_all($pattern, $definition);
            if ($count !== 1) {
                $firstLine = trim(strtok(str_replace("\r", '', trim($before)), "\n"));
                throw new RuntimeException("{$signature}: expected text found {$count} times, not once: \"{$firstLine}\". "
                    .'The stored body differs from the one this migration was written against; compare pg_get_functiondef with the migration that last defined it.');
            }
            $definition = preg_replace_callback($pattern, fn () => $after, $definition);
        }

        return $definition;
    }

    private static function pattern(string $anchor): string
    {
        $parts = preg_split('/(\s+)/', $anchor, -1, PREG_SPLIT_DELIM_CAPTURE);
        $regex = '';
        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            $regex .= preg_match('/^\s+$/', $part) ? '\s+' : preg_quote($part, '/');
        }

        return $regex;
    }
}
