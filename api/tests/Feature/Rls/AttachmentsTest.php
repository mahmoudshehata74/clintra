<?php

use App\Models\Device;
use Illuminate\Support\Str;
use Tests\Support\IdentityHarness;

/**
 * Attachments (docs/design-phase-2-4.md, P7):
 * 2026_09_12_000096_create_attachments_tables.php, SyncOpApplier's
 * attachment rule, and the file endpoints (AttachmentFileController).
 */
function attachmentBytes(string $kind = 'jpeg', int $size = 2048): string
{
    $head = match ($kind) {
        'jpeg' => "\xFF\xD8\xFF\xE0",
        'png' => "\x89PNG\r\n\x1A\n",
        'pdf' => '%PDF-1.7',
        default => 'GIF89a',
    };

    return $head.random_bytes($size - strlen($head));
}

/** A live support session's token on the fixture's clinic (its own support code and device, as PlatformAdminSupportTest makes one). */
function attachmentSupportToken(array $fixture, bool $includeClinical): string
{
    $test = test();
    $code = $test->makeActivationCode($fixture['orgId'], $fixture['credential']['locationId'], 'CLT-'.Str::random(20),
        ['purpose' => 'support', 'support_hours' => 1, 'include_clinical' => $includeClinical, 'created_by_membership_id' => $fixture['credential']['membershipId']]);
    $id = (string) Str::uuid();
    $test->fx()->table('device')->insert(['id' => $id, 'org_id' => $fixture['orgId'], 'location_id' => $fixture['credential']['locationId'],
        'membership_id' => $fixture['credential']['membershipId'], 'registered_at' => now()->toIso8601String(), 'series' => null,
        'kind' => 'support', 'expires_at' => now()->addHour()->toIso8601String(), 'include_clinical' => $includeClinical,
        'support_admin_name' => 'Test admin', 'support_code_id' => $code]);
    $test->cleanupFirst(function () use ($id) {
        test()->fx()->table('personal_access_tokens')->where('tokenable_id', $id)->delete();
        test()->fx()->table('device')->where('id', $id)->delete();
    });

    return (new Device(['id' => $id]))->createToken('support', ['membership:'.$fixture['credential']['membershipId'], 'support:read-only'],
        now()->addHour())->plainTextToken;
}

/** @return array<string, mixed> */
function attachmentFixture(?array $credential = null): array
{
    $test = test();
    $credential ??= makeAuthenticatedDevice();
    $orgId = $credential['orgId'];
    $test->cleanupFirst(function () use ($orgId) {
        $fx = test()->fx();
        $fx->table('attachment_files')->where('org_id', $orgId)->delete();
        $fx->table('audit_log')->where('org_id', $orgId)->where('entity', 'attachments')->delete();
        $fx->table('sync_ledger')->where('org_id', $orgId)->where('entity', 'attachments')->delete();
        $fx->table('attachments')->where('org_id', $orgId)->delete();
    });

    return ['credential' => $credential, 'orgId' => $orgId, 'patientId' => $test->makePatient($orgId, 'سلمى حسن')];
}

/** The metadata row as the device sends it. */
function attachmentRow(array $fixture, string $bytes, array $overrides = []): array
{
    return array_merge([
        'id' => (string) Str::uuid(),
        'org_id' => $fixture['orgId'],
        'location_id' => $fixture['credential']['locationId'],
        'patient_id' => $fixture['patientId'],
        'visit_id' => null,
        'kind' => 'xray',
        'title' => 'أشعة صدر',
        'taken_on' => '2026-12-20',
        'mime' => 'image/jpeg',
        'size_bytes' => strlen($bytes),
        'sha256' => hash('sha256', $bytes),
        'width' => 2000,
        'height' => 1500,
        'has_thumb' => true,
        'created_by' => $fixture['credential']['membershipId'],
        'created_at' => '2026-12-20T10:00:00.000Z',
        'removed_at' => null,
        'removed_by' => null,
    ], $overrides);
}

function pushAttachment(string $token, array $row, string $action = 'create', ?int $baseRev = null): array
{
    $op = ['op_id' => (string) Str::uuid(), 'entity' => 'attachments', 'entity_id' => $row['id'], 'action' => $action,
        'payload' => $action === 'delete' ? null : $row, 'created_at' => now()->toIso8601String()];
    if ($baseRev !== null) {
        $op['base_rev'] = $baseRev;
    }

    return test()->withToken($token)->postJson('/api/sync/push', ['ops' => [$op]])->assertOk()->json('results.0');
}

