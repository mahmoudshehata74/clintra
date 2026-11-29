<?php

use Tests\Support\PlatformAdminHarness;

uses(PlatformAdminHarness::class);
afterEach(fn () => $this->endPlatformFixtures());

function b7Add(string $session, ?string $otp, mixed $payload, string $log): array
{
    return json_decode(test()->panel()->selectOne(
        'SELECT platform.admin_add_practitioner(?::uuid,?::text,?::jsonb,?::uuid) AS result',
        [$session, $otp, json_encode($payload, JSON_THROW_ON_ERROR), $log],
    )->result, true, flags: JSON_THROW_ON_ERROR);
}

function b7Fixture(bool $withOwner = true): array
{
    $org = test()->makeOrganization('B7 clinic');
    $location = test()->makeLocation($org, 'B7 branch');
    $owner = $withOwner ? test()->makeMembership(test()->makeUser(), $org, ['role' => 'owner']) : null;
    test()->cleanupFirst(function () use ($org) {
        $db = test()->fx();
        $db->table('sync_ledger')->where('org_id', $org)->delete();
        $db->table('audit_log')->where('org_id', $org)->where('entity', 'practitioners')->delete();
        $ids = $db->table('practitioners')->where('org_id', $org)->pluck('id')->all();
        $db->table('practitioner_locations')->whereIn('practitioner_id', $ids)->delete();
        $db->table('practitioners')->where('org_id', $org)->delete();
    });
    return [$org, $location, $owner];
}

function b7Payload(string $org, string $location): array
{
    return ['id' => test()->platformId(), 'org_id' => $org, 'full_name' => 'د. منى',
        'title' => 'طب عام', 'syndicate_number' => '12345',
        'location_ids' => [$location], 'audit_id' => test()->platformId()];
}

test('platform adds a doctor, branch link, clinic audit and pullable ledger rows', function () {
    [$org, $location, $owner] = b7Fixture();
    $admin = $this->platformAdmin();
    $session = $this->platformSession($admin, ['ip' => '192.0.2.77', 'user_agent' => 'B7 test']);
    $payload = b7Payload($org, $location);
    $log = $this->platformId();
    expect(b7Add($session, $this->platformOtp($admin['secret']), $payload, $log))
        ->toMatchArray(['ok' => true, 'id' => $payload['id']]);
    expect($this->fx()->table('practitioners')->where('id', $payload['id'])->sole()->full_name)->toBe('د. منى');
    expect($this->fx()->table('practitioner_locations')->where('practitioner_id', $payload['id'])->sole()->location_id)->toBe($location);
    expect($this->fx()->table('sync_ledger')->where('org_id', $org)->orderBy('seq')->pluck('entity')->all())
        ->toBe(['practitioners', 'practitioner_locations']);
    expect($this->fx()->table('audit_log')->where('entity_id', $payload['id'])->sole()->actor_membership_id)->toBe($owner);
    $row = $this->asOwner()->table('platform.admin_log')->where('id', $log)->sole();
    expect($row->action)->toBe('practitioner.add')->and($row->succeeded)->toBeTrue()
        ->and($row->ip)->toBe('192.0.2.77')->and($row->user_agent)->toBe('B7 test');
    $detail = json_decode($this->panel()->selectOne('SELECT platform.admin_org_detail(?::uuid,?::uuid) AS result', [$session, $org])->result, true);
    expect($detail['org']['practitioners'][0]['location_ids'])->toBe([$location]);
});

function b7ReplaceGeneralTemplate(?string $replacementId): void
{
    $db = test()->fx();
    $originalIds = $db->table('specialty_templates')->whereNull('org_id')->where('key', 'general')->pluck('id')->all();
    $db->table('specialty_templates')->whereIn('id', $originalIds)->update(['key' => 'b7-original-general']);
    test()->cleanupFirst(fn () => $db->table('specialty_templates')->whereIn('id', $originalIds)->update(['key' => 'general']));
    if ($replacementId !== null) {
        $db->table('specialty_templates')->insert([
            'id' => $replacementId, 'org_id' => null, 'key' => 'general', 'name' => 'General',
            'generation' => 'none', 'pricing_mode' => 'per_item', 'unit_label' => 'unit',
            'provider_label' => 'provider',
        ]);
        test()->cleanupFirst(fn () => $db->table('specialty_templates')->where('id', $replacementId)->delete());
    }
}

