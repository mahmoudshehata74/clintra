<?php

use Illuminate\Support\Str;
use Tests\Support\IdentityHarness;

/**
 * follow_ups (docs/design-phase-2-4.md, P1; docs/schema.md's v32 additions):
 * 2026_09_12_000091_create_follow_ups_table.php and SyncOpApplier's
 * follow-up rule.
 */

/**
 * A follow-up's world: an authenticated device (an unenforced clinic), a
 * practitioner, a patient and one visit of theirs in the room.
 *
 * @return array{credential: array, practitionerId: string, patientId: string, visitId: string}
 */
function followUpFixture(array $visitOverrides = [], ?array $credential = null): array
{
    $test = test();
    $credential ??= makeAuthenticatedDevice();
    $templateId = $test->makeSpecialtyTemplate(null);
    $practitionerId = $test->makePractitioner($credential['orgId'], $templateId);
    $patientId = $test->makePatient($credential['orgId'], 'هدى إبراهيم');
    $orgId = $credential['orgId'];
    $test->cleanupFirst(fn () => forgetFollowUps($orgId));

    return [
        'credential' => $credential,
        'practitionerId' => $practitionerId,
        'patientId' => $patientId,
        'visitId' => $test->makeVisit($credential['orgId'], $credential['locationId'], $practitionerId, $patientId,
            $credential['membershipId'], array_merge(['status' => 'in_room', 'visit_date' => '2026-12-20'], $visitOverrides)),
    ];
}

/** Every follow-up of the organization, with its ledger and audit rows. */
function forgetFollowUps(string $orgId): void
{
    $fx = test()->fx();
    $fx->table('audit_log')->where('org_id', $orgId)->where('entity', 'follow_ups')->delete();
    $fx->table('sync_ledger')->where('org_id', $orgId)->where('entity', 'follow_ups')->delete();
    $fx->table('follow_ups')->where('org_id', $orgId)->delete();
}

/** The whole row, as the device writes it: open, due two weeks after the visit. */
function followUpRow(array $fixture, array $overrides = []): array
{
    return array_merge([
        'id' => (string) Str::uuid(),
        'org_id' => $fixture['credential']['orgId'],
        'location_id' => $fixture['credential']['locationId'],
        'patient_id' => $fixture['patientId'],
        'practitioner_id' => $fixture['practitionerId'],
        'visit_id' => $fixture['visitId'],
        'due_date' => '2027-01-03',
        'status' => 'open',
        'closed_reason' => null,
        'closed_by' => null,
        'closed_at' => null,
        'created_by' => $fixture['credential']['membershipId'],
        'created_at' => '2026-12-20T10:00:00+02:00',
    ], $overrides);
}

function followUpOp(array $row, string $action = 'create', int $baseRev = 1): array
{
    return withBaseRev([
        'op_id' => (string) Str::uuid(), 'entity' => 'follow_ups', 'entity_id' => $row['id'], 'action' => $action,
        'payload' => $action === 'delete' ? null : $row, 'created_at' => now()->toIso8601String(),
    ], ['base_rev' => $baseRev]);
}

/** The row a closing from the follow-ups page writes. */
function closedFollowUp(array $row, string $by, string $reason = 'unreachable'): array
{
    return array_merge($row, ['status' => 'closed', 'closed_reason' => $reason, 'closed_by' => $by, 'closed_at' => now()->toIso8601String()]);
}

function storedFollowUp(string $id): ?array
{
    $row = test()->fx()->table('follow_ups')->where('id', $id)->first();

    return $row === null ? null : (array) $row;
}

// --- Structure ---------------------------------------------------------------