function putAttachment(string $token, string $id, string $part, string $bytes)
{
    // call() sends no default headers: the token goes in the server variables.
    return test()->call('PUT', "/api/attachments/{$id}/{$part}", [], [], [], [
        'CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$token,
    ], $bytes);
}

test('the tables are FORCE RLS, the metadata changes only in its five columns, and the bytes are never changed or deleted', function () {
    foreach (['attachments', 'attachment_files'] as $table) {
        $flags = $this->asOwner()->selectOne('SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE relname = ?', [$table]);
        expect([$flags->relrowsecurity, $flags->relforcerowsecurity])->toBe([true, true]);
    }
    $grants = fn (string $table, string $privilege) => collect($this->asOwner()->select(
        "SELECT column_name FROM information_schema.column_privileges WHERE table_name = ? AND grantee = 'clintra_app' AND privilege_type = ?",
        [$table, $privilege]))->pluck('column_name')->sort()->values()->all();
    expect($grants('attachments', 'UPDATE'))->toBe(['kind', 'removed_at', 'removed_by', 'taken_on', 'title']);
    expect($grants('attachment_files', 'UPDATE'))->toBe(['thumb']);
    $tableGrants = fn (string $table) => collect($this->asOwner()->select(
        "SELECT privilege_type FROM information_schema.role_table_grants WHERE table_name = ? AND grantee = 'clintra_app'", [$table]))
        ->pluck('privilege_type')->sort()->values()->all();
    expect($tableGrants('attachments'))->toBe(['INSERT', 'SELECT']);
    expect($tableGrants('attachment_files'))->toBe(['INSERT', 'SELECT']);
});

test('a well-formed attachment is accepted; one that is not is attachment_invalid; none is deleted', function () {
    $fixture = attachmentFixture();
    $bytes = attachmentBytes();
    $row = attachmentRow($fixture, $bytes);
    expect(pushAttachment($fixture['credential']['token'], $row)['status'])->toBe('accepted');

    foreach ([
        ['kind' => 'video'], ['title' => ' '], ['title' => str_repeat('ن', 121)], ['mime' => 'image/gif'],
        ['size_bytes' => 8 * 1024 * 1024 + 1], ['sha256' => 'ABC'], ['width' => 100, 'height' => null], ['taken_on' => 'yesterday'],
    ] as $broken) {
        $result = pushAttachment($fixture['credential']['token'], attachmentRow($fixture, $bytes, $broken));
        expect([$result['status'], $result['reason']])->toBe(['rejected', 'attachment_invalid']);
    }
    $delete = pushAttachment($fixture['credential']['token'], $row, 'delete', 1);
    expect($delete['reason'])->toBe('attachment_immutable');
    // Fixed after the create: the type, size and hash.
    $fixed = pushAttachment($fixture['credential']['token'], array_merge($row, ['size_bytes' => 10]), 'update', 1);
    expect($fixed['status'])->not->toBe('accepted');
    expect($this->fx()->table('attachments')->where('org_id', $fixture['orgId'])->count())->toBe(1);
});

test('a visit named must be the same patient\'s', function () {
    $fixture = attachmentFixture();
    $template = $this->makeSpecialtyTemplate(null);
    $practitioner = $this->makePractitioner($fixture['orgId'], $template);
    $otherPatient = $this->makePatient($fixture['orgId'], 'مريض تاني');
    $visit = $this->makeVisit($fixture['orgId'], $fixture['credential']['locationId'], $practitioner, $otherPatient, $fixture['credential']['membershipId']);
    $result = pushAttachment($fixture['credential']['token'], attachmentRow($fixture, attachmentBytes(), ['visit_id' => $visit]));
    expect($result['reason'])->toBe('attachment_invalid');
});

