<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

/**
 * Runs `clintra:provision` with deterministic ids (Str::createUuidsUsing) so
 * assertions and cleanup can target exact rows, instead of parsing the
 * printed table. Returns the ids in the exact order
 * App\Console\Commands\ProvisionOrganization generates them.
 *
 * @return array{org: string, location: string, user: string, practitioner: string, practitionerLocation: string, membership: string, activationCode: string, auditOrg: string, auditLocation: string, auditUser: string, auditPractitioner: string, auditPractitionerLocation: string, auditMembership: string, auditActivationCode: string}
 */
function provisionViaCommand(
    string $orgName,
    string $locationName,
    string $locationAddress,
    string $locationPhone,
    string $doctorFullName,
    string $doctorPhone,
    ?string $legacyPin = null,
): array {
    $keys = [
        'org', 'location', 'user', 'practitioner', 'practitionerLocation', 'membership', 'activationCode',
        'auditOrg', 'auditLocation', 'auditUser', 'auditPractitioner', 'auditPractitionerLocation',
        'auditMembership', 'auditActivationCode',
    ];
    $ids = collect($keys)->mapWithKeys(fn (string $key) => [$key => (string) Str::uuid()]);

    $sequence = $ids->values()->all();
    $cursor = 0;
    Str::createUuidsUsing(function () use (&$cursor, $sequence) {
        return Uuid::fromString($sequence[$cursor++]);
    });

    try {
        // A clinic starts enforced and the owner chooses a PIN on its first
        // device; --legacy provisions the older way, with the PIN asked here.
        $command = test()->artisan('clintra:provision', $legacyPin === null ? [] : ['--legacy' => true])
            ->expectsQuestion('Organization name', $orgName)
            ->expectsQuestion('Location name', $locationName)
            ->expectsQuestion('Location address', $locationAddress)
            ->expectsQuestion('Location phone', $locationPhone)
            ->expectsQuestion("Doctor's full name", $doctorFullName)
            ->expectsQuestion("Doctor's phone", $doctorPhone);
        if ($legacyPin !== null) {
            $command->expectsQuestion('PIN (4 digits)', $legacyPin)->expectsQuestion('Confirm PIN', $legacyPin);
        } else {
            $command->expectsOutputToContain('creates their account');
        }
        // Run it here, while the ids above are the ones handed out.
        $command->assertExitCode(0)->run();
    } finally {
        Str::createUuidsNormally();
    }

    return $ids->all();
}

function cleanupProvisioned(array $ids): void
{
    $fx = test()->fx();
    $fx->table('audit_log')->where('org_id', $ids['org'])->delete();
    $fx->table('activation_codes')->where('id', $ids['activationCode'])->delete();
    $fx->table('memberships')->where('id', $ids['membership'])->delete();
    $fx->table('practitioner_locations')->where('id', $ids['practitionerLocation'])->delete();
    $fx->table('practitioners')->where('id', $ids['practitioner'])->delete();
    // The owner is a user of this organization (users.org_id).
    $fx->table('users')->where('org_id', $ids['org'])->delete();
    $fx->table('locations')->where('id', $ids['location'])->delete();
    $fx->table('organizations')->where('id', $ids['org'])->delete();
}

test('provisioning creates exactly the expected rows, visible only to the new owner membership', function () {
    $orgA = provisionViaCommand(
        'عيادة الاختبار أ', 'الفرع الرئيسي', 'شارع الاختبار', '01001234567',
        'د. اختبار أ', '01000000001',
    );

    $this->withMembership($this->asApp(), $orgA['membership'], function ($db) use ($orgA) {
        expect($db->table('organizations')->pluck('id')->all())->toBe([$orgA['org']]);
        expect($db->table('locations')->pluck('id')->all())->toBe([$orgA['location']]);
        expect($db->table('practitioners')->pluck('id')->all())->toBe([$orgA['practitioner']]);
        expect($db->table('memberships')->pluck('id')->all())->toBe([$orgA['membership']]);
    });

    // A membership in a different org sees none of it.
    $orgBId = $this->makeOrganization('org-b-for-provisioning-check');
    $orgBUserId = $this->makeUser('org-b-user');
    $orgBMembershipId = $this->makeMembership($orgBUserId, $orgBId, ['role' => 'owner']);

    $this->withMembership($this->asApp(), $orgBMembershipId, function ($db) use ($orgA) {
        expect($db->table('organizations')->pluck('id')->all())->not->toContain($orgA['org']);
        expect($db->table('practitioners')->pluck('id')->all())->not->toContain($orgA['practitioner']);
    });

    cleanupProvisioned($orgA);
    $this->fx()->table('users')->where('id', $orgA['user'])->delete();
});

test('a clinic starts enforced: the owner holds the owner\'s permissions and no PIN, and nothing is asked for one', function () {
    $ids = provisionViaCommand('Enforced CLI clinic', 'Main', 'Address', '01001234570', 'Dr Enforced', '01000000003');

    expect($this->fx()->table('organizations')->where('id', $ids['org'])->value('identity_enforced_at'))->not->toBeNull();
    $owner = $this->fx()->table('memberships')->where('id', $ids['membership'])->first();
    expect([$owner->pin_hash, $owner->pin_salt, $owner->username])->toBe([null, null, null]);
    expect($owner->permissions)->toBe('{reports.view,services.manage,invoices.edit_items,invoices.void,cash.close,staff.manage,schedules.manage,clinical.view,patients.archive,messages.send}');

    cleanupProvisioned($ids);
});

