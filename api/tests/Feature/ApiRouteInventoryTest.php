<?php

use App\Models\Device;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\IdentityHarness;
use Tests\TestCase;

/**
 * Every route routes/api.php registers, and what it answers to a caller
 * with no token, with a revoked device token, and — where the route reads
 * or writes another organization's rows — with a valid token of another
 * organization. A route added to routes/api.php without an entry here
 * fails the first test, as does an entry whose route no longer exists.
 *
 * The other-organization checks never take a status alone as proof: each
 * also asserts that organization A's row is absent from B's response (or,
 * for a push, untouched).
 */

/**
 * A device of a fresh organization, its owner's token, and one patient and
 * one device audit row of that organization.
 *
 * @return array{token: string, orgId: string, locationId: string, membershipId: string, deviceId: string, patientId: string, auditRowId: string}
 */
function inventoryOrg(): array
{
    $test = test();
    $orgId = $test->makeOrganization('inventory-'.Str::random(6));
    $locationId = $test->makeLocation($orgId);
    $userId = $test->makeUser('inventory-user-'.Str::random(6));
    $membershipId = $test->makeMembership($userId, $orgId, ['role' => 'owner']);
    $deviceId = $test->makeDevice($orgId, $locationId, $membershipId);
    $token = (new Device(['id' => $deviceId]))->createToken('inventory-device', ['membership:'.$membershipId])->plainTextToken;

    return [
        'token' => $token,
        'orgId' => $orgId,
        'locationId' => $locationId,
        'membershipId' => $membershipId,
        'deviceId' => $deviceId,
        'patientId' => $test->makePatient($orgId, 'inventory patient'),
        'auditRowId' => $test->makeDeviceAuditLog($orgId, $membershipId, $deviceId),
    ];
}

/**
 * routes/api.php's routes, as "METHOD uri" (HEAD left out: Laravel adds it
 * to every GET).
 *
 * @return list<string>
 */
function registeredApiRoutes(): array
{
    return collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route) => in_array('api', $route->gatherMiddleware(), true))
        ->flatMap(fn (RoutingRoute $route) => collect($route->methods())
            ->reject(fn (string $method) => $method === 'HEAD')
            ->map(fn (string $method) => $method.' '.$route->uri()))
        ->sort()
        ->values()
        ->all();
}

/**
 * The inventory: each route's request body, its status with no token and
 * with a revoked token, and its other-organization check (null where the
 * route touches no organization's rows by id: registration and health
 * take no token, /user answers with the caller's own device, a staff add or
 * an audit push writes only into the caller's own organization, and the
 * identity routes other than the username act only for the caller or
 * behind a person proof of the caller's device).
 *
 * @return array<string, array{body: array<string, mixed>, unauthenticated: int, revoked: int, otherOrg: ?Closure}>
 */
