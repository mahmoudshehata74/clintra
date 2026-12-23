<?php

use Tests\Support\PlatformAdminHarness;

uses(PlatformAdminHarness::class);
afterEach(fn () => $this->endPlatformFixtures());

function n8Call(string $name, array $args): array
{
    $signatures = [
        'admin_create_admin' => 'uuid,text,jsonb,uuid', 'admin_approve_admin' => 'uuid,text,uuid,text,uuid',
        'admin_admin_list' => 'uuid', 'admin_enrolment_begin' => 'jsonb', 'admin_enrolment_complete' => 'jsonb',
    ];
    $args = array_map(fn ($value) => is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR) : $value, $args);
    $casts = implode(',', array_map(fn ($type) => '?::'.$type, explode(',', $signatures[$name])));

    return json_decode(test()->panel()->selectOne('SELECT platform.'.$name.'('.$casts.') AS result', $args)->result, true, flags: JSON_THROW_ON_ERROR);
}

/** Leaves $admins as the only active admins; restored after the test. */
function n8Only(array ...$admins): void
{
    $ids = array_column($admins, 'id');
    $others = test()->asOwner()->table('platform.admin_users')->where('is_active', true)->whereNotIn('id', $ids)->pluck('id')->all();
    test()->asOwner()->table('platform.admin_users')->whereIn('id', $others)->update(['is_active' => false]);
    test()->cleanupFirst(fn () => test()->asOwner()->table('platform.admin_users')->whereIn('id', $others)->update(['is_active' => true]));
}

function n8Otp(array $admin): string
{
    // Each step-up consumes its TOTP step; a test step-ups the same admin several times.
    test()->asOwner()->table('platform.admin_users')->where('id', $admin['id'])->update(['last_totp_step' => null]);

    return test()->platformOtp($admin['secret']);
}

function n8Email(): string
{
    return 'n8-'.test()->platformId().'@example.invalid';
}

function n8Token(): array
{
    $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

    return [$token, hash('sha256', $token)];
}

function n8Create(array $admin, string $session, string $email, ?string $hash, ?string $otp = null, ?string $log = null): array
{
    $payload = ['request_id' => test()->platformId(), 'email' => $email, 'name' => 'مسؤول جديد'];
    if ($hash !== null) $payload['token_hash'] = $hash;

    return n8Call('admin_create_admin', [$session, $otp ?? n8Otp($admin), $payload, $log ?? test()->platformId()]);
}

function n8Created(string $email): object
{
    $row = test()->asOwner()->table('platform.admin_users')->where('email', $email)->sole();
    test()->trackPlatformAdmin($row->id);

    return $row;
}

function n8Log(string $id): object
{
    return test()->asOwner()->table('platform.admin_log')->where('id', $id)->sole();
}

function n8Begin(string $hash, ?string $ip = null): array
{
    return n8Call('admin_enrolment_begin', [['token_hash' => $hash, 'ip' => $ip ?? test()->platformIp(), 'user_agent' => 'N8 tests', 'log_id' => test()->platformId()]]);
}

function n8Complete(string $hash, string $otp, string $password = 'Chosen-admin-password-1', ?string $ip = null, ?string $log = null): array
{
    return n8Call('admin_enrolment_complete', [['token_hash' => $hash, 'password' => $password, 'otp' => $otp,
        'ip' => $ip ?? test()->platformIp(), 'user_agent' => 'N8 tests', 'log_id' => $log ?? test()->platformId()]]);
}

