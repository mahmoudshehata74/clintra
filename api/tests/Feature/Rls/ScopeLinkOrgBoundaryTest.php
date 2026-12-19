<?php

use Illuminate\Support\Str;
use Tests\Support\IdentityHarness;
use Tests\Support\TenantBoundary;

/**
 * A membership's scope links (membership_locations, membership_practitioners,
 * memberships.practitioner_id) name only branches and doctors of the
 * membership's own organization, through every writer: sync push, POST
 * /api/staff, POST /api/staff/{membership}, PUT /api/staff/{membership}/practitioner.
 * And whatever a link row names, another organization's payments, cash
 * closes and day states stay out of reach: invisible in SQL, absent from
 * bootstrap and pull, and refused for every write.
 *
 * Every case runs for a legacy and an enforced organization, as the owner
 * and as a manager holding staff.manage; both hold listed scopes.
 */
dataset('boundary callers', [
    'legacy owner' => [false, 'owner'],
    'legacy manager' => [false, 'staff'],
    'enforced owner' => [true, 'owner'],
    'enforced manager' => [true, 'staff'],
]);

/** No link row of A's memberships names B's branch or doctor, and no membership of A is B's doctor. */
function boundaryNoForeignLinks(array $a, array $b): void
{
    $fx = test()->fx();
    $members = $fx->table('memberships')->where('org_id', $a['org']['orgId'])->pluck('id')->all();
    expect($fx->table('membership_locations')->whereIn('membership_id', $members)->where('location_id', $b['locationId'])->count())
        ->toBe(0, 'a membership_locations row of A names B\'s branch');
    expect($fx->table('membership_practitioners')->whereIn('membership_id', $members)->where('practitioner_id', $b['practitionerId'])->count())
        ->toBe(0, 'a membership_practitioners row of A names B\'s doctor');
    expect($fx->table('memberships')->where('org_id', $a['org']['orgId'])->where('practitioner_id', $b['practitionerId'])->count())
        ->toBe(0, 'a membership of A is linked to B\'s doctor');
}

/** @return array<string, Closure(array, array, string): array> */
function boundaryLinkOps(): array
{
    $fx = fn () => test()->fx();

    return [
        'membership_locations create naming B\'s branch' => fn (array $a, array $b, string $member) => TenantBoundary::op('membership_locations', 'create',
            ['id' => $id = (string) Str::uuid(), 'membership_id' => $member, 'location_id' => $b['locationId']]),
        'membership_practitioners create naming B\'s doctor' => fn (array $a, array $b, string $member) => TenantBoundary::op('membership_practitioners', 'create',
            ['id' => (string) Str::uuid(), 'membership_id' => $member, 'practitioner_id' => $b['practitionerId']]),
        'membership_locations update re-pointing A\'s link at B\'s branch' => function (array $a, array $b, string $member) use ($fx) {
            $link = $fx()->table('membership_locations')->where('membership_id', $member)->where('location_id', $a['org']['locationId'])->first();

            return TenantBoundary::op('membership_locations', 'update',
                ['id' => $link->id, 'membership_id' => $member, 'location_id' => $b['locationId']], $link->id, (int) $link->rev);
        },
        'membership_practitioners update re-pointing A\'s link at B\'s doctor' => function (array $a, array $b, string $member) use ($fx) {
            $link = $fx()->table('membership_practitioners')->where('membership_id', $member)->where('practitioner_id', $a['practitionerId'])->first();

            return TenantBoundary::op('membership_practitioners', 'update',
                ['id' => $link->id, 'membership_id' => $member, 'practitioner_id' => $b['practitionerId']], $link->id, (int) $link->rev);
        },
        'memberships update to self scope on B\'s doctor' => function (array $a, array $b, string $member) use ($fx) {
            $rev = (int) $fx()->table('memberships')->where('id', $member)->value('rev');

            return TenantBoundary::op('memberships', 'update', ['practitioner_scope' => 'self', 'practitioner_id' => $b['practitionerId']], $member, $rev);
        },
        'memberships create with self scope on B\'s doctor' => fn (array $a, array $b, string $member) => TenantBoundary::op('memberships', 'create', [
            'id' => (string) Str::uuid(), 'user_id' => test()->makeUser('pushed member'), 'org_id' => $a['org']['orgId'], 'role' => 'assistant',
            'location_scope' => 'all', 'practitioner_scope' => 'self', 'practitioner_id' => $b['practitionerId'],
            'pin_hash' => str_repeat('ab', 32), 'pin_salt' => str_repeat('cd', 16), 'is_active' => true, 'display_name' => 'pushed',
        ]),
    ];
}

