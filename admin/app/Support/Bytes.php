<?php

namespace App\Support;

/** A byte count as the panel words it: "1.5 GB", "320 MB", "12 KB". */
final class Bytes
{
    public static function words(int $bytes): string
    {
        foreach (['GB' => 1024 ** 3, 'MB' => 1024 ** 2, 'KB' => 1024] as $unit => $size) {
            if ($bytes >= $size) {
                return rtrim(rtrim(number_format($bytes / $size, 1, '.', ''), '0'), '.').' '.$unit;
            }
        }

        return $bytes.' B';
    }
}