test('a single admin creates a pending admin with a one-time link and the creation is logged once', function () {
    $admin = $this->platformAdmin();
    n8Only($admin);
    $session = $this->platformSession($admin, ['ip' => '192.0.2.87', 'user_agent' => 'N8 create']);
    [$token, $hash] = n8Token();
    $email = n8Email();
    $log = $this->platformId();
    $before = $this->asOwner()->table('platform.admin_log')->count();
    $result = n8Create($admin, $session, strtoupper($email), $hash, log: $log);
    $created = n8Created($email);
    expect($result)->toBe(['ok' => true, 'pending' => false, 'admin_user_id' => $created->id]);
    expect($created->password_hash)->toBeNull()->and($created->totp_secret)->toBeNull()->and($created->totp_secret_enc)->toBeNull()
        ->and($created->created_via)->toBe('panel')->and($created->created_by)->toBe($admin['id'])->and($created->approved_by)->toBeNull()
        ->and($created->must_change_password)->toBeFalse()->and($created->is_active)->toBeTrue();
    $link = $this->asOwner()->table('platform.admin_enrolments')->where('admin_user_id', $created->id)->sole();
    expect($link->token_hash)->toBe($hash)->and($link->used_at)->toBeNull()->and($link->totp_secret_enc)->toBeNull();
    $hours = $this->asOwner()->selectOne('SELECT extract(epoch FROM expires_at-created_at)/3600 AS h FROM platform.admin_enrolments WHERE id=?', [$link->id])->h;
    expect(round((float) $hours, 2))->toBe(24.0);
    expect($this->asOwner()->table('platform.admin_log')->count())->toBe($before + 1);
    $row = n8Log($log);
    expect($row->action)->toBe('admin.create')->and($row->succeeded)->toBeTrue()->and($row->admin_user_id)->toBe($admin['id'])
        ->and($row->target_id)->toBe($created->id)->and($row->ip)->toBe('192.0.2.87');
    $detail = json_decode($row->detail, true);
    expect($detail['email'])->toBe($email)->and($detail['single_admin'])->toBeTrue();
    expect($row->detail)->not->toContain($token)->not->toContain($hash);
    // A pending admin cannot sign in and does not count as an active admin.
    expect((int) $this->asOwner()->selectOne('SELECT platform.admin_active_count() AS n')->n)->toBe(1);
    $login = $this->platformCall('admin_login', $this->platformLoginPayload(['email' => $email, 'password' => '', 'secret' => '12345678901234567890']));
    expect($login)->toBe(['ok' => false, 'reason' => 'bad_credentials']);
});

test('creation needs a fresh step-up and step-up failures share the 5 in 15 minutes budget', function () {
    $admin = $this->platformAdmin();
    n8Only($admin);
    $session = $this->platformSession($admin);
    [, $hash] = n8Token();
    $email = n8Email();
    $log = $this->platformId();
    $wrong = sprintf('%06d', (intval(n8Otp($admin)) + 1) % 1000000);
    expect(n8Create($admin, $session, $email, $hash, $wrong, $log))->toBe(['ok' => false, 'reason' => 'step_up_failed']);
    expect(n8Log($log)->reason)->toBe('step_up_failed')->and(n8Log($log)->action)->toBe('admin.create');
    expect($this->asOwner()->table('platform.admin_users')->where('email', $email)->exists())->toBeFalse();
    foreach (range(1, 3) as $ignored) {
        n8Create($admin, $session, $email, $hash, $wrong);
    }
    $last = n8Create($admin, $session, $email, $hash, $wrong);
    expect($last)->toBe(['ok' => false, 'reason' => 'step_up_failed', 'all_sessions_ended' => true]);
    expect($this->asOwner()->table('platform.admin_sessions')->where('id', $session)->value('ended_at'))->not->toBeNull();
    expect($this->asOwner()->table('platform.admin_users')->where('email', $email)->exists())->toBeFalse();
});

test('creation refusals return after exactly one log row and create nothing', function (string $case, string $reason) {
    $admin = $this->platformAdmin();
    $other = $this->platformAdmin();
    $case === 'hash_with_two_admins' ? n8Only($admin, $other) : n8Only($admin);
    $session = $this->platformSession($admin);
    [, $hash] = n8Token();
    $email = n8Email();
    $payload = ['request_id' => $this->platformId(), 'email' => $email, 'name' => 'مسؤول جديد', 'token_hash' => $hash];
    match ($case) {
        'no_hash_single' => $payload = array_diff_key($payload, ['token_hash' => true]),
        'bad_email' => $payload['email'] = 'not-an-email',
        'long_name' => $payload['name'] = str_repeat('ن', 121),
        'extra_key' => $payload['password'] = 'chosen-by-creator',
        'existing_email' => $payload['email'] = $other['email'],
        'reused_hash' => (function () use ($admin, $session, $hash) {
            n8Create($admin, $session, n8Email(), $hash);
        })(),
        default => null,
    };
    if ($case === 'reused_hash') {
        $this->trackPlatformAdmin($this->asOwner()->table('platform.admin_enrolments')->where('token_hash', $hash)->value('admin_user_id'));
    }
    $before = $this->asOwner()->table('platform.admin_log')->count();
    $users = $this->asOwner()->table('platform.admin_users')->count();
    $log = $this->platformId();
    $result = n8Call('admin_create_admin', [$session, n8Otp($admin), $payload, $log]);
    expect($result)->toBe(['ok' => false, 'reason' => $reason]);
    expect($this->asOwner()->table('platform.admin_log')->count())->toBe($before + 1);
    expect(n8Log($log)->reason)->toBe($reason)->and(n8Log($log)->succeeded)->toBeFalse();
    expect($this->asOwner()->table('platform.admin_users')->count())->toBe($users);
})->with([
    ['no_hash_single', 'invalid_payload'], ['hash_with_two_admins', 'invalid_payload'], ['bad_email', 'invalid_payload'],
    ['long_name', 'invalid_payload'], ['extra_key', 'invalid_payload'], ['existing_email', 'email_taken'],
    ['reused_hash', 'invalid_payload'],
]);