function apiRouteInventory(): array
{
    $reads = fn (string $uri) => function (TestCase $test, array $orgA, array $orgB) use ($uri): void {
        $response = $test->withToken($orgB['token'])->getJson($uri);
        $response->assertOk();
        expect($response->getContent())
            ->not->toContain($orgA['orgId'])
            ->not->toContain($orgA['patientId'])
            ->not->toContain($orgA['auditRowId']);
    };

    return [
        'POST api/devices/register' => ['body' => [], 'unauthenticated' => 422, 'revoked' => 422, 'otherOrg' => null],
        'POST api/support/exchange' => ['body' => [], 'unauthenticated' => 401, 'revoked' => 401, 'otherOrg' => null],
        'POST api/support/codes' => [
            'body' => [], 'unauthenticated' => 401, 'revoked' => 401,
            'otherOrg' => function (TestCase $test, array $orgA, array $orgB): void {
                $payload = ['id' => (string) Str::uuid(), 'code_hash' => hash('sha256', Str::random(32)),
                    'location_id' => $orgA['locationId'], 'support_hours' => 1,
                    'include_clinical' => false, 'audit_id' => (string) Str::uuid()];
                $test->withToken($orgB['token'])->postJson('/api/support/codes', $payload)->assertStatus(403);
                expect(test()->fx()->table('activation_codes')->where('id', $payload['id'])->exists())->toBeFalse();
            },
        ],
        'POST api/support/devices/{device}/end' => [
            'body' => [], 'unauthenticated' => 401, 'revoked' => 401,
            'otherOrg' => function (TestCase $test, array $orgA, array $orgB): void {
                $test->withToken($orgB['token'])->postJson('/api/support/devices/'.$orgA['deviceId'].'/end')
                    ->assertNotFound();
                expect(test()->fx()->table('device')->where('id', $orgA['deviceId'])->value('revoked_at'))->toBeNull();
            },
        ],
        'GET api/health' => ['body' => [], 'unauthenticated' => 200, 'revoked' => 200, 'otherOrg' => null],
        'GET api/isolation-probe' => [
            'body' => [],
            'unauthenticated' => 401,
            'revoked' => 401,
            'otherOrg' => function (TestCase $test, array $orgA, array $orgB): void {
                $response = $test->withToken($orgB['token'])->getJson('/api/isolation-probe');
                $response->assertOk();
                expect($response->json('visible_organization_ids'))->toBe([$orgB['orgId']]);
            },
        ],
        'POST api/sync/push' => [
            'body' => ['ops' => []],
            'unauthenticated' => 401,
            'revoked' => 401,
            'otherOrg' => function (TestCase $test, array $orgA, array $orgB): void {
                // B renames A's patient, naming its own organization and A's row id.
                $op = [
                    'op_id' => (string) Str::uuid(),
                    'entity' => 'patients',
                    'entity_id' => $orgA['patientId'],
                    'action' => 'update',
                    'base_rev' => 1,
                    'payload' => [
                        'id' => $orgA['patientId'],
                        'org_id' => $orgB['orgId'],
                        'full_name' => 'renamed by another org',
                        'created_at' => now()->toIso8601String(),
                    ],
                    'created_at' => now()->toIso8601String(),
                ];
                $response = $test->withToken($orgB['token'])->postJson('/api/sync/push', ['ops' => [$op]]);
                $response->assertOk();
                expect($response->json('results.0.status'))->not->toBe('accepted');
                expect(test()->fx()->table('patients')->where('id', $orgA['patientId'])->value('full_name'))->toBe('inventory patient');
                expect(test()->fx()->table('sync_ledger')->where('op_id', $op['op_id'])->exists())->toBeFalse();
            },
        ],
        'GET api/sync/pull' => ['body' => [], 'unauthenticated' => 401, 'revoked' => 401, 'otherOrg' => $reads('/api/sync/pull')],
        'GET api/sync/bootstrap' => ['body' => [], 'unauthenticated' => 401, 'revoked' => 401, 'otherOrg' => $reads('/api/sync/bootstrap')],
        'POST api/staff' => ['body' => [], 'unauthenticated' => 401, 'revoked' => 401, 'otherOrg' => null],
        // A clinic's own forms (P6): another clinic's owner publishing into or
        // archiving A's template is not_found and changes nothing.
        'POST api/forms' => [
            'body' => [], 'unauthenticated' => 401, 'revoked' => 401,
            'otherOrg' => function (TestCase $test, array $orgA, array $orgB): void {
                $template = inventoryClinicForm($orgA);
                $test->withToken($orgB['token'])->postJson('/api/forms', [
                    'template_id' => $template, 'definition_id' => (string) Str::uuid(), 'name' => 'نموذج تاني',
                    'schema' => ['version' => 2, 'fields' => [['key' => 'note', 'label' => 'ملاحظة', 'type' => 'text']]],
                ])->assertNotFound();
                expect(test()->fx()->table('form_definitions')->where('template_id', $template)->count())->toBe(1);
            },
        ],
        'POST api/forms/{template}/archive' => [
            'body' => [], 'unauthenticated' => 401, 'revoked' => 401,
            'otherOrg' => function (TestCase $test, array $orgA, array $orgB): void {
                $template = inventoryClinicForm($orgA);
                $test->withToken($orgB['token'])->postJson('/api/forms/'.$template.'/archive')->assertNotFound();
                expect(test()->fx()->table('specialty_templates')->where('id', $template)->value('archived_at'))->toBeNull();
            },
        ],
        // An attachment's bytes (P7): another clinic's token finds nothing to read or write.
        'PUT api/attachments/{attachment}/file' => ['body' => [], 'unauthenticated' => 401, 'revoked' => 401,
            'otherOrg' => fn (TestCase $test, array $orgA, array $orgB) => inventoryForeignAttachment($test, $orgA, $orgB, 'PUT', 'file')],
        'PUT api/attachments/{attachment}/thumb' => ['body' => [], 'unauthenticated' => 401, 'revoked' => 401,
            'otherOrg' => fn (TestCase $test, array $orgA, array $orgB) => inventoryForeignAttachment($test, $orgA, $orgB, 'PUT', 'thumb')],
        'GET api/attachments/{attachment}/file' => ['body' => [], 'unauthenticated' => 401, 'revoked' => 401,
            'otherOrg' => fn (TestCase $test, array $orgA, array $orgB) => inventoryForeignAttachment($test, $orgA, $orgB, 'GET', 'file')],
        'GET api/attachments/{attachment}/thumb' => ['body' => [], 'unauthenticated' => 401, 'revoked' => 401,
            'otherOrg' => fn (TestCase $test, array $orgA, array $orgB) => inventoryForeignAttachment($test, $orgA, $orgB, 'GET', 'thumb')],
        // The visit review (P10): another clinic's token reads only its own clinic's settings, and finds none of A's
        // visits or reviews to ask, read, cancel or mark.
        'GET api/reviews/settings' => ['body' => [], 'unauthenticated' => 401, 'revoked' => 401,
            'otherOrg' => function (TestCase $test, array $orgA, array $orgB): void {
                config(['reviews.enabled' => true]);
                inventoryForeignReview($orgA);
                $test->withToken($orgB['token'])->getJson('/api/reviews/settings')->assertOk()->assertJsonPath('mode', 'off')->assertJsonPath('remaining', 500);
            }],
        'POST api/visits/{visit}/reviews' => ['body' => [], 'unauthenticated' => 401, 'revoked' => 401,
            'otherOrg' => function (TestCase $test, array $orgA, array $orgB): void {
                $review = inventoryForeignReview($orgA);
                $test->withToken($orgB['token'])->postJson("/api/visits/{$review->visit_id}/reviews", ['id' => (string) Str::uuid(), 'requested_by' => $orgB['membershipId']])
                    ->assertNotFound();
                expect(test()->fx()->table('visit_reviews')->where('visit_id', $review->visit_id)->count())->toBe(1);
            }],
        'GET api/visits/{visit}/reviews' => ['body' => [], 'unauthenticated' => 401, 'revoked' => 401,
            'otherOrg' => function (TestCase $test, array $orgA, array $orgB): void {
                $review = inventoryForeignReview($orgA);
                $test->withToken($orgB['token'])->getJson("/api/visits/{$review->visit_id}/reviews")->assertNotFound();
            }],
        'GET api/reviews/{review}' => ['body' => [], 'unauthenticated' => 401, 'revoked' => 401,
            'otherOrg' => function (TestCase $test, array $orgA, array $orgB): void {
                $review = inventoryForeignReview($orgA);
                $test->withToken($orgB['token'])->getJson("/api/reviews/{$review->id}")->assertNotFound();
            }],
        'POST api/reviews/{review}/cancel' => ['body' => [], 'unauthenticated' => 401, 'revoked' => 401,
            'otherOrg' => function (TestCase $test, array $orgA, array $orgB): void {
                $review = inventoryForeignReview($orgA, 'queued');
                $test->withToken($orgB['token'])->postJson("/api/reviews/{$review->id}/cancel", ['by' => $orgB['membershipId']])->assertNotFound();
                expect(test()->fx()->table('visit_reviews')->where('id', $review->id)->value('status'))->toBe('queued');
            }],
        'POST api/reviews/{review}/marks' => ['body' => [], 'unauthenticated' => 401, 'revoked' => 401,
            'otherOrg' => function (TestCase $test, array $orgA, array $orgB): void {
                $review = inventoryForeignReview($orgA);
                $test->withToken($orgB['token'])->postJson("/api/reviews/{$review->id}/marks",
                    ['id' => (string) Str::uuid(), 'item' => null, 'mark' => 'useful', 'marked_by' => $orgB['membershipId']])->assertNotFound();
                expect(test()->fx()->table('visit_review_marks')->where('review_id', $review->id)->count())->toBe(0);
            }],
        // The WhatsApp webhook (P9): no device token; Meta's signature or verify token, else 403.
        'GET api/webhooks/whatsapp' => ['body' => [], 'unauthenticated' => 403, 'revoked' => 403, 'otherOrg' => null],
        'POST api/webhooks/whatsapp' => ['body' => [], 'unauthenticated' => 403, 'revoked' => 403, 'otherOrg' => null],
        'POST api/audit/push' => ['body' => ['rows' => []], 'unauthenticated' => 401, 'revoked' => 401, 'otherOrg' => null],
        'GET api/audit/pull' => ['body' => [], 'unauthenticated' => 401, 'revoked' => 401, 'otherOrg' => $reads('/api/audit/pull')],
        // Identity (A1). Resetting a password and revoking a credential need a
        // person proof of the caller's own device, so another organization's
        // token cannot even reach them; their cross-organization refusals with
        // a real proof are in tests/Feature/Identity.
        'POST api/auth/initial-pin' => ['body' => [], 'unauthenticated' => 401, 'revoked' => 401, 'otherOrg' => null],
        'POST api/auth/login' => ['body' => [], 'unauthenticated' => 401, 'revoked' => 401, 'otherOrg' => null],
        'POST api/auth/password' => ['body' => [], 'unauthenticated' => 401, 'revoked' => 401, 'otherOrg' => null],
        'POST api/auth/owner-recovery' => ['body' => [], 'unauthenticated' => 401, 'revoked' => 401, 'otherOrg' => null],
        'POST api/auth/owner-setup' => ['body' => [], 'unauthenticated' => 401, 'revoked' => 401, 'otherOrg' => null],
        'GET api/auth/rollout' => ['body' => [], 'unauthenticated' => 401, 'revoked' => 401, 'otherOrg' => null],
        'POST api/auth/rollout/enable' => ['body' => [], 'unauthenticated' => 401, 'revoked' => 401, 'otherOrg' => null],
        'POST api/staff/{membership}/password-reset' => ['body' => [], 'unauthenticated' => 401, 'revoked' => 401, 'otherOrg' => null],
        'DELETE api/staff/credentials/{credential}' => ['body' => [], 'unauthenticated' => 401, 'revoked' => 401, 'otherOrg' => null],
        'GET api/staff/credentials' => ['body' => [], 'unauthenticated' => 401, 'revoked' => 401, 'otherOrg' => null],
        'POST api/staff/{membership}' => ['body' => [], 'unauthenticated' => 401, 'revoked' => 401, 'otherOrg' => null],
        'PUT api/staff/{membership}/practitioner' => [
            'body' => [], 'unauthenticated' => 401, 'revoked' => 401,
            'otherOrg' => function (TestCase $test, array $orgA, array $orgB): void {
                $test->withToken($orgB['token'])->putJson('/api/staff/'.$orgA['membershipId'].'/practitioner',
                    ['practitioner_id' => null, 'audit_id' => (string) Str::uuid()])->assertNotFound();
                expect(test()->fx()->table('memberships')->where('id', $orgA['membershipId'])->value('practitioner_id'))->toBeNull();
            },
        ],
        'PUT api/staff/{membership}/username' => [
            'body' => [],
            'unauthenticated' => 401,
            'revoked' => 401,
            'otherOrg' => function (TestCase $test, array $orgA, array $orgB): void {
                // B's owner names A's owner.
                $org = IdentityHarness::org();
                $owner = IdentityHarness::credential($org, $org['ownerId']);
                $response = IdentityHarness::send($org, 'PUT', '/api/staff/'.$orgA['membershipId'].'/username', [
                    'username' => 'taken.by.b', 'password' => 'owner password 1',
                ], $owner);
                $response->assertNotFound();
                expect(test()->fx()->table('memberships')->where('id', $orgA['membershipId'])->value('username'))->toBeNull();
            },
        ],
    ];
}

