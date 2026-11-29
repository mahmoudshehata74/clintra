<?php

use Illuminate\Support\Str;
use Illuminate\Database\QueryException;

function linkedMemberCall(string $actor, array $payload): array
{
    return test()->withMembership(test()->asApp(), $actor, fn ($db) => json_decode(
        $db->selectOne('SELECT set_member_practitioner(?::jsonb) AS result',
            [json_encode($payload, JSON_THROW_ON_ERROR)])->result,
        true, flags: JSON_THROW_ON_ERROR,
    ));
}

function linkFixture(): array
{
    $org = test()->makeOrganization('Linked doctor clinic');
    $doctor = test()->makePractitioner($org, test()->makeSpecialtyTemplate(null));
    $owner = test()->makeMembership(test()->makeUser(), $org, ['role' => 'owner']);
    $staff = test()->makeMembership(test()->makeUser(), $org);
    test()->cleanupFirst(function () use ($org) {
        test()->fx()->table('sync_ledger')->where('org_id', $org)->delete();
        test()->fx()->table('audit_log')->where('org_id', $org)->where('entity', 'memberships')->delete();
    });
    return [$org, $doctor, $owner, $staff];
}

test('owner with all scope links self to a doctor without changing role or scope', function () {
    [$org, $doctor, $owner] = linkFixture();
    $result = linkedMemberCall($owner, ['membership_id' => $owner, 'practitioner_id' => $doctor,
        'audit_id' => (string) Str::uuid()]);
    expect($result)->toMatchArray(['ok' => true, 'changed' => true, 'practitioner_id' => $doctor, 'rev' => 2]);
    $row = $this->fx()->table('memberships')->where('id', $owner)->sole();
    expect($row->role)->toBe('owner')->and($row->practitioner_scope)->toBe('all')
        ->and($row->practitioner_id)->toBe($doctor);
    expect($this->fx()->table('audit_log')->where('entity_id', $owner)->count())->toBe(1);
    expect($this->fx()->table('sync_ledger')->where('entity_id', $owner)->count())->toBe(1);
});

test('link refuses a second active member, a cross-clinic doctor and a non-owner', function () {
    [$org, $doctor, $owner, $staff] = linkFixture();
    $otherOrg = $this->makeOrganization('Other clinic');
    $otherDoctor = $this->makePractitioner($otherOrg, $this->makeSpecialtyTemplate(null));
    $payload = fn ($member, $practitioner) => ['membership_id' => $member,
        'practitioner_id' => $practitioner, 'audit_id' => (string) Str::uuid()];
    expect(linkedMemberCall($staff, $payload($staff, $doctor))['reason'])->toBe('not_owner');
    expect(linkedMemberCall($owner, $payload($staff, $otherDoctor))['reason'])->toBe('not_found');
    expect(linkedMemberCall($owner, $payload($owner, $doctor))['ok'])->toBeTrue();
    expect(linkedMemberCall($owner, $payload($staff, $doctor))['reason'])->toBe('doctor_taken');
});

test('link surfaces an unrelated unique violation instead of reporting doctor_taken', function () {
    [$org, $doctor, $owner, $staff] = linkFixture();
    $otherDoctor = $this->makePractitioner($org, $this->makeSpecialtyTemplate(null));
    $auditId = (string) Str::uuid();
    expect(linkedMemberCall($owner, ['membership_id' => $owner, 'practitioner_id' => $doctor,
        'audit_id' => $auditId])['ok'])->toBeTrue();
    try {
        linkedMemberCall($owner, ['membership_id' => $staff, 'practitioner_id' => $otherDoctor,
            'audit_id' => $auditId]);
        $this->fail('Expected the duplicate audit id to surface');
    } catch (QueryException $error) {
        expect($error->getCode())->toBe('23505');
        expect($error->getMessage())->toContain('audit_log_pkey');
    }
    expect($this->fx()->table('memberships')->where('id', $staff)->value('practitioner_id'))->toBeNull();
});

test('the database rejects a second active membership for the same doctor', function () {
    [$org, $doctor, $owner, $staff] = linkFixture();
    $this->fx()->table('memberships')->where('id', $owner)->update(['practitioner_id' => $doctor]);
    try {
        $this->fx()->table('memberships')->where('id', $staff)->update(['practitioner_id' => $doctor]);
        $this->fail('Expected the active doctor link to stay unique');
    } catch (QueryException $error) {
        expect($error->getCode())->toBe('23505');
    }
});