test('follow_ups is forced under RLS with the visits scope, keys bound to the organization, and no DELETE grant', function () {
    $flags = $this->fx()->selectOne("SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE relname = 'follow_ups'");
    expect([$flags->relrowsecurity, $flags->relforcerowsecurity])->toBe([true, true]);

    $grants = collect($this->asOwner()->select(
        "SELECT privilege_type FROM information_schema.role_table_grants
         WHERE table_name = 'follow_ups' AND grantee = 'clintra_app' ORDER BY privilege_type"
    ))->pluck('privilege_type')->all();
    expect($grants)->toBe(['INSERT', 'SELECT']);

    $policy = fn (string $table) => collect($this->fx()->select(
        'SELECT policyname, cmd, qual, with_check FROM pg_policies WHERE tablename = ? ORDER BY policyname', [$table]
    ))->map(fn ($p) => [$p->policyname, $p->cmd, $p->qual, $p->with_check])->all();
    // The organization, branch and doctor terms are prescriptions' whole expression.
    [[, , $scope]] = $policy('prescriptions');
    expect($policy('follow_ups'))->toBe([['follow_ups_scope', 'ALL', $scope, $scope]]);

    $bound = collect($this->fx()->select(<<<'SQL'
        SELECT a.attname FROM pg_constraint k JOIN pg_attribute a ON a.attrelid = k.conrelid AND a.attnum = k.conkey[1]
        WHERE k.conrelid = 'follow_ups'::regclass AND k.contype = 'f' AND cardinality(k.conkey) = 2 ORDER BY 1
    SQL))->pluck('attname')->all();
    expect($bound)->toBe(['closed_by', 'created_by', 'location_id', 'patient_id', 'practitioner_id', 'visit_id']);

    $trigger = $this->fx()->selectOne(
        "SELECT t.tgname FROM pg_trigger t JOIN pg_proc p ON p.oid = t.tgfoid
         WHERE t.tgrelid = 'follow_ups'::regclass AND p.proname = 'enforce_row_rev' AND NOT t.tgisinternal"
    );
    expect($trigger?->tgname)->toBe('follow_ups_enforce_rev');
});

// --- Accepted writes -----------------------------------------------------------

test('the visit\'s follow-up is created, moved and closed, each a ledger row; a second one for the visit is refused', function () {
    $fixture = followUpFixture();
    $token = $fixture['credential']['token'];
    $row = followUpRow($fixture);

    pushOps($token, [followUpOp($row)])->assertOk()->assertJsonPath('results.0.status', 'accepted');
    expect(storedFollowUp($row['id']))->toMatchArray(['due_date' => '2027-01-03', 'status' => 'open', 'rev' => 1]);

    $moved = array_merge($row, ['due_date' => '2027-01-20']);
    pushOps($token, [followUpOp($moved, 'update', 1)])->assertOk()->assertJsonPath('results.0.status', 'accepted');

    $closed = closedFollowUp($moved, $fixture['credential']['membershipId'], 'refused');
    pushOps($token, [followUpOp($closed, 'update', 2)])->assertOk()->assertJsonPath('results.0.status', 'accepted');
    expect(storedFollowUp($row['id']))->toMatchArray(['status' => 'closed', 'closed_reason' => 'refused', 'rev' => 3]);
    expect($this->fx()->table('sync_ledger')->where('entity', 'follow_ups')->where('entity_id', $row['id'])->count())->toBe(3);

    $second = followUpRow($fixture);
    pushOps($token, [followUpOp($second)])->assertOk()
        ->assertJson(['results' => [['status' => 'rejected', 'reason' => 'conflict_visit_has_follow_up']]]);
    expect(storedFollowUp($second['id']))->toBeNull();
});

test('a closed follow-up is reopened by setting it again while the visit is completed', function () {
    $fixture = followUpFixture(['status' => 'completed']);
    $token = $fixture['credential']['token'];
    // The visit's doctor closed it as not needed.
    $this->fx()->table('memberships')->where('id', $fixture['credential']['membershipId'])->update(['practitioner_id' => $fixture['practitionerId']]);
    $closed = closedFollowUp(followUpRow($fixture), $fixture['credential']['membershipId'], 'not_needed');

    pushOps($token, [followUpOp($closed)])->assertOk()->assertJsonPath('results.0.status', 'accepted');
    $open = array_merge($closed, ['status' => 'open', 'closed_reason' => null, 'closed_by' => null, 'closed_at' => null, 'due_date' => '2027-02-01']);
    pushOps($token, [followUpOp($open, 'update', 1)])->assertOk()->assertJsonPath('results.0.status', 'accepted');
    expect(storedFollowUp($closed['id']))->toMatchArray(['status' => 'open', 'closed_reason' => null, 'due_date' => '2027-02-01']);
});

