<?php

namespace App\Support;

use chillerlan\QRCode\Output\QRMarkupSVG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

final class Enrolment
{
    /** 32 random bytes, base64url: the one-time enrolment link carries it after '#'. */
    public static function token(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /** Only this hash reaches the database. Any typed text hashes, so a malformed token is an unknown one. */
    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** The token sits in the fragment, so neither access logs nor the request line ever carry it. */
    public static function link(string $token): string
    {
        return route('panel.enrol').'#'.$token;
    }

    public static function base32(string $bytes): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $buffer = 0;
        $bits = 0;
        $result = '';
        foreach (unpack('C*', $bytes) as $byte) {
            $buffer = ($buffer << 8) | $byte;
            $bits += 8;
            while ($bits >= 5) {
                $bits -= 5;
                $result .= $alphabet[($buffer >> $bits) & 31];
            }
            $buffer &= (1 << $bits) - 1;
        }
        if ($bits > 0) {
            $result .= $alphabet[($buffer << (5 - $bits)) & 31];
        }

        return $result;
    }

    public static function otpauth(string $email, string $base32): string
    {
        return 'otpauth://totp/'.rawurlencode('Clintra:'.$email).'?secret='.$base32
            .'&issuer=Clintra&algorithm=SHA1&digits=6&period=30';
    }

    /** An SVG data URI: no external request, and img-src data: is allowed by the panel's CSP. */
    public static function qrDataUri(string $uri): string
    {
        return (new QRCode(new QROptions([
            'outputInterface' => QRMarkupSVG::class, 'outputBase64' => true, 'addQuietzone' => true,
        ])))->render($uri);
    }
}
