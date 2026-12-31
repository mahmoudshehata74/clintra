<?php

namespace App\Http\Controllers;

use App\Support\CairoText;
use App\Support\Turn\TurnPage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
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
 *
 * On the visit's day, with the branch's turn on (TURN.md, part 2; screen 33),
 * the same link follows the turn: how many are ahead and about when, "أنا في
 * الطريق" (on_way), "عايز أأجّل" / "مش هلحق" (postpone), reloading itself by
 * a meta refresh. Throttled per token (20 a minute) for every link and, for
 * links that are unknown, also per address (30 a minute): one carrier address
 * often stands for a whole neighbourhood's phones.
 */
class LinkPageController extends Controller
{
    /** 128 bits as unpadded base64url (the device's web/src/domain/visitLink.ts). */
    public const TOKEN_PATTERN = '/^[A-Za-z0-9_-]{22}$/';

    private const STYLE = ':root{--paper:#eff3f1;--card:#fff;--ink:#0b211d;--ink2:#14332c;--text:#0b211d;--muted:#55665f;--rule:#d9e0dd;'
        .'--green:#1d5b4a;--on-dark:#f2f7f5;--dim:#87a29a;--copper:#8e6222}'
        .'@media (prefers-color-scheme:dark){:root{--paper:#081311;--card:#0f1d1a;--ink:#040e0c;--ink2:#0f2722;--text:#e7efec;'
        .'--muted:#9aada7;--rule:#22332e;--green:#2e9c7c;--on-dark:#eaf3f0;--dim:#7a948d;--copper:#c79247}}'
        .'*{box-sizing:border-box}body{margin:0;min-height:100vh;padding:24px 16px;background:var(--paper);color:var(--text);'
        .'font-family:system-ui,"Segoe UI",Tahoma,sans-serif;line-height:1.6}'
        .'.phone{max-width:340px;margin:0 auto;border:1px solid var(--rule);border-radius:26px;background:var(--card);overflow:hidden}'
        .'.top{padding:24px 22px 18px;background:linear-gradient(135deg,var(--ink) 0%,var(--ink2) 100%);color:var(--on-dark);text-align:center}'
        .'.c{font-size:17px;font-weight:700}.s{font-size:13px;color:var(--dim);margin-top:2px}'
        .'.bd{padding:20px 22px 24px;text-align:center}.cap{margin:0;font-size:12px;font-weight:700;color:var(--muted)}'
        .'.when{margin:4px 0 6px;font-size:20px;font-weight:700;line-height:1.5}.was{margin:12px 0 0;font-size:13px;color:var(--muted)}'
        .'form{margin:0}.big{display:block;width:100%;appearance:none;font:inherit;font-size:15px;font-weight:700;border-radius:12px;'
        .'padding:13px;margin-top:10px;cursor:pointer;border:1.5px solid var(--green);background:var(--green);color:#fff}'
        .'.big.o{background:var(--card);color:var(--green)}'
        // Screen 33: the live turn.
        .'.ahead{display:flex;flex-direction:column;align-items:center;line-height:1.1}.ahead span{font-size:14px;font-weight:700;color:var(--muted)}'
        .'.ahead b{font-size:76px;font-weight:700;letter-spacing:-.02em;color:var(--green)}.ahead.near b,.big2.near{color:var(--copper)}'
        .'.big2{font-size:27px;font-weight:700;line-height:1.4;margin:14px 0 10px}.big2.go{color:var(--green)}'
        .'.line{display:flex;justify-content:center;align-items:flex-end;gap:7px;margin:12px 0 14px}'
        .'.line i{width:13px;height:13px;border-radius:50%;background:var(--rule)}.line i:first-child:not(.me){background:var(--green)}'
        .'.line i.me{width:22px;height:22px;background:var(--card);border:5px solid var(--copper)}'
        .'.eta{font-size:16px;font-weight:700;margin:0}.fresh{margin:14px 0 0;padding-top:10px;border-top:1px dashed var(--rule);font-size:11.5px;color:var(--muted)}'
        .'.fresh a{color:var(--green);font-weight:700;margin-inline-start:6px}.num{font-variant-numeric:tabular-nums}bdi{white-space:nowrap}';

    /** Per token, for every link: one link cannot be hammered from many addresses. */
    public const TOKEN_LIMIT = 20;

    /** Per address, for unknown links only: a guessing address is stopped, a crowded one is not. */
    public const UNKNOWN_ADDRESS_LIMIT = 30;

    public function show(Request $request, string $token): Response
    {
        return $this->throttled($request, $token) ?? $this->answer($request, $this->call('link_page', [$this->hashOf($token)]));
    }

    public function respond(Request $request, string $token): Response
    {
        if ($refused = $this->throttled($request, $token)) {
            return $refused;
        }
        $answer = $request->input('response');
        $page = $this->call('link_respond', [$this->hashOf($token), is_string($answer) ? $answer : null]);

        // Answered with the page as it is now: a reload shows the same, and no second post is needed.
        return $this->answer($request, $page, ($page['invalid'] ?? false) ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
    }

    /** The per-token limit, before the database is asked. */
    private function throttled(Request $request, string $token): ?Response
    {
        $key = 'link-token:'.hash('sha256', $token);
        if (RateLimiter::tooManyAttempts($key, self::TOKEN_LIMIT)) {
            return response('', Response::HTTP_TOO_MANY_REQUESTS, ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, 60);
        // The per-address limit is applied after the lookup, to unknown links only (answer()): known links from a
        // crowded address keep working, and the lookup is one indexed read.
        $request->attributes->set('link_address_key', 'link-address:'.$request->ip());

        return null;
    }

    /** The per-address limit, for an unknown link only (no clinic found behind it). */
    private function answer(Request $request, array $page, int $status = Response::HTTP_OK): Response
    {
        if (($page['clinic_name'] ?? null) === null) {
            $key = (string) $request->attributes->get('link_address_key');
            if (RateLimiter::tooManyAttempts($key, self::UNKNOWN_ADDRESS_LIMIT)) {
                return response('', Response::HTTP_TOO_MANY_REQUESTS, ['Retry-After' => (string) RateLimiter::availableIn($key)]);
            }
            RateLimiter::hit($key, 60);
        }

        return $this->page($page, $status);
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
        // After midnight: the real date and which night (CairoText::visitDayAndTime), so nobody comes a day late.
        [$day, $time] = isset($page['visit_date']) ? CairoText::visitDayAndTime($page['visit_date'], $page['scheduled_at'] ?? null)
            : ['', CairoText::time($page['scheduled_at'] ?? null)];
        $phone = self::phone($page['clinic_phone'] ?? null);
        // The visit's day with the branch's turn on; a postponing patient keeps the answer's own page.
        $turn = $page['state'] === 'ok' && is_array($page['turn'] ?? null) && ($page['response'] ?? null) !== 'postpone'
            ? TurnPage::view($page['turn'], $page['response'] ?? null, $phone, (string) ($page['clinic_name'] ?? ''), now()->toIso8601String())
            : null;
        $html = view('link', [
            'page' => $page + ['response' => null],
            'turn' => $turn,
            'style' => self::STYLE,
            'day' => $day,
            'time' => $time,
            'when' => $time === null ? $day : "{$day}، {$time}",
            'phone' => $phone,
            // The page's own address: the meta refresh and "حدّث" reload it with a GET, also after a POST.
            'self' => request()->getPathInfo(),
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