// --- Refusals leave no row ----------------------------------------------------

test('an ill-formed follow-up is refused as follow_up_invalid and writes nothing', function (Closure $change) {
    $fixture = followUpFixture();
    $row = $change(followUpRow($fixture), $fixture);

    pushOps($fixture['credential']['token'], [followUpOp($row)])->assertOk()
        ->assertJson(['results' => [['status' => 'rejected', 'reason' => 'follow_up_invalid']]]);
    expect(storedFollowUp($row['id']))->toBeNull();
    expect($this->fx()->table('sync_ledger')->where('entity_id', $row['id'])->exists())->toBeFalse();
})->with([
    'due on the visit\'s day' => [fn (array $row) => array_merge($row, ['due_date' => '2026-12-20'])],
    'due before the visit' => [fn (array $row) => array_merge($row, ['due_date' => '2026-12-01'])],
    'due more than 730 days after' => [fn (array $row) => array_merge($row, ['due_date' => '2028-12-21'])],
    'not a date' => [fn (array $row) => array_merge($row, ['due_date' => '2027-02-30'])],
    'open with a reason' => [fn (array $row) => array_merge($row, ['closed_reason' => 'refused'])],
    'closed without a closer' => [fn (array $row) => array_merge($row, ['status' => 'closed', 'closed_reason' => 'refused', 'closed_at' => now()->toIso8601String()])],
    'closed for an unknown reason' => [fn (array $row, array $f) => closedFollowUp($row, $f['credential']['membershipId'], 'moved_away')],
    'an unknown status' => [fn (array $row) => array_merge($row, ['status' => 'done'])],
    'another patient' => [fn (array $row) => array_merge($row, ['patient_id' => test()->makePatient($row['org_id'])])],
    'another doctor' => [fn (array $row) => array_merge($row, ['practitioner_id' => test()->makePractitioner($row['org_id'], test()->makeSpecialtyTemplate(null))])],
    'another branch' => [fn (array $row) => array_merge($row, ['location_id' => test()->makeLocation($row['org_id'])])],
    'no visit' => [fn (array $row) => array_merge($row, ['visit_id' => (string) Str::uuid()])],
]);

test('a follow-up is set only while its visit is in the room or completed; closing works any time', function (string $status) {
    $fixture = followUpFixture(['status' => $status]);
    $row = followUpRow($fixture);

    pushOps($fixture['credential']['token'], [followUpOp($row)])->assertOk()
        ->assertJson(['results' => [['status' => 'rejected', 'reason' => 'follow_up_invalid']]]);
    expect(storedFollowUp($row['id']))->toBeNull();
})->with(['booked', 'arrived', 'cancelled', 'no_show']);

test('closing an existing follow-up after its visit was cancelled is accepted, moving it is not', function () {
    $fixture = followUpFixture(['status' => 'completed']);
    $token = $fixture['credential']['token'];
    $row = followUpRow($fixture);
    pushOps($token, [followUpOp($row)])->assertOk()->assertJsonPath('results.0.status', 'accepted');
    $this->fx()->table('visits')->where('id', $fixture['visitId'])->update(['status' => 'cancelled']);

    pushOps($token, [followUpOp(array_merge($row, ['due_date' => '2027-03-01']), 'update', 1)])->assertOk()
        ->assertJsonPath('results.0.reason', 'follow_up_invalid');
    pushOps($token, [followUpOp(closedFollowUp($row, $fixture['credential']['membershipId']), 'update', 1)])->assertOk()
        ->assertJsonPath('results.0.status', 'accepted');
});