test('a replayed request is unchanged and an invalid session is logged without an actor', function () {
    $admin = $this->platformAdmin();
    n8Only($admin);
    $session = $this->platformSession($admin);
    [, $hash] = n8Token();
    $payload = ['request_id' => $this->platformId(), 'email' => n8Email(), 'name' => 'مسؤول'];
    expect(n8Call('admin_create_admin', [$session, n8Otp($admin), $payload + ['token_hash' => $hash], $this->platformId()])['ok'])->toBeTrue();
    n8Created($payload['email']);
    [, $again] = n8Token();
    expect(n8Call('admin_create_admin', [$session, n8Otp($admin), $payload + ['token_hash' => $again], $this->platformId()]))
        ->toBe(['ok' => false, 'reason' => 'unchanged']);
    $log = $this->platformId();
    expect(n8Call('admin_create_admin', [$this->platformId(), '000000', $payload, $log]))->toBe(['ok' => false, 'reason' => 'session_invalid']);
    expect(n8Log($log)->admin_user_id)->toBeNull()->and(n8Log($log)->action)->toBe('admin.create');
});

test('with two admins creation waits for a second admin who approves with the link hash', function () {
    $requester = $this->platformAdmin();
    $approver = $this->platformAdmin();
    n8Only($requester, $approver);
    $requestSession = $this->platformSession($requester);
    $approveSession = $this->platformSession($approver, ['ip' => '192.0.2.88']);
    $email = n8Email();
    $pending = n8Create($requester, $requestSession, $email, null);
    expect($pending['ok'])->toBeTrue()->and($pending['pending'])->toBeTrue();
    expect($this->asOwner()->table('platform.admin_users')->where('email', $email)->exists())->toBeFalse();
    $request = $pending['request_id'];
    // The requester cannot approve; nor can a second request for the same email be opened.
    [, $hash] = n8Token();
    $log = $this->platformId();
    expect(n8Call('admin_approve_admin', [$requestSession, n8Otp($requester), $request, $hash, $log]))->toBe(['ok' => false, 'reason' => 'same_admin']);
    expect(n8Log($log)->action)->toBe('admin.create_approve');
    expect(n8Create($requester, $requestSession, $email, null))->toBe(['ok' => false, 'reason' => 'email_taken']);
    $list = n8Call('admin_admin_list', [$approveSession]);
    $row = collect($list['requests'])->firstWhere('id', $request);
    expect($row['can_approve'])->toBeTrue()->and($row['email'])->toBe($email);
    expect(collect(n8Call('admin_admin_list', [$requestSession])['requests'])->firstWhere('id', $request)['can_approve'])->toBeFalse();
    $log = $this->platformId();
    $approved = n8Call('admin_approve_admin', [$approveSession, n8Otp($approver), $request, $hash, $log]);
    $created = n8Created($email);
    expect($approved)->toEqual(['ok' => true, 'admin_user_id' => $created->id, 'email' => $email]);
    expect($created->created_by)->toBe($requester['id'])->and($created->approved_by)->toBe($approver['id']);
    expect(n8Log($log)->succeeded)->toBeTrue()->and(n8Log($log)->target_id)->toBe($created->id)->and(n8Log($log)->ip)->toBe('192.0.2.88');
    expect($this->asOwner()->table('platform.admin_enrolments')->where('admin_user_id', $created->id)->value('token_hash'))->toBe($hash);
    [, $second] = n8Token();
    expect(n8Call('admin_approve_admin', [$approveSession, n8Otp($approver), $request, $second, $this->platformId()]))->toBe(['ok' => false, 'reason' => 'unchanged']);
    expect(n8Call('admin_approve_admin', [$approveSession, n8Otp($approver), $this->platformId(), $second, $this->platformId()]))->toBe(['ok' => false, 'reason' => 'not_found']);
    $recent = collect(n8Call('admin_admin_list', [$approveSession])['recent'])->firstWhere('id', $created->id);
    expect($recent['created_by_name'])->toBe('Test admin')->and($recent['approved_by_name'])->toBe('Test admin')->and($recent['created_via'])->toBe('panel');
});

