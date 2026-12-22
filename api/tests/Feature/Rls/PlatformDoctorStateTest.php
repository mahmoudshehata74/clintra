<?php

use Illuminate\Support\Str;
use Tests\Support\PlatformAdminHarness;

uses(PlatformAdminHarness::class);
afterEach(function () { $this->endPlatformFixtures(); });

function callDoctorState(string $doctor, bool $active): array
{
    return test()->asOwner()->transaction(function ($db) use ($doctor, $active) {
        $db->statement('SET LOCAL ROLE clintra_admin_provision');
        $payload = ['practitioner_id' => $doctor, 'active' => $active, 'audit_id' => (string) Str::uuid()];
        $row = $db->selectOne('SELECT set_practitioner_active(?::jsonb) AS result', [json_encode($payload, JSON_THROW_ON_ERROR)]);
        return json_decode($row->result, true, flags: JSON_THROW_ON_ERROR);
    });
}

test('doctor state refuses upcoming visits and the last doctor, then syncs both state changes', function () {
    $org = $this->makeOrganization();
    $location = $this->makeLocation($org);
    $owner = $this->makeMembership($this->makeUser(), $org, ['role' => 'owner']);
    $specialty = $this->makeSpecialtyTemplate(null);
    $first = $this->makePractitioner($org, $specialty);
    $second = $this->makePractitioner($org, $specialty);
    $patient = $this->makePatient($org);
    $visit = $this->makeVisit($org, $location, $first, $patient, $owner);
    $this->cleanupFirst(fn () => $this->fx()->table('sync_ledger')->where('org_id', $org)->delete());
    $this->cleanupFirst(fn () => $this->fx()->table('audit_log')->where('org_id', $org)->delete());

    expect(callDoctorState($first, false))->toMatchArray(['ok' => false, 'reason' => 'has_upcoming_visits', 'count' => 1]);
    expect(callDoctorState($second, false))->toMatchArray(['ok' => true, 'active' => false]);
    expect(callDoctorState($first, false))->toMatchArray(['ok' => false, 'reason' => 'last_doctor']);
    $this->fx()->table('visits')->where('id', $visit)->update(['status' => 'cancelled']);
    expect(callDoctorState($second, true))->toMatchArray(['ok' => true, 'active' => true]);
    expect(callDoctorState($first, false))->toMatchArray(['ok' => true, 'active' => false]);
    expect(callDoctorState($first, false))->toMatchArray(['ok' => false, 'reason' => 'unchanged']);
    expect($this->fx()->table('sync_ledger')->where('org_id', $org)->where('entity', 'practitioners')->count())->toBe(3);
    expect($this->fx()->table('audit_log')->where('org_id', $org)->where('entity', 'practitioners')->count())->toBe(3);
});

test('doctor state panel refusals log once with session context', function (string $reason) {
    $admin = $this->platformAdmin();
    $ip = $this->platformIp();
    $session = $this->platformSession($admin, ['ip' => $ip, 'user_agent' => 'Doctor state test']);
    $org = $this->makeOrganization();
    $location = $this->makeLocation($org);
    $owner = $this->makeMembership($this->makeUser(), $org, ['role' => 'owner']);
    $specialty = $this->makeSpecialtyTemplate(null);
    $doctor = $this->makePractitioner($org, $specialty);
    if ($reason === 'has_upcoming_visits') {
        $this->makePractitioner($org, $specialty);
        $this->makeVisit($org, $location, $doctor, $this->makePatient($org), $owner);
    } elseif ($reason === 'org_disabled') {
        $this->fx()->table('organizations')->where('id', $org)->update(['disabled_at' => now(), 'disabled_reason' => 'test']);
    }
    $target = $reason === 'not_found' ? (string) Str::uuid() : $doctor;
    $active = match ($reason) {
        'invalid_payload', 'step_up_failed' => null,
        'unchanged' => true,
        default => false,
    };
    $otp = $reason === 'step_up_failed' ? null : $this->platformOtp($admin['secret']);
    $logId = (string) Str::uuid();
    $result = $this->panel()->selectOne(
        'SELECT platform.admin_set_practitioner_active(?::uuid,?::text,?::uuid,?::uuid,?::boolean,?::uuid) AS result',
        [$session, $otp, $org, $target, $active === null ? null : ($active ? 'true' : 'false'), $logId],
    );
    expect(json_decode($result->result, true, flags: JSON_THROW_ON_ERROR))->toMatchArray(['ok' => false, 'reason' => $reason]);
    $logs = $this->asOwner()->table('platform.admin_log')->where('admin_user_id', $admin['id'])->get();
    expect($logs)->toHaveCount(1);
    expect($logs[0]->id)->toBe($logId)->and($logs[0]->reason)->toBe($reason)->and($logs[0]->succeeded)->toBeFalse()
        ->and($logs[0]->user_agent)->toBe('Doctor state test');
    expect(inet_pton($logs[0]->ip))->toBe(inet_pton($ip));
})->with(['step_up_failed', 'invalid_payload', 'not_found', 'unchanged', 'org_disabled', 'last_doctor', 'has_upcoming_visits']);