test('a follow-up is never deleted and its visit, patient, doctor and creator never change', function () {
    $fixture = followUpFixture();
    $token = $fixture['credential']['token'];
    $row = followUpRow($fixture);
    pushOps($token, [followUpOp($row)])->assertOk()->assertJsonPath('results.0.status', 'accepted');

    pushOps($token, [followUpOp($row, 'delete', 1)])->assertOk()
        ->assertJson(['results' => [['status' => 'rejected', 'reason' => 'follow_up_immutable']]]);
    $other = $this->makeMembership($this->makeUser('second'), $fixture['credential']['orgId'], ['role' => 'assistant']);
    pushOps($token, [followUpOp(array_merge($row, ['created_by' => $other]), 'update', 1)])->assertOk()
        ->assertJson(['results' => [['status' => 'rejected', 'reason' => 'column_not_writable']]]);
    pushOps($token, [followUpOp(array_merge($row, ['created_at' => '2026-12-21T10:00:00+02:00']), 'update', 1)])->assertOk()
        ->assertJson(['results' => [['status' => 'rejected', 'reason' => 'column_not_writable']]]);
    expect(storedFollowUp($row['id']))->toMatchArray(['rev' => 1, 'created_by' => $fixture['credential']['membershipId']]);
});

test('the creator and the closer must be members of the clinic', function () {
    $fixture = followUpFixture();
    $token = $fixture['credential']['token'];
    $stranger = makeAuthenticatedDevice()['membershipId'];

    $row = followUpRow($fixture, ['created_by' => $stranger]);
    pushOps($token, [followUpOp($row)])->assertOk()->assertJsonPath('results.0.reason', 'actor_not_in_org');
    expect(storedFollowUp($row['id']))->toBeNull();

    $row = followUpRow($fixture);
    pushOps($token, [followUpOp($row)])->assertOk()->assertJsonPath('results.0.status', 'accepted');
    pushOps($token, [followUpOp(closedFollowUp($row, $stranger), 'update', 1)])->assertOk()
        ->assertJsonPath('results.0.reason', 'actor_not_in_org');
    expect(storedFollowUp($row['id'])['status'])->toBe('open');
});

test('only the visit doctor closes a follow-up as not needed; anyone who sees it may close it as refused or unreachable', function () {
    $fixture = followUpFixture();
    $token = $fixture['credential']['token'];
    $desk = $fixture['credential']['membershipId'];
    $row = followUpRow($fixture);
    pushOps($token, [followUpOp($row)])->assertOk()->assertJsonPath('results.0.status', 'accepted');

    pushOps($token, [followUpOp(closedFollowUp($row, $desk, 'not_needed'), 'update', 1)])->assertOk()
        ->assertJsonPath('results.0.reason', 'permission_denied');
    expect(storedFollowUp($row['id'])['status'])->toBe('open');
    // Made closed as not needed by someone else is refused the same way.
    $made = followUpRow(followUpFixture(credential: $fixture['credential']));
    pushOps($token, [followUpOp(closedFollowUp($made, $desk, 'not_needed'))])->assertOk()->assertJsonPath('results.0.reason', 'permission_denied');

    pushOps($token, [followUpOp(closedFollowUp($row, $desk, 'unreachable'), 'update', 1)])->assertOk()->assertJsonPath('results.0.status', 'accepted');
    expect(storedFollowUp($row['id']))->toMatchArray(['closed_reason' => 'unreachable', 'closed_by' => $desk]);
    // The doctor may change why it was closed to not needed.
    $this->fx()->table('memberships')->where('id', $desk)->update(['practitioner_id' => $fixture['practitionerId']]);
    pushOps($token, [followUpOp(closedFollowUp($row, $desk, 'not_needed'), 'update', 2)])->assertOk()->assertJsonPath('results.0.status', 'accepted');
});

// --- Another clinic, another branch -------------------------------------------