test('the uploader puts the file and its thumbnail once; size, hash and the type from the bytes are checked', function () {
    $fixture = attachmentFixture();
    $token = $fixture['credential']['token'];
    $bytes = attachmentBytes();
    $row = attachmentRow($fixture, $bytes);
    pushAttachment($token, $row);

    putAttachment($token, $row['id'], 'thumb', attachmentBytes('jpeg', 500))->assertStatus(409)->assertJson(['error' => 'attachment_missing']);
    putAttachment($token, $row['id'], 'file', substr($bytes, 0, -1))->assertStatus(422)->assertJson(['error' => 'attachment_size']);
    $changed = $bytes;
    $changed[100] = $changed[100] === 'a' ? 'b' : 'a';
    putAttachment($token, $row['id'], 'file', $changed)->assertStatus(422)->assertJson(['error' => 'attachment_hash']);

    putAttachment($token, $row['id'], 'file', $bytes)->assertCreated();
    putAttachment($token, $row['id'], 'file', $bytes)->assertOk();
    putAttachment($token, $row['id'], 'thumb', attachmentBytes('png', 500))->assertStatus(415)->assertJson(['error' => 'attachment_type']);
    putAttachment($token, $row['id'], 'thumb', attachmentBytes('jpeg', 61 * 1024))->assertStatus(422);
    $thumb = attachmentBytes('jpeg', 900);
    putAttachment($token, $row['id'], 'thumb', $thumb)->assertOk();
    putAttachment($token, $row['id'], 'thumb', attachmentBytes('jpeg', 900))->assertStatus(409)->assertJson(['error' => 'attachment_exists']);

    $download = $this->withToken($token)->get("/api/attachments/{$row['id']}/file");
    $download->assertOk();
    expect($download->getContent())->toBe($bytes);
    expect($download->headers->get('X-Content-Type-Options'))->toBe('nosniff');
    expect($download->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
    expect($download->headers->get('Content-Disposition'))->toStartWith('attachment');
    expect($download->headers->get('Content-Type'))->toBe('image/jpeg');
    expect($this->withToken($token)->get("/api/attachments/{$row['id']}/thumb")->getContent())->toBe($thumb);
});

test('a file whose type read from its bytes is not its row\'s is refused', function () {
    $fixture = attachmentFixture();
    $bytes = attachmentBytes('gif');
    $row = attachmentRow($fixture, $bytes);
    pushAttachment($fixture['credential']['token'], $row);
    putAttachment($fixture['credential']['token'], $row['id'], 'file', $bytes)->assertStatus(415)->assertJson(['error' => 'attachment_type']);
    $pdf = attachmentBytes('pdf');
    $pdfRow = attachmentRow($fixture, $pdf, ['mime' => 'image/jpeg']);
    pushAttachment($fixture['credential']['token'], $pdfRow);
    putAttachment($fixture['credential']['token'], $pdfRow['id'], 'file', $pdf)->assertStatus(415);
});

test('the clinic\'s quota refuses a file that would pass it, in plain words', function () {
    config(['attachments.quota_bytes' => 3000]);
    $fixture = attachmentFixture();
    $token = $fixture['credential']['token'];
    $first = attachmentBytes('jpeg', 2048);
    $second = attachmentBytes('jpeg', 2048);
    $rowA = attachmentRow($fixture, $first);
    $rowB = attachmentRow($fixture, $second);
    pushAttachment($token, $rowA);
    pushAttachment($token, $rowB);
    putAttachment($token, $rowA['id'], 'file', $first)->assertCreated();
    putAttachment($token, $rowB['id'], 'file', $second)->assertStatus(409)
        ->assertJson(['error' => 'quota_exceeded', 'message' => 'مساحة المرفقات بتاعة العيادة خلصت. كلّم فريق كلينترا']);
});

test('another clinic, another member and a support session cannot reach the bytes', function () {
    $fixture = attachmentFixture();
    $bytes = attachmentBytes();
    $row = attachmentRow($fixture, $bytes);
    pushAttachment($fixture['credential']['token'], $row);
    putAttachment($fixture['credential']['token'], $row['id'], 'file', $bytes)->assertCreated();

    $other = makeAuthenticatedDevice();
    $this->withToken($other['token'])->get("/api/attachments/{$row['id']}/file")->assertNotFound();
    putAttachment($other['token'], $row['id'], 'file', $bytes)->assertNotFound();

    // A second member's device of the same clinic, unenforced: it may send the bytes of a row of its clinic (the
    // PIN-signed person wrote it), but without clinical access it reads none.
    $assistantId = $this->makeMembership($this->makeUser('assistant'), $fixture['orgId'], ['role' => 'assistant']);
    $deviceId = $this->makeDevice($fixture['orgId'], $fixture['credential']['locationId'], $assistantId);
    $assistantToken = (new Device(['id' => $deviceId]))->createToken('assistant-device', ['membership:'.$assistantId])->plainTextToken;
    $this->withToken($assistantToken)->get("/api/attachments/{$row['id']}/file")->assertForbidden();
    putAttachment($assistantToken, $row['id'], 'thumb', attachmentBytes('jpeg', 500))->assertOk();

    $this->withToken(attachmentSupportToken($fixture, true))->get("/api/attachments/{$row['id']}/file")->assertForbidden();
});

test('the uploader reads their own file without clinical access, and the support session gets no title', function () {
    $fixture = attachmentFixture();
    $assistantId = $this->makeMembership($this->makeUser('assistant'), $fixture['orgId'], ['role' => 'assistant']);
    $deviceId = $this->makeDevice($fixture['orgId'], $fixture['credential']['locationId'], $assistantId);
    $token = (new Device(['id' => $deviceId]))->createToken('assistant-device', ['membership:'.$assistantId])->plainTextToken;
    $bytes = attachmentBytes();
    $row = attachmentRow($fixture, $bytes, ['created_by' => $assistantId]);
    expect(pushAttachment($token, $row)['status'])->toBe('accepted');
    putAttachment($token, $row['id'], 'file', $bytes)->assertCreated();
    expect($this->withToken($token)->get("/api/attachments/{$row['id']}/file")->getContent())->toBe($bytes);

    $pulled = collect($this->withToken(attachmentSupportToken($fixture, false))->getJson('/api/sync/pull')->assertOk()->json('rows'))
        ->firstWhere('entity_id', $row['id']);
    expect($pulled['payload']['title'])->toBeNull();
});

test('in an enforced clinic only the uploader or an owner changes or removes an attachment', function () {
    $org = IdentityHarness::org(enforced: true);
    $patient = $this->makePatient($org['orgId'], 'سلمى حسن');
    $fixture = ['credential' => ['locationId' => $org['locationId'], 'membershipId' => $org['ownerId']], 'orgId' => $org['orgId'], 'patientId' => $patient];
    $this->cleanupFirst(function () use ($org) {
        test()->fx()->table('audit_log')->where('org_id', $org['orgId'])->where('entity', 'attachments')->delete();
        test()->fx()->table('sync_ledger')->where('org_id', $org['orgId'])->where('entity', 'attachments')->delete();
        test()->fx()->table('attachments')->where('org_id', $org['orgId'])->delete();
    });
    $deskId = IdentityHarness::member($org, 'assistant', []);
    $desk = IdentityHarness::credential($org, $deskId);
    $other = IdentityHarness::credential($org, IdentityHarness::member($org, 'assistant', []));
    $row = attachmentRow($fixture, attachmentBytes(), ['created_by' => $deskId]);
    $send = function (array $credential, string $action, array $payload, ?int $baseRev = null) use ($org, $row) {
        $op = ['op_id' => (string) Str::uuid(), 'entity' => 'attachments', 'entity_id' => $row['id'], 'action' => $action,
            'payload' => $payload, 'created_at' => now()->toIso8601String()];
        if ($baseRev !== null) $op['base_rev'] = $baseRev;

        return IdentityHarness::send($org, 'POST', '/api/sync/push', ['ops' => [IdentityHarness::signOp($org, $op, $credential)]])->assertOk();
    };

    // The front desk adds one.
    $send($desk, 'create', $row)->assertJsonPath('results.0.status', 'accepted');
    $send($other, 'update', ['title' => 'غيّرته'], 1)->assertJsonPath('results.0.reason', 'permission_denied');
    $send($desk, 'update', ['removed_at' => now()->toIso8601String(), 'removed_by' => $deskId], 1)->assertJsonPath('results.0.status', 'accepted');
    expect($this->fx()->table('attachments')->where('id', $row['id'])->value('removed_by'))->toBe($deskId);
});

test('a new device\'s bootstrap brings the metadata of the window\'s patients\' attachments, never removed ones or bytes', function () {
    $fixture = attachmentFixture();
    $token = $fixture['credential']['token'];
    $template = $this->makeSpecialtyTemplate(null);
    $practitioner = $this->makePractitioner($fixture['orgId'], $template);
    $this->makeVisit($fixture['orgId'], $fixture['credential']['locationId'], $practitioner, $fixture['patientId'], $fixture['credential']['membershipId'],
        ['visit_date' => now()->toDateString()]);
    $kept = attachmentRow($fixture, attachmentBytes());
    $removed = attachmentRow($fixture, attachmentBytes());
    pushAttachment($token, $kept);
    pushAttachment($token, $removed);
    pushAttachment($token, array_merge($removed, ['removed_at' => now()->toIso8601String(), 'removed_by' => $fixture['credential']['membershipId']]), 'update', 1);
    $other = attachmentFixture();
    pushAttachment($other['credential']['token'], attachmentRow($other, attachmentBytes()));

    $rows = collect(drainBootstrap($token))->where('entity', 'attachments');

    expect($rows->pluck('entity_id')->all())->toBe([$kept['id']]);
    expect($rows->first()['payload'])->not->toHaveKey('content');
    bootstrapPull($token, '17:')->assertOk();
    bootstrapPull($token, '20:')->assertStatus(422);
});

/** A raw-body request in an enforced clinic, with the device's and the person's proofs over the bytes. */
function enforcedRaw(array $org, array $credential, string $method, string $uri, string $bytes)
{
    test()->flushHeaders();
    $headers = ['X-Clintra-Device-Proof' => IdentityHarness::deviceProof($org['deviceKey'], $method, $uri, $bytes),
        'X-Clintra-Person-Proof' => IdentityHarness::personProof($credential, $method, $uri, $bytes)];

    return test()->call($method, $uri, [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_AUTHORIZATION' => 'Bearer '.$org['token'], 'HTTP_X_CLINTRA_DEVICE_PROOF' => $headers['X-Clintra-Device-Proof'],
        'HTTP_X_CLINTRA_PERSON_PROOF' => $headers['X-Clintra-Person-Proof']], $bytes);
}

test('in an enforced clinic only who added it sends its bytes, and only an owner or a holder of clinical.view reads them', function () {
    $org = IdentityHarness::org(enforced: true);
    $patient = $this->makePatient($org['orgId'], 'سلمى حسن');
    $fixture = ['credential' => ['locationId' => $org['locationId'], 'membershipId' => $org['ownerId']], 'orgId' => $org['orgId'], 'patientId' => $patient];
    $this->cleanupFirst(function () use ($org) {
        test()->fx()->table('attachment_files')->where('org_id', $org['orgId'])->delete();
        test()->fx()->table('audit_log')->where('org_id', $org['orgId'])->where('entity', 'attachments')->delete();
        test()->fx()->table('sync_ledger')->where('org_id', $org['orgId'])->where('entity', 'attachments')->delete();
        test()->fx()->table('attachments')->where('org_id', $org['orgId'])->delete();
    });
    $deskId = IdentityHarness::member($org, 'assistant', []);
    $desk = IdentityHarness::credential($org, $deskId);
    $other = IdentityHarness::credential($org, IdentityHarness::member($org, 'assistant', []));
    $doctor = IdentityHarness::credential($org, IdentityHarness::member($org, 'practitioner', []));
    $reader = IdentityHarness::credential($org, IdentityHarness::member($org, 'assistant', ['clinical.view']));
    $bytes = attachmentBytes();
    $row = attachmentRow($fixture, $bytes, ['created_by' => $deskId]);
    $op = ['op_id' => (string) Str::uuid(), 'entity' => 'attachments', 'entity_id' => $row['id'], 'action' => 'create',
        'payload' => $row, 'created_at' => now()->toIso8601String()];
    IdentityHarness::send($org, 'POST', '/api/sync/push', ['ops' => [IdentityHarness::signOp($org, $op, $desk)]])
        ->assertJsonPath('results.0.status', 'accepted');

    enforcedRaw($org, $other, 'PUT', "/api/attachments/{$row['id']}/file", $bytes)->assertNotFound();
    enforcedRaw($org, $desk, 'PUT', "/api/attachments/{$row['id']}/file", $bytes)->assertCreated();
    // The uploader reads their own; a doctor without clinical.view does not (the device's rule); a holder of it does.
    expect(enforcedRaw($org, $desk, 'GET', "/api/attachments/{$row['id']}/file", '')->getContent())->toBe($bytes);
    enforcedRaw($org, $doctor, 'GET', "/api/attachments/{$row['id']}/file", '')->assertForbidden();
    expect(enforcedRaw($org, $reader, 'GET', "/api/attachments/{$row['id']}/file", '')->getContent())->toBe($bytes);
});