test('an expired request and a single remaining admin are refused at approval', function () {
    $requester = $this->platformAdmin();
    $approver = $this->platformAdmin();
    n8Only($requester, $approver);
    $approveSession = $this->platformSession($approver);
    $first = n8Create($requester, $this->platformSession($requester), n8Email(), null);
    $this->asOwner()->table('platform.admin_create_requests')->where('id', $first['request_id'])->update(['expires_at' => now()->subSecond()->toIso8601String()]);
    [, $hash] = n8Token();
    expect(n8Call('admin_approve_admin', [$approveSession, n8Otp($approver), $first['request_id'], $hash, $this->platformId()]))->toBe(['ok' => false, 'reason' => 'expired']);
    $second = n8Create($requester, $this->platformSession($requester), n8Email(), null);
    $this->asOwner()->table('platform.admin_users')->where('id', $requester['id'])->update(['is_active' => false]);
    expect(n8Call('admin_approve_admin', [$approveSession, n8Otp($approver), $second['request_id'], $hash, $this->platformId()]))->toBe(['ok' => false, 'reason' => 'approval_unavailable']);
});

test('the enrolment link sets the chosen password and an encrypted seed once and the admin signs in', function () {
    $admin = $this->platformAdmin();
    n8Only($admin);
    [$token, $hash] = n8Token();
    $email = n8Email();
    n8Create($admin, $this->platformSession($admin), $email, $hash);
    $created = n8Created($email);
    $begin = n8Begin($hash);
    expect($begin['ok'])->toBeTrue()->and($begin['email'])->toBe($email)->and($begin['secret'])->toMatch('/^[0-9a-f]{40}$/');
    expect(n8Begin($hash)['secret'])->toBe($begin['secret']);
    $stored = $this->asOwner()->table('platform.admin_enrolments')->where('token_hash', $hash)->value('totp_secret_enc');
    expect(bin2hex(stream_get_contents($stored)))->not->toContain($begin['secret']);
    $seed = hex2bin($begin['secret']);
    $step = $this->platformStep();
    $log = $this->platformId();
    $done = n8Complete($hash, $this->platformOtp($seed, $step), log: $log);
    expect($done['ok'])->toBeTrue()->and($done['email'])->toBe($email)->and($done['recovery_codes'])->toHaveCount(10);
    expect(n8Log($log)->action)->toBe('admin.enrol')->and(n8Log($log)->succeeded)->toBeTrue()->and(n8Log($log)->admin_user_id)->toBe($created->id);
    $row = $this->asOwner()->table('platform.admin_users')->where('id', $created->id)->first();
    expect($row->totp_secret)->toBeNull()->and($row->totp_secret_enc)->not->toBeNull()->and($row->must_change_password)->toBeFalse()
        ->and((int) $row->last_totp_step)->toBe($step);
    $hashes = $this->asOwner()->table('platform.admin_recovery_codes')->where('admin_user_id', $created->id)->whereNull('used_at')->pluck('code_hash')->sort()->values()->all();
    $expected = array_map(fn ($code) => hash('sha256', $code), $done['recovery_codes']);
    sort($expected);
    expect($hashes)->toBe($expected);
    $link = $this->asOwner()->table('platform.admin_enrolments')->where('token_hash', $hash)->first();
    expect($link->used_at)->not->toBeNull()->and($link->totp_secret_enc)->toBeNull();
    expect(n8Log($log)->detail)->not->toContain($begin['secret'])->not->toContain($done['recovery_codes'][0]);
    // The new admin signs in with the chosen password and the next code; the same code never replays.
    $login = $this->platformCall('admin_login', $this->platformLoginPayload(['email' => $email, 'password' => 'Chosen-admin-password-1', 'secret' => $seed],
        ['otp' => $this->platformOtp($seed, $step + 1)]));
    expect($login['ok'])->toBeTrue()->and($login['must_change_password'])->toBeFalse();
    expect((int) $this->asOwner()->selectOne('SELECT platform.admin_active_count() AS n')->n)->toBe(2);
    // The link is single use.
    $reuse = $this->platformId();
    expect(n8Complete($hash, $this->platformOtp($seed, $step + 1), log: $reuse))->toBe(['ok' => false, 'reason' => 'unchanged']);
    expect(n8Log($reuse)->succeeded)->toBeFalse();
    expect(n8Begin($hash))->toBe(['ok' => false, 'reason' => 'unchanged']);
    expect($token)->not->toBe($hash);
});

