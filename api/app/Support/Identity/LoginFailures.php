<?php

namespace App\Support\Identity;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Wrong passwords per organization, sign-ins and step-ups together: counted
 * for a day and reported once past the threshold, never refused on. Refusing
 * on them let one device lock a whole clinic out for a day; the per-person
 * and per-device limits (auth_login_begin) are what stop guessing.
 */
final class LoginFailures
{
    private const REPORTED_AFTER = 100;

    private const DECAY_SECONDS = 86400;

    /** Counts one failure against the calling organization; the warning carries its id only. */
    public static function count(): void
    {
        $orgId = DB::selectOne('select current_org() as org_id')->org_id;
        if ($orgId !== null && RateLimiter::hit('login:org-failures:'.$orgId, self::DECAY_SECONDS) === self::REPORTED_AFTER + 1) {
            Log::warning('login_org_failures', ['org_id' => $orgId]);
        }
    }
}