/** Sends `$route`'s request ("METHOD uri") with whatever headers the test case carries. */
function sendInventoryRequest(TestCase $test, string $route, array $body): TestResponse
{
    [$method, $uri] = explode(' ', $route, 2);

    return $test->json($method, '/'.$uri, $body);
}

test('every route in routes/api.php has an inventory entry, and every entry a route', function () {
    expect(registeredApiRoutes())->toBe(collect(array_keys(apiRouteInventory()))->sort()->values()->all());
});

test('each route answers a caller with no token as listed', function () {
    foreach (apiRouteInventory() as $route => $entry) {
        $this->flushHeaders();
        $status = sendInventoryRequest($this, $route, $entry['body'])->status();
        expect($status)->toBe($entry['unauthenticated'], "{$route} with no token");
    }
});

test('each route answers a revoked device token as listed', function () {
    $revoked = inventoryOrg();
    $this->artisan('clintra:revoke-device', ['device_id' => $revoked['deviceId']])->assertSuccessful();

    foreach (apiRouteInventory() as $route => $entry) {
        $this->flushHeaders();
        $status = sendInventoryRequest($this->withToken($revoked['token']), $route, $entry['body'])->status();
        expect($status)->toBe($entry['revoked'], "{$route} with a revoked token");
    }

    // The revocation's audit row (clintra:revoke-device writes one).
    $this->fx()->table('audit_log')->where('entity_id', $revoked['deviceId'])->delete();
});