test('another clinic can neither write a follow-up for this clinic\'s visit nor read one', function () {
    $fixture = followUpFixture();
    $row = followUpRow($fixture);
    pushOps($fixture['credential']['token'], [followUpOp($row)])->assertOk()->assertJsonPath('results.0.status', 'accepted');

    $other = makeAuthenticatedDevice();
    // Naming this clinic is refused before anything is read; naming its own
    // clinic with this clinic's visit finds no visit it may see.
    $named = followUpRow($fixture, ['created_by' => $other['membershipId']]);
    pushOps($other['token'], [followUpOp($named)])->assertOk()->assertJsonPath('results.0.reason', 'org_mismatch');
    $borrowed = followUpRow($fixture, ['org_id' => $other['orgId'], 'created_by' => $other['membershipId']]);
    pushOps($other['token'], [followUpOp($borrowed)])->assertOk()->assertJsonPath('results.0.reason', 'follow_up_invalid');
    expect(storedFollowUp($named['id']))->toBeNull()->and(storedFollowUp($borrowed['id']))->toBeNull();

    // Closing this clinic's row: naming its organization is refused outright;
    // naming its own finds no row it may see.
    pushOps($other['token'], [followUpOp(closedFollowUp($row, $other['membershipId']), 'update', 1)])->assertOk()
        ->assertJson(['results' => [['status' => 'failed', 'reason' => 'org_mismatch']]]);
    pushOps($other['token'], [followUpOp(closedFollowUp(array_merge($row, ['org_id' => $other['orgId']]), $other['membershipId']), 'update', 1)])
        ->assertOk()->assertJson(['results' => [['status' => 'rejected', 'reason' => 'conflict_stale_rev']]]);
    expect(storedFollowUp($row['id'])['status'])->toBe('open');

    $pulled = collect($this->withToken($other['token'])->getJson('/api/sync/pull?cursor=0')->assertOk()->json('rows'));
    expect($pulled->where('entity', 'follow_ups')->all())->toBe([]);
});

test('a member of another branch neither reads nor writes this branch\'s follow-up', function () {
    $fixture = followUpFixture();
    $row = followUpRow($fixture);
    pushOps($fixture['credential']['token'], [followUpOp($row)])->assertOk()->assertJsonPath('results.0.status', 'accepted');

    $otherBranch = $this->makeLocation($fixture['credential']['orgId'], 'فرع تاني');
    $scoped = $this->makeMembership($this->makeUser('branch'), $fixture['credential']['orgId'], ['role' => 'assistant', 'location_scope' => 'listed']);
    $this->makeMembershipLocation($scoped, $otherBranch);
    $device = $this->makeDevice($fixture['credential']['orgId'], $otherBranch, $scoped);
    $token = (new App\Models\Device(['id' => $device]))->createToken('branch', ['membership:'.$scoped])->plainTextToken;

    pushOps($token, [followUpOp(closedFollowUp($row, $scoped), 'update', 1)])->assertOk()
        ->assertJson(['results' => [['status' => 'rejected', 'reason' => 'conflict_stale_rev']]]);
    expect(storedFollowUp($row['id'])['status'])->toBe('open');
    // The organization's ledger says the row changed; the row itself never reaches this branch.
    $pulled = collect($this->withToken($token)->getJson('/api/sync/pull?cursor=0')->assertOk()->json('rows'))
        ->where('entity', 'follow_ups');
    expect($pulled)->not->toBeEmpty();
    expect($pulled->pluck('payload')->filter()->all())->toBe([]);
});

// --- Who: enforced and unenforced clinics --------------------------------------

