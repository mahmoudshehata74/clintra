<?php

use App\Support\PanelTotpKey;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\PlatformAdminHarness;

uses(PlatformAdminHarness::class);
afterEach(fn () => $this->endPlatformFixtures());

const N8_OTHER_KEY = 'b3RoZXIga2V5IG5vdCB0aGUgcGFuZWwgdGVzdCBrZXk=';

/** The CLI's hidden prompt answers these, in order. */
function n8KeyAnswers(?string ...$answers): void
{
    app()->instance(PanelTotpKey::class, new class($answers) extends PanelTotpKey
    {
        public function __construct(private array $answers) {}

        public function ask(Command $command, string $label): ?string
        {
            $value = array_shift($this->answers);

            return is_string($value) && preg_match(self::PATTERN, $value) ? $value : null;
        }
    });
}

function n8Seed(string $id, string $key): string
{
    return test()->asOwner()->selectOne("SELECT encode(platform_crypto.pgp_sym_decrypt_bytea(totp_secret_enc,?),'hex') AS seed FROM platform.admin_users WHERE id=?", [$key, $id])->seed;
}

function n8FreshPanel(?string $key): Illuminate\Database\Connection
{
    // A panel connection without the session-wide test key, as the panel's own calls are.
    DB::purge('platform_panel');
    $panel = test()->panel();
    $panel->selectOne("SELECT set_config('clintra.totp_key', ?, false)", [$key ?? '']);

    return $panel;
}

test('seeds are stored encrypted and verified in SQL with the panel key', function () {
    $admin = $this->platformAdmin();
    $row = $this->asOwner()->table('platform.admin_users')->where('id', $admin['id'])->first();
    expect($row->totp_secret)->toBeNull()->and($row->totp_secret_enc)->not->toBeNull();
    expect(stream_get_contents($row->totp_secret_enc))->not->toContain($admin['secret']);
    expect(hex2bin(n8Seed($admin['id'], $this->platformTotpKey())))->toBe($admin['secret']);
    expect($this->platformCall('admin_login', $this->platformLoginPayload($admin))['ok'])->toBeTrue();
});

test('a missing or wrong key aborts sign-in and step-up without a log row or a failure count', function (?string $key) {
    $admin = $this->platformAdmin();
    $session = $this->platformSession($admin);
    $panel = n8FreshPanel($key);
    $before = $this->asOwner()->table('platform.admin_log')->count();
    foreach ([
        fn () => $panel->selectOne('SELECT platform.admin_login(?::jsonb)', [json_encode($this->platformLoginPayload($admin))]),
        fn () => $panel->selectOne('SELECT platform.admin_create_admin(?::uuid,?::text,?::jsonb,?::uuid)', [$session, $this->platformOtp($admin['secret']),
            json_encode(['request_id' => $this->platformId(), 'email' => 'x-'.$this->platformId().'@example.invalid', 'name' => 'x']), $this->platformId()]),
    ] as $call) {
        try {
            $call();
            $this->fail('Expected the key check to abort the call');
        } catch (QueryException $exception) {
            expect($exception->getCode())->toBe('28000');
            expect($exception->getMessage())->not->toContain($this->platformTotpKey())->not->toContain(N8_OTHER_KEY);
        }
    }
    expect($this->asOwner()->table('platform.admin_log')->count())->toBe($before);
    expect($this->asOwner()->table('platform.admin_users')->where('id', $admin['id'])->value('last_totp_step'))->toBeNull();
    // The right key on the same connection works.
    $panel->selectOne("SELECT set_config('clintra.totp_key', ?, false)", [$this->platformTotpKey()]);
    expect($this->platformCall('admin_login', $this->platformLoginPayload($admin))['ok'])->toBeTrue();
})->with(['missing' => [null], 'wrong' => [N8_OTHER_KEY], 'malformed' => ['short']]);

