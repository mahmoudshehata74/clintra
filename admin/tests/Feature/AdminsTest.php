<?php

use App\Support\Platform;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    config(['cache.default' => 'array']);
    $this->fixture = panelFixtureCommand('create');
    $hex = str_replace('-', '', $this->fixture['id']);
    $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:'.implode(':', str_split(substr($hex, 0, 24), 4))]);
    $this->created = [];
});
afterEach(function () {
    // Admins created through the panel in a test (b4- addresses) are retired like fixtures.
    foreach ($this->created as $id) {
        panelFixtureCommand('inactive', $id);
    }
    if (isset($this->others)) {
        panelFixtureCommand('restore', $this->fixture['id'], json_encode($this->others, JSON_THROW_ON_ERROR));
    }
    panelFixtureCommand('retire', $this->fixture['id']);
    DB::disconnect();
});

function adminsSession(): array
{
    return ['platform_session_id' => test()->fixture['session']];
}

/** Creates an admin as the only active admin and returns [email, link token]. */
function adminsCreateAlone(): array
{
    test()->others = panelFixtureCommand('solo', test()->fixture['id'])['others'];
    $email = 'b4-'.Illuminate\Support\Str::uuid().'@example.invalid';
    $response = test()->withSession(adminsSession())->post('/admins', ['email' => $email, 'name' => 'مسؤول جديد', 'otp' => panelOtp(test()->fixture)])->assertOk();
    preg_match('~/enrol#([A-Za-z0-9_-]{43})<~', $response->getContent(), $token);
    expect($token)->toHaveCount(2);
    test()->created = [...test()->created, panelFixtureCommand('find-admin', test()->fixture['id'], $email)['id']];

    return [$email, $token[1], $response];
}

test('the admins page lists admins and is linked from every panel page', function () {
    $this->withSession(adminsSession())->get('/panel/admins')->assertOk()
        ->assertSee('إضافة مسؤول')->assertSee($this->fixture['email'])->assertSee('المسؤولين');
    $this->withSession(adminsSession())->get('/panel/admin-log')->assertOk()->assertSee(route('filament.admin.pages.admins'), false);
});

test('a lone admin creates an admin and sees a one-time link whose token only the fragment carries', function () {
    [$email, $token, $response] = adminsCreateAlone();
    $response->assertSee('رابط التفعيل جاهز')->assertSee($email);
    $created = panelFixtureCommand('find-admin', $this->fixture['id'], $email);
    expect($created['pending'])->toBeTrue()->and($created['created_by'])->toBe($this->fixture['id'])->and($created['created_via'])->toBe('panel');
    $links = panelFixtureCommand('enrolment', $this->fixture['id'], $created['id'])['links'];
    expect($links)->toHaveCount(1)->and($links[0]['token_hash'])->toBe(hash('sha256', $token));
    // The home page announces the creation.
    $this->withSession(adminsSession())->get('/panel/admin-log')->assertOk()->assertSee('اتضاف مسؤول جديد')->assertSee($email);
});

test('a wrong step-up code creates nothing and keeps the form', function () {
    $this->others = panelFixtureCommand('solo', $this->fixture['id'])['others'];
    $email = 'b4-'.Illuminate\Support\Str::uuid().'@example.invalid';
    $this->withSession(adminsSession())->post('/admins', ['email' => $email, 'name' => 'مسؤول', 'otp' => panelFixtureCommand('wrong-otp', $this->fixture['id'])['otp']])
        ->assertRedirect('/panel/admins')->assertSessionHasErrors('auth')->assertSessionHasInput('email', $email);
    expect(fn () => panelFixtureCommand('find-admin', $this->fixture['id'], $email))->toThrow(Symfony\Component\Process\Exception\ProcessFailedException::class);
});