test('in an enforced clinic only the visit\'s doctor sets a follow-up; the front desk may close it', function (string $role) {
    $org = IdentityHarness::org(enforced: true);
    $specialty = $this->makeSpecialtyTemplate(null);
    $practitioner = $this->makePractitioner($org['orgId'], $specialty);
    $patient = $this->makePatient($org['orgId']);
    $visit = $this->makeVisit($org['orgId'], $org['locationId'], $practitioner, $patient, $org['ownerId'],
        ['status' => 'in_room', 'visit_date' => '2026-12-20']);
    $doctor = IdentityHarness::member($org, 'practitioner', [], overrides: ['practitioner_id' => $practitioner]);
    $desk = IdentityHarness::member($org, $role, []);
    $credentials = [$doctor => IdentityHarness::credential($org, $doctor), $desk => IdentityHarness::credential($org, $desk)];
    $send = function (string $membership, array $row, string $action, ?int $rev = null) use ($org, $credentials) {
        $op = ['op_id' => (string) Str::uuid(), 'entity' => 'follow_ups', 'entity_id' => $row['id'], 'action' => $action,
            'payload' => $row, 'created_at' => now()->toIso8601String()];
        if ($rev !== null) {
            $op['base_rev'] = $rev;
        }
        $credential = $credentials[$membership];

        return IdentityHarness::send($org, 'POST', '/api/sync/push',
            ['ops' => [IdentityHarness::signOp($org, $op, $credential)]])->assertOk();
    };
    $row = [
        'id' => (string) Str::uuid(), 'org_id' => $org['orgId'], 'location_id' => $org['locationId'], 'patient_id' => $patient,
        'practitioner_id' => $practitioner, 'visit_id' => $visit, 'due_date' => '2027-01-03', 'status' => 'open',
        'closed_reason' => null, 'closed_by' => null, 'closed_at' => null, 'created_at' => '2026-12-20T10:00:00+02:00',
    ];

    $send($desk, $row + ['created_by' => $desk], 'create')->assertJsonPath('results.0.reason', 'permission_denied');
    expect(storedFollowUp($row['id']))->toBeNull();
    $send($doctor, $row + ['created_by' => $desk], 'create')->assertJsonPath('results.0.reason', 'actor_mismatch');
    $send($doctor, $row + ['created_by' => $doctor], 'create')->assertJsonPath('results.0.status', 'accepted');
    $row['created_by'] = $doctor;

    $send($desk, array_merge($row, ['due_date' => '2027-01-10']), 'update', 1)->assertJsonPath('results.0.reason', 'permission_denied');
    $send($desk, closedFollowUp($row, $desk, 'refused'), 'update', 1)->assertJsonPath('results.0.status', 'accepted');
    expect(storedFollowUp($row['id']))->toMatchArray(['status' => 'closed', 'closed_reason' => 'refused', 'closed_by' => $desk]);
})->with(['assistant', 'manager']);

test('in an unenforced clinic the server leaves who sets a follow-up to the device', function () {
    $credential = makeAuthenticatedDevice(['role' => 'assistant']);
    $fixture = followUpFixture(credential: $credential);
    $row = followUpRow($fixture);

    pushOps($credential['token'], [followUpOp($row)])->assertOk()->assertJsonPath('results.0.status', 'accepted');
});

// --- The new message template key -------------------------------------------------

test('followup_due is a message template key and an editable one', function () {
    $fixture = followUpFixture();
    $credential = $fixture['credential'];
    $templateId = (string) Str::uuid();
    $messageId = (string) Str::uuid();
    $this->cleanupFirst(function () use ($templateId, $messageId) {
        foreach (['message_templates' => $templateId, 'messages' => $messageId] as $table => $id) {
            $this->fx()->table('audit_log')->where('entity_id', $id)->delete();
            $this->fx()->table('sync_ledger')->where('entity_id', $id)->delete();
            $this->fx()->table($table)->where('id', $id)->delete();
        }
    });

    pushOps($credential['token'], [
        ['op_id' => (string) Str::uuid(), 'entity' => 'message_templates', 'entity_id' => $templateId, 'action' => 'create',
            'payload' => ['id' => $templateId, 'org_id' => $credential['orgId'], 'key' => 'followup_due', 'body' => 'ميعاد متابعتك كان {{date}}',
                'updated_by' => $credential['membershipId'], 'updated_at' => now()->toIso8601String()],
            'created_at' => now()->toIso8601String()],
        ['op_id' => (string) Str::uuid(), 'entity' => 'messages', 'entity_id' => $messageId, 'action' => 'create',
            'payload' => ['id' => $messageId, 'org_id' => $credential['orgId'], 'location_id' => $credential['locationId'],
                'patient_id' => $fixture['patientId'], 'visit_id' => $fixture['visitId'], 'template_key' => 'followup_due',
                'channel' => 'whatsapp', 'phone' => '+201001234567', 'body' => 'ميعاد متابعتك كان 3 يناير',
                'attempted_at' => now()->toIso8601String(), 'marked_sent_at' => null, 'created_by' => $credential['membershipId'],
                'created_at' => now()->toIso8601String()],
            'created_at' => now()->toIso8601String()],
    ])->assertOk()->assertJson(['results' => [['status' => 'accepted'], ['status' => 'accepted']]]);
});