test('seeds left in clear keep working until the panel encrypts them once', function () {
    $admin = $this->platformAdmin();
    $this->asOwner()->update("UPDATE platform.admin_users SET totp_secret_enc=NULL,totp_secret=decode(?,'hex') WHERE id=?", [bin2hex($admin['secret']), $admin['id']]);
    $panel = n8FreshPanel(null);
    $login = json_decode($panel->selectOne('SELECT platform.admin_login(?::jsonb) AS r', [json_encode($this->platformLoginPayload($admin))])->r, true);
    expect($login['ok'])->toBeTrue();
    $panel->selectOne("SELECT set_config('clintra.totp_key', ?, false)", [$this->platformTotpKey()]);
    $before = $this->asOwner()->table('platform.admin_log')->where('action', 'cli.totp_seeds_encrypt')->count();
    expect((int) $panel->selectOne('SELECT platform.admin_encrypt_totp_seeds() AS n')->n)->toBeGreaterThanOrEqual(1);
    expect((int) $panel->selectOne('SELECT platform.admin_encrypt_totp_seeds() AS n')->n)->toBe(0);
    expect($this->asOwner()->table('platform.admin_log')->where('action', 'cli.totp_seeds_encrypt')->count())->toBe($before + 1);
    expect($this->asOwner()->table('platform.admin_users')->whereNotNull('totp_secret')->count())->toBe(0);
    expect(hex2bin(n8Seed($admin['id'], $this->platformTotpKey())))->toBe($admin['secret']);
    $check = json_decode($panel->selectOne('SELECT platform.admin_totp_key_check() AS r')->r, true);
    expect($check['clear'])->toBe(0)->and($check['readable'])->toBe($check['encrypted']);
    $panel->selectOne("SELECT set_config('clintra.totp_key', ?, false)", [N8_OTHER_KEY]);
    expect(json_decode($panel->selectOne('SELECT platform.admin_totp_key_check() AS r')->r, true)['readable'])->toBe(0);
});

test('the key travels only as a bound parameter and never in SQL text or pg_stat_statements', function () {
    $admin = $this->platformAdmin();
    $texts = [];
    $panel = n8FreshPanel(null);
    $panel->listen(function ($query) use (&$texts) {
        $texts[] = $query->sql;
    });
    $panel->transaction(function () use ($panel, $admin) {
        $panel->selectOne("SELECT set_config('clintra.totp_key', ?, true)", [$this->platformTotpKey()]);
        $panel->selectOne('SELECT platform.admin_login(?::jsonb)', [json_encode($this->platformLoginPayload($admin))]);
    });
    foreach ($texts as $sql) {
        expect($sql)->not->toContain($this->platformTotpKey());
    }
    expect($this->asOwner()->selectOne("SELECT rolconfig::text AS c FROM pg_roles WHERE rolname='clintra_admin_app'")->c)
        ->toContain('log_parameter_max_length=0')->toContain('log_parameter_max_length_on_error=0');
    if (! $this->asOwner()->selectOne("SELECT EXISTS(SELECT 1 FROM pg_extension WHERE extname='pg_stat_statements') AS e")->e) {
        $this->markTestSkipped('pg_stat_statements is not installed here (it needs shared_preload_libraries); SQL text was checked above.');
    }
    $leaks = $this->asOwner()->selectOne('SELECT count(*) AS n FROM pg_stat_statements WHERE strpos(query, ?)>0', [$this->platformTotpKey()])->n;
    expect($leaks)->toBe(0);
});

test('a database error with the key bound is rethrown without the key', function () {
    expect(fn () => PanelTotpKey::guard(fn () => $this->asOwner()->selectOne('SELECT 1/0 WHERE ?::text IS NOT NULL', [N8_OTHER_KEY])))
        ->toThrow(fn (RuntimeException $exception) => expect($exception->getMessage())->toBe('The database refused the operation (SQLSTATE 22012).'));
});

test('break-glass create asks for the key and stores the seed encrypted', function () {
    $db = $this->asOwner();
    $db->beginTransaction();
    try {
        $email = 'cli-'.$this->platformId().'@example.invalid';
        n8KeyAnswers($this->platformTotpKey());
        $texts = [];
        $db->listen(function ($query) use (&$texts) {
            $texts[] = $query->sql;
        });
        expect(Artisan::call('clintra:admin:create', ['email' => $email, 'name' => 'Break glass']))->toBe(0);
        $output = Artisan::output();
        preg_match('/secret=([A-Z2-7]+)/', $output, $secret);
        $admin = $db->table('platform.admin_users')->where('email', $email)->sole();
        expect($admin->totp_secret)->toBeNull()->and($admin->created_via)->toBe('cli');
        expect(strtoupper(n8Seed($admin->id, $this->platformTotpKey())))->not->toBe('')->and($secret)->toHaveCount(2);
        expect($output)->not->toContain($this->platformTotpKey());
        foreach ($texts as $sql) {
            expect($sql)->not->toContain($this->platformTotpKey());
        }
        $log = $db->table('platform.admin_log')->orderByDesc('seq')->first();
        expect($log->action)->toBe('cli.admin_create')->and($log->detail)->not->toContain($this->platformTotpKey());
    } finally {
        $db->rollBack();
    }
});