test('doctor add resolves a system general template with a new random id', function () {
    [$org, $location] = b7Fixture();
    $templateId = $this->platformId();
    b7ReplaceGeneralTemplate($templateId);
    $admin = $this->platformAdmin();
    $session = $this->platformSession($admin);
    $payload = b7Payload($org, $location);
    expect(b7Add($session, $this->platformOtp($admin['secret']), $payload, $this->platformId())['ok'])->toBeTrue();
    expect($this->fx()->table('practitioners')->where('id', $payload['id'])->value('specialty_id'))->toBe($templateId);
    $after = json_decode($this->fx()->table('audit_log')->where('entity_id', $payload['id'])->value('after'), true);
    expect($after['specialty_id'])->toBe($templateId);
});

test('platform ledger rows keep a null source device through pull and bootstrap', function () {
    [$org, $location, $owner] = b7Fixture();
    $admin = $this->platformAdmin();
    $session = $this->platformSession($admin);
    $payload = b7Payload($org, $location);
    expect(b7Add($session, $this->platformOtp($admin['secret']), $payload, $this->platformId())['ok'])->toBeTrue();
    $device = $this->makeDevice($org, $location, $owner);
    $token = (new \App\Models\Device(['id' => $device]))->createToken('B7 pull', ['membership:'.$owner])->plainTextToken;

    $pull = $this->withToken($token)->getJson('/api/sync/pull')->assertOk()->json('rows');
    $doctorRows = array_values(array_filter($pull, fn ($row) => in_array($row['entity'],
        ['practitioners', 'practitioner_locations'], true)));
    expect($doctorRows)->toHaveCount(2);
    expect(array_column($doctorRows, 'device_id'))->toBe([null, null]);
    expect($doctorRows[0]['payload']['id'])->toBe($payload['id']);

    $bootstrap = $this->withToken($token)->getJson('/api/sync/bootstrap')->assertOk()->json('rows');
    $bootstrapped = array_values(array_filter($bootstrap, fn ($row) => $row['entity'] === 'practitioners'));
    expect($bootstrapped)->toHaveCount(1);
    expect($bootstrapped[0]['payload']['id'])->toBe($payload['id']);
});

test('a missing system general template is one logged refusal', function () {
    [$org, $location] = b7Fixture();
    b7ReplaceGeneralTemplate(null);
    $admin = $this->platformAdmin();
    $session = $this->platformSession($admin);
    $payload = b7Payload($org, $location);
    $log = $this->platformId();
    expect(b7Add($session, $this->platformOtp($admin['secret']), $payload, $log))
        ->toBe(['ok' => false, 'reason' => 'template_missing']);
    expect($this->asOwner()->table('platform.admin_log')->where('id', $log)->sole()->reason)->toBe('template_missing');
    expect($this->fx()->table('practitioners')->where('id', $payload['id'])->exists())->toBeFalse();
});

test('each target refusal returns once with exactly one session-attributed admin log', function (string $case, string $reason) {
    [$org, $location] = b7Fixture($case !== 'no_owner');
    $admin = $this->platformAdmin();
    $session = $this->platformSession($admin, ['ip' => '192.0.2.78', 'user_agent' => 'B7 refusal']);
    $payload = b7Payload($org, $location);
    if ($case === 'not_found') $payload['org_id'] = $this->platformId();
    if ($case === 'org_disabled') $this->fx()->table('organizations')->where('id', $org)->update(['disabled_at' => now(), 'disabled_reason' => 'B7 test']);
    if ($case === 'location_mismatch') {
        $other = $this->makeOrganization('Other B7 clinic');
        $payload['location_ids'] = [$this->makeLocation($other, 'Other branch')];
    }
    if ($case === 'unchanged') {
        $otherAdmin = $this->platformAdmin();
        $otherSession = $this->platformSession($otherAdmin);
        expect(b7Add($otherSession, $this->platformOtp($otherAdmin['secret']), $payload, $this->platformId())['ok'])->toBeTrue();
    }
    $before = $this->asOwner()->table('platform.admin_log')->max('seq');
    $log = $this->platformId();
    expect(b7Add($session, $this->platformOtp($admin['secret']), $payload, $log))
        ->toBe(['ok' => false, 'reason' => $reason]);
    $rows = $this->asOwner()->table('platform.admin_log')->where('seq', '>', $before)->get();
    expect($rows)->toHaveCount(1);
    expect($rows[0]->id)->toBe($log)->and($rows[0]->reason)->toBe($reason)
        ->and($rows[0]->ip)->toBe('192.0.2.78')->and($rows[0]->user_agent)->toBe('B7 refusal')
        ->and($rows[0]->org_id)->toBe($case === 'not_found' ? null : $org)
        ->and($rows[0]->target_id)->toBe($case === 'not_found' ? $payload['org_id'] : $payload['id']);
})->with([
    ['not_found', 'not_found'], ['org_disabled', 'org_disabled'],
    ['location_mismatch', 'location_mismatch'], ['no_owner', 'no_owner'], ['unchanged', 'unchanged'],
]);