dataset('boundary link ops', array_map(fn ($name) => [$name], array_keys(boundaryLinkOps())));

test('sync push: a scope link op naming another organization\'s branch or doctor is refused', function (bool $enforced, string $who, string $opName) {
    $b = TenantBoundary::otherOrg();
    $a = TenantBoundary::callerOrg($enforced);
    [$org, $credential, $member] = TenantBoundary::caller($a, $who);

    $op = boundaryLinkOps()[$opName]($a, $b, $member);
    $result = TenantBoundary::push($org, $credential, $op);
    if ($op['entity'] === 'memberships' && $op['action'] === 'create') {
        test()->adoptAddedStaff($op['entity_id']);
    }

    expect($result['status'])->not->toBe('accepted', $opName.' was accepted: '.json_encode($result));
    boundaryNoForeignLinks($a, $b);
})->with('boundary callers')->with('boundary link ops');

/** @return array<string, mixed> a valid POST /api/staff body */
function boundaryStaffBody(array $overrides): array
{
    return array_merge([
        'membership_id' => (string) Str::uuid(), 'user_id' => (string) Str::uuid(), 'display_name' => 'منى',
        'phone' => '+2010'.random_int(10000000, 99999999), 'role' => 'assistant', 'location_scope' => 'all',
        'practitioner_scope' => 'all', 'practitioner_id' => null, 'pin_hash' => str_repeat('ab', 32), 'pin_salt' => str_repeat('cd', 16),
        'locations' => [], 'practitioners' => [],
    ], $overrides);
}

test('POST /api/staff: scopes naming another organization\'s branch or doctor are refused', function (bool $enforced, string $who) {
    $b = TenantBoundary::otherOrg();
    $a = TenantBoundary::callerOrg($enforced);
    [$org, $credential] = TenantBoundary::caller($a, $who);
    $bodies = [
        'listed branch of B' => boundaryStaffBody(['location_scope' => 'listed',
            'locations' => [['id' => (string) Str::uuid(), 'location_id' => $b['locationId']]]]),
        'listed doctor of B' => boundaryStaffBody(['practitioner_scope' => 'listed',
            'practitioners' => [['id' => (string) Str::uuid(), 'practitioner_id' => $b['practitionerId']]]]),
        'self on B\'s doctor' => boundaryStaffBody(['practitioner_scope' => 'self', 'practitioner_id' => $b['practitionerId']]),
    ];

    foreach ($bodies as $name => $body) {
        $response = IdentityHarness::send($org, 'POST', '/api/staff', $body, $credential);
        test()->adoptAddedStaff($body['membership_id'], $body['user_id']);
        expect($response->status())->not->toBe(201, $name.' was created');
        expect($this->fx()->table('memberships')->where('id', $body['membership_id'])->exists())->toBeFalse($name);
    }
    boundaryNoForeignLinks($a, $b);
})->with('boundary callers');

test('POST /api/staff/{membership} and PUT /api/staff/{membership}/practitioner never link another organization\'s branch or doctor', function (bool $enforced, string $who) {
    $b = TenantBoundary::otherOrg();
    $a = TenantBoundary::callerOrg($enforced);
    [$org, $credential] = TenantBoundary::caller($a, $who);
    $target = $this->makeMembership($this->makeUser('target'), $a['org']['orgId'], ['role' => 'assistant']);
    if ($enforced) {
        IdentityHarness::setPassword($a['org']['orgId'], $who === 'owner' ? $a['org']['ownerId'] : $a['staffId'], 'step up password 1');
    }
    $before = (array) $this->fx()->table('memberships')->where('id', $target)->first();

    // Scope keys are not part of this endpoint's contract; whatever it answers, no scope or link changes.
    IdentityHarness::send($org, 'POST', '/api/staff/'.$target, [
        'permissions' => [], 'password' => 'step up password 1', 'location_scope' => 'listed', 'practitioner_scope' => 'self',
        'practitioner_id' => $b['practitionerId'], 'locations' => [['id' => (string) Str::uuid(), 'location_id' => $b['locationId']]],
    ], $credential);
    $practitioner = IdentityHarness::send($org, 'PUT', '/api/staff/'.$target.'/practitioner', ['practitioner_id' => $b['practitionerId']], $credential);

    expect($practitioner->json('ok'))->not->toBeTrue('PUT practitioner accepted B\'s doctor: '.$practitioner->getContent());
    $after = (array) $this->fx()->table('memberships')->where('id', $target)->first();
    expect(array_intersect_key($after, array_flip(['location_scope', 'practitioner_scope', 'practitioner_id'])))
        ->toBe(array_intersect_key($before, array_flip(['location_scope', 'practitioner_scope', 'practitioner_id'])));
    boundaryNoForeignLinks($a, $b);
})->with('boundary callers');