test('provisioning checks the actor and step up before malformed clinic details', function (bool $validOtp) {
    $admin = $this->platformAdmin();
    $session = $this->platformSession($admin, ['ip' => $this->platformIp(), 'user_agent' => 'Provisioning refusal test']);
    $logId = (string) Str::uuid();
    $result = $this->panel()->selectOne(
        'SELECT platform.admin_provision_organization(?::uuid,?::text,?::jsonb,?::uuid) AS result',
        [$session, $validOtp ? $this->platformOtp($admin['secret']) : null, '[1]', $logId],
    );
    $reason = $validOtp ? 'invalid_payload' : 'step_up_failed';
    expect(json_decode($result->result, true, flags: JSON_THROW_ON_ERROR))->toMatchArray(['ok' => false, 'reason' => $reason]);
    $logs = $this->asOwner()->table('platform.admin_log')->where('admin_user_id', $admin['id'])->get();
    expect($logs)->toHaveCount(1);
    expect($logs[0]->id)->toBe($logId)->and($logs[0]->action)->toBe('org.provision')->and($logs[0]->reason)->toBe($reason)
        ->and($logs[0]->org_id)->toBeNull()->and($logs[0]->user_agent)->toBe('Provisioning refusal test');
})->with([true, false]);

test('panel provisions an owner phone another clinic uses as a new user of the new clinic, never naming the other', function () {
    $admin = $this->platformAdmin();
    $ip = $this->platformIp();
    $session = $this->platformSession($admin, ['ip' => $ip, 'user_agent' => 'Owner phone test']);
    $existingOrg = $this->makeOrganization('existing clinic');
    $user = $this->makeUser('أمينة عبد الرؤوف', $existingOrg);
    $phone = '+2010'.sprintf('%08d', random_int(0, 99999999));
    $this->fx()->table('users')->where('id', $user)->update(['phone' => $phone]);
    $this->makeMembership($user, $existingOrg, ['role' => 'owner']);
    $before = (array) $this->fx()->table('users')->where('id', $user)->first();
    $call = function (array $value, int $step) use ($admin, $session): array {
        $row = $this->panel()->selectOne(
            'SELECT platform.admin_provision_organization(?::uuid,?::text,?::jsonb,?::uuid) AS result',
            [$session, $this->platformOtp($admin['secret'], $step), json_encode($value, JSON_THROW_ON_ERROR), (string) Str::uuid()],
        );
        return json_decode($row->result, true, flags: JSON_THROW_ON_ERROR);
    };
    $payload = fn (string $name) => [
        'org_name' => $name, 'org_specialty' => 'general',
        'location_name' => 'الفرع الرئيسي', 'location_address' => 'شارع الجامعة',
        'location_phone' => '+201112345678', 'practitioner_full_name' => 'د. ليلى',
        'practitioner_title' => 'طبيبة', 'practitioner_syndicate_number' => '',
        'owner_name' => 'اسم مختلف', 'owner_phone' => $phone,
        'activation_code_hash' => bin2hex(random_bytes(32)),
    ];
    $step = $this->platformStep();
    $known = $call($payload('Owner phone '.Str::uuid()), $step);
    // owner_existing_confirmed is still accepted, and changes nothing.
    $confirmed = $call($payload('Owner phone '.Str::uuid()) + ['owner_existing_confirmed' => true], $step + 1);

    $orgs = [];
    foreach ([$known, $confirmed] as $result) {
        expect(array_keys($result))->toEqualCanonicalizing(['ok', 'id']);
        expect($result['ok'])->toBeTrue();
        $org = $orgs[] = $result['id'];
        $owner = $this->fx()->table('memberships')->where('org_id', $org)->where('role', 'owner')->first(['user_id']);
        expect((array) $this->fx()->table('users')->where('id', $owner->user_id)->first(['org_id', 'phone', 'full_name']))
            ->toBe(['org_id' => $org, 'phone' => $phone, 'full_name' => 'اسم مختلف']);
        expect($owner->user_id)->not->toBe($user);
    }
    expect($this->fx()->table('users')->where('phone', $phone)->count())->toBe(3);
    expect((array) $this->fx()->table('users')->where('id', $user)->first())->toBe($before);
    $log = $this->asOwner()->table('platform.admin_log')->where('admin_user_id', $admin['id'])->where('action', 'org.provision')->get();
    expect($log->pluck('succeeded')->all())->toBe([true, true])->and($log->pluck('reason')->filter()->all())->toBe([]);

    foreach ($orgs as $org) {
        $this->fx()->table('audit_log')->where('org_id', $org)->delete();
        $this->fx()->table('activation_codes')->where('org_id', $org)->delete();
        $this->fx()->table('memberships')->where('org_id', $org)->delete();
        $this->fx()->table('users')->where('org_id', $org)->delete();
        $practitioners = $this->fx()->table('practitioners')->where('org_id', $org)->pluck('id');
        $this->fx()->table('practitioner_locations')->whereIn('practitioner_id', $practitioners)->delete();
        $this->fx()->table('practitioners')->where('org_id', $org)->delete();
        $this->fx()->table('locations')->where('org_id', $org)->delete();
    }
    // The append-only platform log retains its organization FK.
});