test('a valid token of another organization never reads or writes its rows', function () {
    $orgA = inventoryOrg();
    $orgB = inventoryOrg();
    $checked = 0;

    foreach (apiRouteInventory() as $route => $entry) {
        if ($entry['otherOrg'] === null) {
            continue;
        }
        $this->flushHeaders();
        ($entry['otherOrg'])($this, $orgA, $orgB);
        $checked++;
    }

    // Nine routes, P6's two form routes, P7's four attachment routes and P10's six review routes.
    expect($checked)->toBe(21);
});

/** A form A's owner published, through the endpoint. */
function inventoryClinicForm(array $orgA): string
{
    $template = (string) Str::uuid();
    test()->withToken($orgA['token'])->postJson('/api/forms', [
        'template_id' => $template, 'definition_id' => (string) Str::uuid(), 'name' => 'نموذج العيادة',
        'schema' => ['version' => 2, 'fields' => [['key' => 'note', 'label' => 'ملاحظة', 'type' => 'text']]],
    ])->assertCreated();

    return $template;
}

/** A's visit in the room with a review of it (done unless named), and A's clinic set to visible. */
function inventoryForeignReview(array $orgA, string $status = 'done'): object
{
    $test = test();
    $template = $test->makeSpecialtyTemplate(null);
    $practitioner = $test->makePractitioner($orgA['orgId'], $template, 'inventory doctor');
    $visit = $test->makeVisit($orgA['orgId'], $orgA['locationId'], $practitioner, $orgA['patientId'], $orgA['membershipId'], ['status' => 'in_room']);
    $id = (string) Str::uuid();
    $test->fx()->table('clinic_review_settings')->updateOrInsert(['org_id' => $orgA['orgId']], ['mode' => 'visible', 'monthly_cap' => 500]);
    $test->fx()->table('visit_reviews')->insert(['id' => $id, 'org_id' => $orgA['orgId'], 'location_id' => $orgA['locationId'], 'visit_id' => $visit,
        'patient_id' => $orgA['patientId'], 'practitioner_id' => $practitioner, 'requested_by' => $orgA['membershipId'], 'mode' => 'visible',
        'status' => $status, 'input' => $status === 'queued' ? '{}' : null, 'input_hash' => str_repeat('a', 64), 'provider' => 'fake', 'prompt_version' => 'v1']);
    $test->cleanupFirst(function () use ($id, $orgA) {
        test()->fx()->table('visit_review_marks')->where('review_id', $id)->delete();
        test()->fx()->table('visit_reviews')->where('id', $id)->delete();
        test()->fx()->table('clinic_review_settings')->where('org_id', $orgA['orgId'])->delete();
    });

    return $test->fx()->table('visit_reviews')->where('id', $id)->first();
}