// --- A reused visit row, the bootstrap, and the rest of the enforced paths -------

test('a follow-up stays closable after its visit was cancelled and the row reused for another patient', function () {
    $fixture = followUpFixture();
    $token = $fixture['credential']['token'];
    $row = followUpRow($fixture);
    pushOps($token, [followUpOp($row)])->assertOk()->assertJsonPath('results.0.status', 'accepted');

    // The slot is freed and booked again for someone else, keeping the visit's id (db/visitBooking.ts).
    $other = $this->makePatient($fixture['credential']['orgId'], 'عمر جمال');
    $this->fx()->table('visits')->where('id', $fixture['visitId'])->update(['patient_id' => $other, 'status' => 'booked']);

    pushOps($token, [followUpOp(closedFollowUp($row, $fixture['credential']['membershipId'], 'refused'), 'update', 1)])->assertOk()
        ->assertJsonPath('results.0.status', 'accepted');
    expect(storedFollowUp($row['id']))->toMatchArray(['status' => 'closed', 'patient_id' => $fixture['patientId']]);
});

test('the bootstrap sends the window\'s follow-ups and the recently due open ones, never another clinic\'s', function () {
    $fixture = followUpFixture(['visit_date' => now()->toDateString(), 'status' => 'completed']);
    $credential = $fixture['credential'];
    $orgId = $credential['orgId'];
    $old = fn (int $days) => $this->makeVisit($orgId, $credential['locationId'], $fixture['practitionerId'], $fixture['patientId'],
        $credential['membershipId'], ['status' => 'completed', 'visit_date' => now()->subDays($days)->toDateString(), 'position' => 100 + $days]);
    $insert = function (string $visitId, int $daysAgo, array $overrides) use ($fixture) {
        $this->fx()->table('follow_ups')->insert(array_merge(
            followUpRow($fixture, ['visit_id' => $visitId, 'due_date' => now()->subDays($daysAgo)->addDays(14)->toDateString()]),
            ['rev' => 1], $overrides,
        ));
    };
    $inWindow = followUpRow($fixture, ['due_date' => now()->addDays(14)->toDateString()]);
    $this->fx()->table('follow_ups')->insert($inWindow + ['rev' => 1]);
    $openOldId = (string) Str::uuid();
    $insert($old(150), 150, ['id' => $openOldId]);
    $closedOldId = (string) Str::uuid();
    $insert($old(120), 120, ['id' => $closedOldId, 'status' => 'closed', 'closed_reason' => 'refused',
        'closed_by' => $credential['membershipId'], 'closed_at' => now()->toIso8601String()]);
    $tooOldId = (string) Str::uuid();
    $insert($old(400), 400, ['id' => $tooOldId]);
    $foreign = followUpFixture(['visit_date' => now()->toDateString()]);
    $foreignRow = followUpRow($foreign, ['due_date' => now()->addDays(7)->toDateString()]);
    $this->fx()->table('follow_ups')->insert($foreignRow + ['rev' => 1]);

    $sent = collect(drainBootstrap($credential['token']))->where('entity', 'follow_ups')->pluck('entity_id')->all();
    expect($sent)->toContain($inWindow['id'], $openOldId);
    expect($sent)->not->toContain($closedOldId)->not->toContain($tooOldId)->not->toContain($foreignRow['id']);
    bootstrapPull($credential['token'], '12:')->assertOk();
    // Stages 13 and 14 came after it; the cursor past the last stage is refused.
    bootstrapPull($credential['token'], '21:')->assertStatus(422);
});