/**
 * A with a link row naming B's branch and doctor on both people's listed
 * scopes — as old data, or any writer above, could leave it.
 *
 * @return array{0: array, 1: array, 2: array, 3: ?array, 4: string}
 */
function boundaryWithForeignLinks(bool $enforced, string $who): array
{
    $b = TenantBoundary::otherOrg();
    $a = TenantBoundary::callerOrg($enforced);
    test()->fx()->table('memberships')->where('id', $a['staffId'])->update(['permissions' => '{staff.manage,cash.close}']);
    TenantBoundary::foreignLinks($a['org']['ownerId'], $b);
    TenantBoundary::foreignLinks($a['staffId'], $b);
    [$org, $credential, $member] = TenantBoundary::caller($a, $who);

    return [$a, $b, $org, $credential, $member];
}

test('SQL: another organization\'s payments, cash closes and day states stay invisible whatever a link row names', function (bool $enforced, string $who) {
    [, $b, , , $member] = boundaryWithForeignLinks($enforced, $who);

    $seen = $this->withMembership($this->asApp(), $member, fn ($db) => [
        'payments' => $db->table('payments')->where('id', $b['paymentId'])->count(),
        'cash_close' => $db->table('cash_close')->where('id', $b['cashCloseId'])->count(),
        'day_state' => $db->table('day_state')->where('id', $b['dayStateId'])->count(),
        'invoices' => $db->table('invoices')->where('id', $b['invoiceId'])->count(),
    ]);

    expect($seen)->toBe(['payments' => 0, 'cash_close' => 0, 'day_state' => 0, 'invoices' => 0]);
})->with('boundary callers');

/** B's row ids by name, for readable failures: which of them appear in $ids. */
function boundaryLeaked(array $b, array $ids, array $extra = []): array
{
    $named = ['B day_state' => $b['dayStateId'], 'B payment' => $b['paymentId'], 'B cash_close' => $b['cashCloseId'],
        'B invoice' => $b['invoiceId'], 'B practitioner' => $b['practitionerId'], 'B patient' => $b['patientId'], ...$extra];

    return array_keys(array_filter($named, fn (string $id) => in_array($id, $ids, true)));
}

test('GET /api/sync/bootstrap hands out none of another organization\'s rows whatever a link row names', function (bool $enforced, string $who) {
    [, $b, $org] = boundaryWithForeignLinks($enforced, $who);

    expect(boundaryLeaked($b, TenantBoundary::bootstrapIds($org)))->toBe([]);
})->with('boundary callers');

/**
 * Ops writing into B's rows, each built when pushed (an update reads the
 * row's current rev first, so one accepted op never makes the next stale).
 *
 * @return array<string, Closure(): array<string, mixed>>
 */