test('bad payload fields each return a logged invalid_payload without a constraint error', function (string $field, mixed $value) {
    [$org, $location] = b7Fixture();
    $admin = $this->platformAdmin();
    $session = $this->platformSession($admin, ['ip' => '192.0.2.79', 'user_agent' => 'B7 payload']);
    $payload = b7Payload($org, $location);
    $payload[$field] = $value;
    $log = $this->platformId();
    expect(b7Add($session, $this->platformOtp($admin['secret']), $payload, $log))
        ->toBe(['ok' => false, 'reason' => 'invalid_payload']);
    $row = $this->asOwner()->table('platform.admin_log')->where('id', $log)->sole();
    expect($row->reason)->toBe('invalid_payload')->and($row->ip)->toBe('192.0.2.79');
    expect($this->fx()->table('practitioners')->where('org_id', $org)->count())->toBe(0);
})->with([
    ['full_name', ' '], ['full_name', str_repeat('x', 256)],
    ['title', str_repeat('x', 256)], ['syndicate_number', str_repeat('x', 51)],
    ['id', 'bad'], ['location_ids', []], ['location_ids', ['bad']],
    ['location_ids', 'bad'],
]);

test('five bad step ups on doctor add close all sessions in the shared budget', function () {
    [$org, $location] = b7Fixture();
    $admin = $this->platformAdmin();
    $session = $this->platformSession($admin, ['ip' => '192.0.2.80', 'user_agent' => 'B7 otp']);
    $payload = b7Payload($org, $location);
    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $log = $this->platformId();
        $result = b7Add($session, 'invalid', $payload, $log);
        expect($result['reason'])->toBe('step_up_failed');
        expect($this->asOwner()->table('platform.admin_log')->where('id', $log)->sole()->reason)->toBe('step_up_failed');
    }
    expect($this->asOwner()->table('platform.admin_sessions')->where('id', $session)->sole()->ended_at)->not->toBeNull();
});

test('B7 function owners and added grants stay column exact', function () {
    $functions = [
        'public.add_practitioner(jsonb)' => ['clintra_provision', 'clintra_admin_provision'],
        'platform.admin_add_practitioner(uuid,text,jsonb,uuid)' => ['clintra_admin_provision', 'clintra_admin_app'],
    ];
    foreach ($functions as $signature => [$owner, $caller]) {
        $row = $this->asOwner()->selectOne('SELECT p.prosecdef,p.proconfig::text AS config,r.rolname FROM pg_proc p JOIN pg_roles r ON r.oid=p.proowner WHERE p.oid=?::regprocedure', [$signature]);
        expect($row->rolname)->toBe($owner)->and($row->prosecdef)->toBeTrue();
        expect($this->asOwner()->selectOne('SELECT has_function_privilege(?::regrole,?::regprocedure,\'EXECUTE\') AS allowed', [$caller, $signature])->allowed)->toBeTrue();
        expect($this->asOwner()->selectOne('SELECT EXISTS(SELECT 1 FROM pg_proc p,LATERAL aclexplode(p.proacl) a WHERE p.oid=?::regprocedure AND a.grantee=0 AND a.privilege_type=\'EXECUTE\') AS allowed', [$signature])->allowed)->toBeFalse();
    }
    $columns = [
        'clintra_admin_stats:practitioners:SELECT' => ['full_name','id','is_active','org_id','syndicate_number','title'],
        'clintra_admin_stats:practitioner_locations:SELECT' => ['is_active','location_id','practitioner_id'],
        'clintra_admin_provision:admin_sessions:SELECT' => ['id','ip','user_agent'],
        'clintra_provision:memberships:SELECT' => ['id','is_active','org_id','role'],
        'clintra_provision:sync_ledger:INSERT' => ['actor_membership_id','applied_at','client_created_at','device_id','entity','entity_id','op_id','org_id','rev'],
    ];
    foreach ($columns as $key => $expected) {
        [$role, $table, $privilege] = explode(':', $key);
        $actual = $this->asOwner()->select('SELECT column_name FROM information_schema.role_column_grants WHERE grantee=? AND table_name=? AND privilege_type=? ORDER BY column_name', [$role, $table, $privilege]);
        expect(array_column($actual, 'column_name'))->toBe($expected);
    }
});