test('a doctor of another clinic is unknown to the action on this clinic: nothing changes and no other clinic is named', function (bool $active) {
    $admin = $this->platformAdmin();
    $session = $this->platformSession($admin);
    $org = $this->makeOrganization();
    // The other clinic would allow the change (an active owner, a second
    // doctor): the change runs there and must be rolled back.
    $other = $this->makeOrganization();
    $this->makeMembership($this->makeUser(), $other, ['role' => 'owner']);
    $specialty = $this->makeSpecialtyTemplate(null);
    $doctor = $this->makePractitioner($other, $specialty);
    $this->makePractitioner($other, $specialty);
    if ($active) {
        $this->fx()->table('practitioners')->where('id', $doctor)->update(['is_active' => false]);
    }
    $logId = (string) Str::uuid();

    $result = $this->panel()->selectOne(
        'SELECT platform.admin_set_practitioner_active(?::uuid,?::text,?::uuid,?::uuid,?::boolean,?::uuid) AS result',
        [$session, $this->platformOtp($admin['secret']), $org, $doctor, $active ? 'true' : 'false', $logId],
    );

    expect(json_decode($result->result, true, flags: JSON_THROW_ON_ERROR))->toBe(['ok' => false, 'reason' => 'not_found']);
    expect($this->fx()->table('practitioners')->where('id', $doctor)->value('is_active'))->toBe(! $active);
    expect($this->fx()->table('sync_ledger')->where('entity_id', $doctor)->exists())->toBeFalse();
    expect($this->fx()->table('audit_log')->where('entity_id', $doctor)->exists())->toBeFalse();
    $log = $this->asOwner()->table('platform.admin_log')->where('id', $logId)->sole();
    expect([$log->succeeded, $log->reason, $log->org_id, $log->target_id])->toBe([false, 'not_found', null, $doctor]);
})->with(['stop' => false, 'start' => true]);