function boundaryWritesIntoB(array $b, array $org, string $member): array
{
    $fx = test()->fx();
    $rev = fn (string $table, string $id) => (int) ($fx->table($table)->where('id', $id)->value('rev') ?? 1);
    $tomorrow = now()->addDay()->toDateString();
    $series = (int) $fx->table('device')->where('id', $org['deviceId'])->value('series');

    return [
        'update B\'s payment' => fn () => TenantBoundary::op('payments', 'update', ['note' => 'changed by A'], $b['paymentId'], $rev('payments', $b['paymentId'])),
        'update B\'s cash close' => fn () => TenantBoundary::op('cash_close', 'update', ['difference_note' => 'changed by A'], $b['cashCloseId'], $rev('cash_close', $b['cashCloseId'])),
        'update B\'s day state' => fn () => TenantBoundary::op('day_state', 'update', ['delay_minutes' => 45], $b['dayStateId'], $rev('day_state', $b['dayStateId'])),
        'create a day state on B\'s branch and doctor' => fn () => TenantBoundary::op('day_state', 'create', [
            'id' => (string) Str::uuid(), 'practitioner_id' => $b['practitionerId'], 'location_id' => $b['locationId'],
            'date' => $tomorrow, 'delay_minutes' => 0, 'is_closed' => false, 'avg_consult_minutes' => null]),
        'create a payment on B\'s branch and invoice' => fn () => TenantBoundary::op('payments', 'create', [
            'id' => (string) Str::uuid(), 'invoice_id' => $b['invoiceId'], 'location_id' => $b['locationId'], 'amount' => 100,
            'method' => 'cash', 'receipt_number' => $series.'-77', 'note' => null, 'after_close' => false, 'created_by' => $member,
            'created_at' => now()->toIso8601String(), 'series' => $series]),
        'create a cash close on B\'s branch' => fn () => TenantBoundary::op('cash_close', 'create', [
            'id' => (string) Str::uuid(), 'location_id' => $b['locationId'], 'date' => $tomorrow, 'total_expected' => 0,
            'total_collected' => 0, 'difference' => 0, 'difference_note' => null, 'closed_by' => $member,
            'closed_at' => now()->toIso8601String(), 'opening_amount' => 0]),
        'delete B\'s payment' => fn () => TenantBoundary::op('payments', 'delete', null, $b['paymentId'], $rev('payments', $b['paymentId'])),
    ];
}

/** Pushes every op of boundaryWritesIntoB one request each; returns [accepted op names, created entity ids]. */
function boundaryPushWritesIntoB(array $b, array $org, ?array $credential, string $member): array
{
    $accepted = [];
    $created = [];
    foreach (boundaryWritesIntoB($b, $org, $member) as $name => $build) {
        $op = $build();
        if ($op['action'] === 'create') {
            $created[$name] = $op['entity_id'];
        }
        if (TenantBoundary::push($org, $credential, $op)['status'] === 'accepted') {
            $accepted[] = $name;
        }
    }

    return [$accepted, $created];
}

test('sync push: another organization\'s payments, cash closes and day states cannot be written', function (bool $enforced, string $who) {
    [, $b, $org, $credential, $member] = boundaryWithForeignLinks($enforced, $who);
    $fx = $this->fx();
    $snapshot = fn () => [
        'payment' => (array) $fx->table('payments')->where('id', $b['paymentId'])->first(),
        'cash_close' => (array) $fx->table('cash_close')->where('id', $b['cashCloseId'])->first(),
        'day_state' => (array) $fx->table('day_state')->where('id', $b['dayStateId'])->first(),
    ];
    $before = $snapshot();

    [$accepted, $created] = boundaryPushWritesIntoB($b, $org, $credential, $member);

    expect($accepted)->toBe([], 'accepted: '.implode('; ', $accepted));
    expect($snapshot())->toBe($before);
    expect($fx->table('day_state')->whereIn('id', $created)->count() + $fx->table('payments')->whereIn('id', $created)->count()
        + $fx->table('cash_close')->whereIn('id', $created)->count())->toBe(0);
})->with('boundary callers');

test('GET /api/sync/pull and the audit log never hand out another organization\'s rows, whatever was pushed', function (bool $enforced, string $who) {
    [$a, $b, $org, $credential, $member] = boundaryWithForeignLinks($enforced, $who);
    $before = $this->fx()->table('payments')->where('id', $b['paymentId'])->first();

    // Only the updates: their accepted ledger rows are what a pull would follow.
    foreach (array_slice(boundaryWritesIntoB($b, $org, $member), 0, 3) as $build) {
        TenantBoundary::push($org, $credential, $build());
    }

    expect(boundaryLeaked($b, TenantBoundary::pullIds($org)))->toBe([]);
    $audit = $this->withMembership($this->asApp(), $a['org']['ownerId'], fn ($db) => $db->table('audit_log')
        ->whereIn('entity_id', [$b['paymentId'], $b['cashCloseId'], $b['dayStateId']])->pluck('before')->filter()->all());
    expect($audit)->toBe([], 'A\'s audit log holds before-images of B\'s rows');
    expect($before)->not->toBeNull();
})->with('boundary callers');
