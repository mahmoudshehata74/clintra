<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * The patient's page behind a message's confirmation link (SPEC, P9 A;
 * screen 31): `GET /r/{token}` shows the clinic, the branch and its phone,
 * the day and the time, and "هاجي" / "عايز أأجّل"; `POST /r/{token}` records
 * the answer through link_respond(). Never the patient's name, the doctor's
 * specialty, the service or a reason. Opening the page changes nothing (link
 * previews fetch it). A gone link — unknown, expired, a visit passed,
 * cancelled or moved — reads "اللينك ده خلص" with the clinic's phone when
 * known. No script, no cookie, a strict CSP, `noindex` and `no-referrer`.
 * Only the token's sha256 reaches the database, and nothing here logs.
 */
class LinkPageController extends Controller
{
    /** 128 bits as unpadded base64url (the device's web/src/domain/visitLink.ts). */
    public const TOKEN_PATTERN = '/^[A-Za-z0-9_-]{22}$/';

    private const STYLE = ':root{--paper:#eff3f1;--card:#fff;--ink:#0b211d;--ink2:#14332c;--text:#0b211d;--muted:#55665f;--rule:#d9e0dd;'
        .'--green:#1d5b4a;--on-dark:#f2f7f5;--dim:#87a29a}'
        .'@media (prefers-color-scheme:dark){:root{--paper:#081311;--card:#0f1d1a;--ink:#040e0c;--ink2:#0f2722;--text:#e7efec;'
        .'--muted:#9aada7;--rule:#22332e;--green:#2e9c7c;--on-dark:#eaf3f0;--dim:#7a948d}}'
        .'*{box-sizing:border-box}body{margin:0;min-height:100vh;padding:24px 16px;background:var(--paper);color:var(--text);'
        .'font-family:system-ui,"Segoe UI",Tahoma,sans-serif;line-height:1.6}'
        .'.phone{max-width:340px;margin:0 auto;border:1px solid var(--rule);border-radius:26px;background:var(--card);overflow:hidden}'
        .'.top{padding:24px 22px 18px;background:linear-gradient(135deg,var(--ink) 0%,var(--ink2) 100%);color:var(--on-dark);text-align:center}'
        .'.c{font-size:17px;font-weight:700}.s{font-size:13px;color:var(--dim);margin-top:2px}'
        .'.bd{padding:20px 22px 24px;text-align:center}.cap{margin:0;font-size:12px;font-weight:700;color:var(--muted)}'
        .'.when{margin:4px 0 6px;font-size:20px;font-weight:700;line-height:1.5}.was{margin:12px 0 0;font-size:13px;color:var(--muted)}'
        .'form{margin:0}.big{display:block;width:100%;appearance:none;font:inherit;font-size:15px;font-weight:700;border-radius:12px;'
        .'padding:13px;margin-top:10px;cursor:pointer;border:1.5px solid var(--green);background:var(--green);color:#fff}'
        .'.big.o{background:var(--card);color:var(--green)}';

    private const WEEKDAYS = ['الأحد', 'الاثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];

    private const MONTHS = ['يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'];

    public function show(string $token): Response
    {
        return $this->page($this->call('link_page', [$this->hashOf($token)]));
    }

    public function respond(Request $request, string $token): Response
    {
        $answer = $request->input('response');
        $page = $this->call('link_respond', [$this->hashOf($token), is_string($answer) ? $answer : null]);

        // Answered with the page as it is now: a reload shows the same, and no second post is needed.
        return $this->page($page, ($page['invalid'] ?? false) ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    /** A malformed token is hashed like any other and finds nothing: the page cannot tell them apart. */
    private function hashOf(string $token): ?string
    {
        return preg_match(self::TOKEN_PATTERN, $token) === 1 ? hash('sha256', $token) : null;
    }

    private function call(string $function, array $arguments): array
    {
        $casts = implode(', ', array_fill(0, count($arguments), '?::text'));

        return json_decode((string) DB::selectOne("SELECT {$function}({$casts}) AS page", $arguments)->page, true) ?? ['state' => 'gone'];
    }

    private function page(array $page, int $status = Response::HTTP_OK): Response
    {
        $at = isset($page['scheduled_at']) ? Carbon::parse($page['scheduled_at'])->setTimezone('Africa/Cairo') : null;
        $day = isset($page['visit_date']) ? $this->day($page['visit_date']) : '';
        $time = $at === null ? null : $at->format('g:i').' '.($at->hour < 12 ? 'ص' : 'م');
        $html = view('link', [
            'page' => $page + ['response' => null],
            'style' => self::STYLE,
            'day' => $day,
            'time' => $time,
            'when' => $time === null ? $day : "{$day}، {$time}",
            'phone' => self::phone($page['clinic_phone'] ?? null),
        ])->render();

        return response($html, $status, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Content-Security-Policy' => "default-src 'none'; style-src 'sha256-".base64_encode(hash('sha256', self::STYLE, true))."'; "
                ."form-action 'self'; base-uri 'none'; frame-ancestors 'none'",
            'X-Robots-Tag' => 'noindex, nofollow',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** "الاثنين 28 ديسمبر", the app's own way of naming a clinic day (web/src/domain/displayDate.ts). */
    private function day(string $date): string
    {
        $day = Carbon::parse($date, 'Africa/Cairo');

        return self::WEEKDAYS[$day->dayOfWeek].' '.$day->day.' '.self::MONTHS[$day->month - 1];
    }

    /** A clinic phone as it is read aloud: a mobile "0100 555 0143", Cairo "02 2123 4567", anything else as stored. */
    public static function phone(?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }
        $local = preg_replace('/^\+20/', '0', preg_replace('/[\s-]+/', '', $phone));
        if (preg_match('/^(01\d)(\d)(\d{3})(\d{4})$/', $local, $m) === 1) {
            return "{$m[1]}{$m[2]} {$m[3]} {$m[4]}";
        }
        if (preg_match('/^(02)(\d{4})(\d{4})$/', $local, $m) === 1) {
            return "{$m[1]} {$m[2]} {$m[3]}";
        }

        return $phone;
    }
}