test('--legacy provisions a clinic the older way: a PIN asked here, nothing enforced', function () {
    $ids = provisionViaCommand('Legacy CLI clinic', 'Main', 'Address', '01001234571', 'Dr Legacy', '01000000004', legacyPin: '2468');

    expect($this->fx()->table('organizations')->where('id', $ids['org'])->value('identity_enforced_at'))->toBeNull();
    $owner = $this->fx()->table('memberships')->where('id', $ids['membership'])->first();
    expect($owner->pin_hash)->toMatch('/^[0-9a-f]{64}$/')->and($owner->permissions)->toBe('{}');

    cleanupProvisioned($ids);
});

test('clintra_app cannot execute provision_organization directly', function () {
    $caught = null;

    try {
        $this->asApp()->select("select provision_organization('{}'::jsonb)");
    } catch (QueryException $e) {
        $caught = $e;
    }

    expect($caught)->not->toBeNull('clintra_app should not be able to call provision_organization at all');
    expect($caught->getCode())->toBe('42501');
});

test('a phone another clinic already uses gets a new user of the new clinic, each with its own membership', function () {
    $sharedDoctorPhone = '01000000002';

    $orgA = provisionViaCommand(
        'عيادة الاختبار ب1', 'فرع 1', 'عنوان 1', '01001234568',
        'د. مشترك', $sharedDoctorPhone,
    );

    $orgB = provisionViaCommand(
        'عيادة الاختبار ب2', 'فرع 2', 'عنوان 2', '01001234569',
        'د. مشترك', $sharedDoctorPhone,
    );

    // Users belong to one organization: the second clinic gets the user id it asked for,
    // in its own organization, and org A's user is left exactly as it was.
    $usersWithThisPhone = $this->fx()->table('users')->where('phone', '+20'.ltrim($sharedDoctorPhone, '0'))
        ->whereIn('org_id', [$orgA['org'], $orgB['org']])->orderBy('org_id')->get(['id', 'org_id'])->map(fn ($r) => [$r->org_id, $r->id])->all();
    expect($usersWithThisPhone)->toEqualCanonicalizing([[$orgA['org'], $orgA['user']], [$orgB['org'], $orgB['user']]]);
    expect($orgB['user'])->not->toBe($orgA['user']);

    $membershipUserIds = $this->fx()->table('memberships')
        ->whereIn('id', [$orgA['membership'], $orgB['membership']])
        ->pluck('user_id', 'id')->all();
    expect($membershipUserIds)->toBe([$orgA['membership'] => $orgA['user'], $orgB['membership'] => $orgB['user']]);
    // Each clinic's audit log records its own owner's user as created.
    foreach ([$orgA, $orgB] as $org) {
        expect($this->fx()->table('audit_log')->where('org_id', $org['org'])->where('entity', 'users')->pluck('entity_id')->all())
            ->toBe([$org['user']]);
    }

    cleanupProvisioned($orgA);
    cleanupProvisioned($orgB);
});

test('audit rows exist for every created row, attributed to the new owner membership', function (?string $legacyPin) {
    $org = provisionViaCommand(
        'عيادة الاختبار ج', 'فرع ج', 'عنوان ج', '01001234570',
        'د. اختبار ج', '01000000003', $legacyPin,
    );

    $auditRows = $this->fx()->table('audit_log')->where('org_id', $org['org'])->orderBy('seq')->get();

    expect($auditRows)->toHaveCount(7);

    $expectedEntities = ['organizations', 'locations', 'users', 'practitioners', 'practitioner_locations', 'memberships', 'activation_codes'];
    expect($auditRows->pluck('entity')->all())->toBe($expectedEntities);

    foreach ($auditRows as $row) {
        expect($row->action)->toBe('create');
        expect($row->actor_membership_id)->toBe($org['membership']);
        expect($row->before)->toBeNull();
    }

    $entityIds = $auditRows->pluck('entity_id')->all();
    expect($entityIds)->toBe([
        $org['org'], $org['location'], $org['user'], $org['practitioner'],
        $org['practitionerLocation'], $org['membership'], $org['activationCode'],
    ]);

    // The activation code's own hash must never appear in its audit snapshot.
    $activationCodeAudit = $auditRows->firstWhere('entity', 'activation_codes');
    $activationAfter = json_decode($activationCodeAudit->after, associative: true);
    expect($activationAfter)->not->toHaveKey('code_hash');

    // pin_hash/pin_salt must never appear in the membership's audit snapshot.
    $membershipAudit = $auditRows->firstWhere('entity', 'memberships');
    $after = json_decode($membershipAudit->after, associative: true);
    expect($after)->not->toHaveKey('pin_hash');
    expect($after)->not->toHaveKey('pin_salt');

    cleanupProvisioned($org);
    $this->fx()->table('users')->where('id', $org['user'])->delete();
})->with(['enforced' => [null], 'legacy, the mode that stores a PIN' => ['2468']]);