test('enrolment refuses unknown and expired links, and the fifth wrong code ends the link', function () {
    $admin = $this->platformAdmin();
    n8Only($admin);
    [, $hash] = n8Token();
    $email = n8Email();
    n8Create($admin, $this->platformSession($admin), $email, $hash);
    $created = n8Created($email);
    $seed = hex2bin(n8Begin($hash)['secret']);
    $log = $this->platformId();
    expect(n8Complete(str_repeat('a', 64), '123456', log: $log))->toBe(['ok' => false, 'reason' => 'not_found']);
    expect(n8Log($log)->admin_user_id)->toBeNull();
    expect(n8Complete($hash, $this->platformOtp($seed), 'too-short'))->toBe(['ok' => false, 'reason' => 'invalid_payload']);
    $wrong = sprintf('%06d', (intval($this->platformOtp($seed)) + 500000) % 1000000);
    foreach (range(1, 4) as $attempt) {
        expect(n8Complete($hash, $wrong))->toBe(['ok' => false, 'reason' => 'step_up_failed']);
    }
    expect($this->asOwner()->table('platform.admin_enrolments')->where('token_hash', $hash)->value('failed_attempts'))->toBe(4);
    expect(n8Complete($hash, $wrong))->toBe(['ok' => false, 'reason' => 'step_up_failed']);
    expect(n8Complete($hash, $this->platformOtp($seed)))->toBe(['ok' => false, 'reason' => 'expired']);
    expect($this->asOwner()->table('platform.admin_users')->where('id', $created->id)->value('password_hash'))->toBeNull();
    // A pending admin whose links ended is issued a new link by creating it again; the old link stays dead.
    [, $fresh] = n8Token();
    $again = n8Create($admin, $this->platformSession($admin), $email, $fresh);
    expect($again['admin_user_id'])->toBe($created->id);
    expect(n8Begin($fresh)['ok'])->toBeTrue()->and(n8Begin($hash))->toBe(['ok' => false, 'reason' => 'expired']);
    [, $third] = n8Token();
    expect(n8Create($admin, $this->platformSession($admin), $email, $third))->toBe(['ok' => false, 'reason' => 'email_taken']);
});

test('five refused enrolment steps from one address refuse that address for 15 minutes', function () {
    $ip = $this->platformIp();
    foreach (range(1, 5) as $attempt) {
        expect(n8Begin(hash('sha256', 'unknown-'.$attempt), $ip))->toBe(['ok' => false, 'reason' => 'not_found']);
    }
    $log = $this->platformId();
    expect(n8Call('admin_enrolment_begin', [['token_hash' => hash('sha256', 'x'), 'ip' => $ip, 'user_agent' => null, 'log_id' => $log]]))
        ->toBe(['ok' => false, 'reason' => 'rate_limited']);
    expect(n8Log($log)->reason)->toBe('rate_limited');
    expect(n8Begin(hash('sha256', 'other'), $this->platformIp()))->toBe(['ok' => false, 'reason' => 'not_found']);
});

test('the admin list lists active and pending admins and refuses an invalid session with one log row', function () {
    $admin = $this->platformAdmin();
    n8Only($admin);
    $session = $this->platformSession($admin);
    [, $hash] = n8Token();
    $email = n8Email();
    n8Create($admin, $session, $email, $hash);
    $created = n8Created($email);
    $list = n8Call('admin_admin_list', [$session]);
    expect($list['ok'])->toBeTrue()->and($list['active_admin_count'])->toBe(1);
    $pending = collect($list['admins'])->firstWhere('id', $created->id);
    expect($pending['status'])->toBe('pending')->and($pending['link_expires_at'])->not->toBeNull();
    expect(collect($list['admins'])->firstWhere('id', $admin['id'])['status'])->toBe('active');
    expect(collect($list['recent'])->pluck('id'))->toContain($created->id);
    expect(json_encode($list))->not->toContain('password')->not->toContain('totp');
    $before = $this->asOwner()->table('platform.admin_log')->count();
    expect(n8Call('admin_admin_list', [$this->platformId()]))->toBe(['ok' => false, 'reason' => 'session_invalid']);
    expect($this->asOwner()->table('platform.admin_log')->count())->toBe($before + 1);
    n8Call('admin_admin_list', [$session]);
    expect($this->asOwner()->table('platform.admin_log')->count())->toBe($before + 1);
});