test('break-glass create refuses a malformed key with one log row and no account', function () {
    $before = $this->asOwner()->table('platform.admin_log')->count();
    $email = 'cli-'.$this->platformId().'@example.invalid';
    n8KeyAnswers('not-a-key');
    expect(Artisan::call('clintra:admin:create', ['email' => $email, 'name' => 'Break glass']))->toBe(2);
    expect($this->asOwner()->table('platform.admin_users')->where('email', $email)->exists())->toBeFalse();
    expect($this->asOwner()->table('platform.admin_log')->count())->toBe($before + 1);
    expect($this->asOwner()->table('platform.admin_log')->orderByDesc('seq')->value('reason'))->toBe('command_refused');
});

test('break-glass TOTP reset gives a new seed and codes, ends sessions, and keeps the password', function () {
    $admin = $this->platformAdmin();
    $session = $this->platformSession($admin);
    $this->asOwner()->table('platform.admin_recovery_codes')->insert(['id' => $this->platformId(), 'admin_user_id' => $admin['id'], 'code_hash' => hash('sha256', 'old-code')]);
    n8KeyAnswers($this->platformTotpKey());
    expect(Artisan::call('clintra:admin:reset-totp', ['email' => $admin['email']]))->toBe(0);
    $output = Artisan::output();
    expect($output)->not->toContain($this->platformTotpKey());
    $seed = hex2bin(n8Seed($admin['id'], $this->platformTotpKey()));
    expect($seed)->not->toBe($admin['secret']);
    preg_match_all('/^([a-f0-9]{32})\r?$/m', $output, $codes);
    expect($codes[1])->toHaveCount(10);
    expect($this->asOwner()->table('platform.admin_recovery_codes')->where('code_hash', hash('sha256', 'old-code'))->value('used_at'))->not->toBeNull();
    expect($this->asOwner()->table('platform.admin_sessions')->where('id', $session)->value('ended_at'))->not->toBeNull();
    $log = $this->asOwner()->table('platform.admin_log')->orderByDesc('seq')->first();
    expect($log->action)->toBe('cli.admin_totp_reset')->and($log->target_id)->toBe($admin['id'])->and($log->succeeded)->toBeTrue();
    expect($this->platformCall('admin_login', $this->platformLoginPayload($admin))['ok'])->toBeFalse();
    expect($this->platformCall('admin_login', $this->platformLoginPayload(['secret' => $seed] + $admin))['ok'])->toBeTrue();
});

test('key rotation re-encrypts every seed in one transaction and a wrong current key changes nothing', function () {
    $admin = $this->platformAdmin();
    $db = $this->asOwner();
    $db->beginTransaction();
    try {
        $before = $db->table('platform.admin_log')->count();
        n8KeyAnswers(N8_OTHER_KEY, 'bmV3IGtleSBmb3IgdGhlIHJvdGF0aW9uIHRlc3QgISE=');
        expect(fn () => Artisan::call('clintra:admin:rotate-totp-key'))
            ->toThrow(fn (RuntimeException $exception) => expect($exception->getMessage())->not->toContain(N8_OTHER_KEY)->toContain('SQLSTATE 28000'));
        expect(hex2bin(n8Seed($admin['id'], $this->platformTotpKey())))->toBe($admin['secret']);
        expect($db->table('platform.admin_log')->count())->toBe($before + 1);
        $next = 'bmV3IGtleSBmb3IgdGhlIHJvdGF0aW9uIHRlc3QgISE=';
        n8KeyAnswers($this->platformTotpKey(), $next);
        expect(Artisan::call('clintra:admin:rotate-totp-key'))->toBe(0);
        expect(Artisan::output())->not->toContain($next);
        expect(hex2bin(n8Seed($admin['id'], $next)))->toBe($admin['secret']);
        expect(fn () => n8Seed($admin['id'], $this->platformTotpKey()))->toThrow(QueryException::class);
    } finally {
        $db->rollBack();
    }
});