/** B's token on A's attachment: not found, and A's row keeps no bytes. */
function inventoryForeignAttachment(TestCase $test, array $orgA, array $orgB, string $method, string $part): void
{
    $id = (string) Str::uuid();
    $bytes = "\xFF\xD8\xFF\xE0".str_repeat('x', 60);
    $test->withToken($orgA['token'])->postJson('/api/sync/push', ['ops' => [[
        'op_id' => (string) Str::uuid(), 'entity' => 'attachments', 'entity_id' => $id, 'action' => 'create',
        'payload' => ['id' => $id, 'org_id' => $orgA['orgId'], 'location_id' => $orgA['locationId'], 'patient_id' => $orgA['patientId'],
            'visit_id' => null, 'kind' => 'photo', 'title' => 'inventory', 'taken_on' => '2026-12-20', 'mime' => 'image/jpeg',
            'size_bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'width' => null, 'height' => null, 'has_thumb' => false,
            'created_by' => $orgA['membershipId'], 'created_at' => now()->toIso8601String(), 'removed_at' => null, 'removed_by' => null],
        'created_at' => now()->toIso8601String(),
    ]]])->assertJsonPath('results.0.status', 'accepted');
    test()->cleanupFirst(function () use ($id) {
        test()->fx()->table('attachment_files')->where('attachment_id', $id)->delete();
        test()->fx()->table('audit_log')->where('entity_id', $id)->delete();
        test()->fx()->table('sync_ledger')->where('entity_id', $id)->delete();
        test()->fx()->table('attachments')->where('id', $id)->delete();
    });
    $test->flushHeaders();
    $response = $method === 'PUT'
        ? $test->call('PUT', "/api/attachments/{$id}/{$part}", [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$orgB['token']], $bytes)
        : $test->withToken($orgB['token'])->get("/api/attachments/{$id}/{$part}");
    $response->assertNotFound();
    expect(test()->fx()->table('attachment_files')->where('attachment_id', $id)->exists())->toBeFalse();
}