test('the enrolment link enrols the new admin once, then refuses reuse', function () {
    [$email, $token] = adminsCreateAlone();
    $this->get('/enrol')->assertOk()->assertSee('data-enrol-token', false)->assertDontSee($token);
    $start = $this->post('/enrol/start', ['token' => $token])->assertOk()->assertSee('data:image/svg+xml;base64,', false)->assertSee($email);
    preg_match('~data-enrol-secret>([A-Z2-7]{32})<~', $start->getContent(), $secret);
    expect($secret)->toHaveCount(2);
    $this->post('/enrol/complete', ['token' => $token, 'password' => 'Chosen-panel-password-1', 'password_confirmation' => 'Different-password-1', 'otp' => '000000'])
        ->assertOk()->assertSee('كلمتين السر مش زي بعض')->assertSee($secret[1]);
    $bytes = '';
    $buffer = $bits = 0;
    foreach (str_split($secret[1]) as $character) {
        $buffer = ($buffer << 5) | strpos('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567', $character);
        $bits += 5;
        if ($bits >= 8) {
            $bits -= 8;
            $bytes .= chr(($buffer >> $bits) & 255);
            $buffer &= (1 << $bits) - 1;
        }
    }
    $step = intdiv(time(), 30);
    $mac = hash_hmac('sha1', pack('N2', intdiv($step, 4294967296), $step & 0xFFFFFFFF), $bytes, true);
    $otp = sprintf('%06d', (unpack('N', substr($mac, ord($mac[19]) & 15, 4))[1] & 0x7FFFFFFF) % 1000000);
    $done = $this->post('/enrol/complete', ['token' => $token, 'password' => 'Chosen-panel-password-1', 'password_confirmation' => 'Chosen-panel-password-1', 'otp' => $otp])
        ->assertOk()->assertSee('أكواد الاسترجاع');
    preg_match_all('~<li>([a-f0-9]{32})</li>~', $done->getContent(), $codes);
    expect($codes[1])->toHaveCount(10);
    expect(panelFixtureCommand('find-admin', $this->fixture['id'], $email)['pending'])->toBeFalse();
    $this->post('/enrol/start', ['token' => $token])->assertOk()->assertSee('الرابط ده اتستخدم قبل كده')->assertDontSee('data-enrol-secret', false);
    $this->post('/enrol/start', ['token' => 'not-a-real-token'])->assertOk()->assertSee('الرابط ده مش صحيح');
});

test('the panel refuses to call the database without a well-formed key and never names it', function (?string $key) {
    config(['panel.totp_key' => $key]);
    expect(fn () => app(Platform::class)->whoami($this->fixture['session']))
        ->toThrow(fn (RuntimeException $exception) => expect($exception->getMessage())->toBe('PANEL_TOTP_KEY is missing or malformed.'));
})->with(['missing' => [null], 'short' => ['abc'], 'padded' => [' Y2xpbnRyYSB0ZXN0LW9ubHkgUEFORUxfVE9UUF9LRVk=']]);

test('a wrong key fails closed with a message that names neither key nor bindings', function () {
    $wrong = 'b3RoZXIga2V5IG5vdCB0aGUgcGFuZWwgdGVzdCBrZXk=';
    config(['panel.totp_key' => $wrong]);
    expect(fn () => app(Platform::class)->login(['email' => $this->fixture['email'], 'password' => $this->fixture['password'],
        'otp' => panelOtp($this->fixture), 'ip' => null, 'user_agent' => 'test', 'session_id' => (string) Illuminate\Support\Str::uuid(), 'log_id' => (string) Illuminate\Support\Str::uuid()]))
        ->toThrow(fn (RuntimeException $exception) => expect($exception->getMessage())->toBe('The panel database is unavailable (SQLSTATE 28000).'));
});

test('the key commands report and refuse a key that does not decrypt the seeds', function () {
    expect(Artisan::call('panel:check-totp-key'))->toBe(0);
    expect(Artisan::output())->toContain('readable with this key')->not->toContain(config('panel.totp_key'));
    config(['panel.totp_key' => 'b3RoZXIga2V5IG5vdCB0aGUgcGFuZWwgdGVzdCBrZXk=']);
    expect(Artisan::call('panel:check-totp-key'))->toBe(1);
    expect(Artisan::output())->not->toContain('b3RoZXIga2V5IG5vdCB0aGUgcGFuZWwgdGVzdCBrZXk=');
    config(['panel.totp_key' => env('PANEL_TOTP_KEY')]);
    expect(Artisan::call('panel:encrypt-totp-seeds'))->toBe(0);
});
