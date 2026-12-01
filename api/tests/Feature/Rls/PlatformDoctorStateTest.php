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
        'SELECT platform.admin_set_practitioner_active(?::uuid,?::text,?::uuid,?::boolean,?::uuid) AS result',
        [$session, $otp, $target, $active === null ? null : ($active ? 'true' : 'false'), $logId],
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