test('in an enforced clinic another doctor, an owner with no practitioner, and the front desk reopening are refused', function () {
    $org = IdentityHarness::org(enforced: true);
    $specialty = $this->makeSpecialtyTemplate(null);
    $practitioner = $this->makePractitioner($org['orgId'], $specialty);
    $otherPractitioner = $this->makePractitioner($org['orgId'], $specialty, 'دكتور تاني');
    $patient = $this->makePatient($org['orgId']);
    $visit = $this->makeVisit($org['orgId'], $org['locationId'], $practitioner, $patient, $org['ownerId'],
        ['status' => 'in_room', 'visit_date' => '2026-12-20']);
    $doctor = IdentityHarness::member($org, 'practitioner', [], overrides: ['practitioner_id' => $practitioner]);
    $otherDoctor = IdentityHarness::member($org, 'practitioner', [], overrides: ['practitioner_id' => $otherPractitioner]);
    $desk = IdentityHarness::member($org, 'assistant', []);
    $credentials = [];
    foreach ([$doctor, $otherDoctor, $desk, $org['ownerId']] as $member) {
        $credentials[$member] = IdentityHarness::credential($org, $member);
    }
    $send = function (string $membership, array $row, string $action, ?int $rev = null) use ($org, $credentials) {
        $op = ['op_id' => (string) Str::uuid(), 'entity' => 'follow_ups', 'entity_id' => $row['id'], 'action' => $action,
            'payload' => $row, 'created_at' => now()->toIso8601String()];
        if ($rev !== null) {
            $op['base_rev'] = $rev;
        }

        return IdentityHarness::send($org, 'POST', '/api/sync/push',
            ['ops' => [IdentityHarness::signOp($org, $op, $credentials[$membership])]])->assertOk();
    };
    $row = [
        'id' => (string) Str::uuid(), 'org_id' => $org['orgId'], 'location_id' => $org['locationId'], 'patient_id' => $patient,
        'practitioner_id' => $practitioner, 'visit_id' => $visit, 'due_date' => '2027-01-03', 'status' => 'open',
        'closed_reason' => null, 'closed_by' => null, 'closed_at' => null, 'created_at' => '2026-12-20T10:00:00+02:00',
    ];

    $send($otherDoctor, $row + ['created_by' => $otherDoctor], 'create')->assertJsonPath('results.0.reason', 'permission_denied');
    $send($org['ownerId'], $row + ['created_by' => $org['ownerId']], 'create')->assertJsonPath('results.0.reason', 'permission_denied');
    expect(storedFollowUp($row['id']))->toBeNull();

    $closed = closedFollowUp($row + ['created_by' => $doctor], $doctor, 'not_needed');
    $send($doctor, $closed, 'create')->assertJsonPath('results.0.status', 'accepted');
    $reopened = array_merge($closed, ['status' => 'open', 'closed_reason' => null, 'closed_by' => null, 'closed_at' => null]);
    $send($desk, $reopened, 'update', 1)->assertJsonPath('results.0.reason', 'permission_denied');
    $send($otherDoctor, array_merge($closed, ['due_date' => '2027-01-10']), 'update', 1)->assertJsonPath('results.0.reason', 'permission_denied');

    $send($doctor, $reopened, 'update', 1)->assertJsonPath('results.0.status', 'accepted');
    // A close must name the person who proves it.
    $send($desk, closedFollowUp($reopened, $doctor, 'refused'), 'update', 2)->assertJsonPath('results.0.reason', 'actor_mismatch');
    expect(storedFollowUp($row['id']))->toMatchArray(['status' => 'open', 'rev' => 2]);
});
