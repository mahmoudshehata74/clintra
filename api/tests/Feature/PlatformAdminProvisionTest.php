<?php

use Tests\Support\PlatformAdminHarness;

uses(PlatformAdminHarness::class);
afterEach(fn () => $this->endPlatformFixtures());

/**
 * A clinic the panel provisions (platform.admin_provision_organization)
 * starts with identity enforced: the owner holds the owner's permissions and
 * no PIN, and creates their account on the clinic's first device.
 */
test('a clinic the panel provisions starts enforced, its owner with the owner\'s permissions and no PIN', function () {
    $admin = $this->platformAdmin();
    $session = $this->platformSession($admin);
    $result = json_decode($this->panel()->selectOne(
        'SELECT platform.admin_provision_organization(?::uuid,?::text,?::jsonb,?::uuid) AS result',
        [$session, $this->platformOtp($admin['secret']), json_encode([
            'org_name' => 'Enforced panel clinic', 'org_specialty' => 'general', 'location_name' => 'Main',
            'location_address' => 'Cairo', 'location_phone' => '+20223456789', 'practitioner_full_name' => 'Dr Panel',
            'practitioner_title' => 'Doctor', 'practitioner_syndicate_number' => null, 'owner_name' => 'Owner Panel',
            'owner_phone' => '+2010'.random_int(10000000, 99999999), 'activation_code_hash' => hash('sha256', (string) random_int(0, PHP_INT_MAX)),
        ], JSON_THROW_ON_ERROR), $this->platformId()],
    )->result, true, flags: JSON_THROW_ON_ERROR);
    expect($result['ok'])->toBeTrue();
    $org = $result['id'];
    $this->cleanupFirst(function () use ($org) {
        $fx = test()->fx();
        $fx->table('audit_log')->where('org_id', $org)->delete();
        $fx->table('sync_ledger')->where('org_id', $org)->delete();
        $fx->table('activation_codes')->where('org_id', $org)->delete();
        $fx->table('memberships')->where('org_id', $org)->delete();
        $practitioners = $fx->table('practitioners')->where('org_id', $org)->pluck('id')->all();
        $fx->table('practitioner_locations')->whereIn('practitioner_id', $practitioners)->delete();
        $fx->table('practitioners')->where('org_id', $org)->delete();
        $fx->table('users')->where('org_id', $org)->delete();
        $fx->table('locations')->where('org_id', $org)->delete();
        // The bare organization stays: the panel's immutable log names it.
    });

    expect($this->fx()->table('organizations')->where('id', $org)->value('identity_enforced_at'))->not->toBeNull();
    $owner = $this->fx()->table('memberships')->where('org_id', $org)->where('role', 'owner')->sole();
    expect([$owner->pin_hash, $owner->pin_salt, $owner->username])->toBe([null, null, null]);
    expect($owner->permissions)->toBe('{reports.view,services.manage,invoices.edit_items,invoices.void,cash.close,staff.manage,schedules.manage,clinical.view,patients.archive,messages.send}');
});
