<?php

use App\Models\Device;
use Illuminate\Support\Str;

/**
 * A clinic's own specialty forms (docs/design-phase-2-4.md, P6):
 * POST /api/forms and POST /api/forms/{template}/archive
 * (App\Http\Controllers\FormsController), publish_form(jsonb) and
 * archive_form(jsonb) (2026_09_12_000095_add_form_publishing.php), the
 * pull of what they write, and a doctor's form choice
 * (practitioners.specialty_id, SyncOpApplier's profile rule).
 */
const PUBLISH_DENTAL_TEMPLATE = '67733c85-fad8-4cde-8a6a-97c5a05464b1';

/** @return array<string, mixed> */
function publishBody(array $overrides = []): array
{
    return array_merge([
        'template_id' => (string) Str::uuid(),
        'definition_id' => (string) Str::uuid(),
        'name' => 'متابعة السكر',
        'schema' => ['version' => 2, 'fields' => [
            ['key' => 'sugar', 'label' => 'السكر الصايم', 'type' => 'number', 'min' => 20, 'max' => 600, 'unit' => 'mg/dL', 'compare' => true],
            ['key' => 'feet', 'label' => 'كشف القدم', 'type' => 'yesno'],
        ]],
    ], $overrides);
}

function publishForm(string $token, array $body)
{
    return test()->withToken($token)->postJson('/api/forms', $body);
}

/** A second device of the same membership's clinic, for pulling. */
function publishSecondDevice(array $credential): string
{
    $deviceId = test()->makeDevice($credential['orgId'], $credential['locationId'], $credential['membershipId']);

    return (new Device(['id' => $deviceId]))->createToken('second-device', ['membership:'.$credential['membershipId']])->plainTextToken;
}

/** A pushed update of a practitioner row, its audit and ledger rows removed after the test. */
function publishPractitionerOp(array $row, string $action, array $changes, int $baseRev): array
{
    test()->cleanupFirst(function () use ($row) {
        test()->fx()->table('audit_log')->where('entity_id', $row['id'])->delete();
        test()->fx()->table('sync_ledger')->where('entity_id', $row['id'])->delete();
    });

    return ['op_id' => (string) Str::uuid(), 'entity' => 'practitioners', 'entity_id' => $row['id'], 'action' => $action,
        'base_rev' => $baseRev, 'payload' => array_merge($row, $changes), 'created_at' => now()->toIso8601String()];
}

test('an owner publishes a new form: the clinic template, version 1 current, an audit row and null-device ledger rows', function () {
    $credential = makeAuthenticatedDevice();
    $body = publishBody();

    $response = publishForm($credential['token'], $body);

    $response->assertCreated();
    expect($response->json('specialty_template'))->toMatchArray([
        'id' => $body['template_id'], 'org_id' => $credential['orgId'], 'name' => 'متابعة السكر',
        'key' => 'clinic_'.str_replace('-', '', $body['template_id']), 'archived_at' => null, 'rev' => 1,
    ]);
    expect($response->json('form_definitions'))->toHaveCount(1);
    expect($response->json('form_definitions.0'))->toMatchArray([
        'id' => $body['definition_id'], 'template_id' => $body['template_id'], 'version' => 1, 'is_current' => true,
    ]);
    expect($response->json('form_definitions.0.schema'))->toEqual($body['schema']);

    $ledger = $this->fx()->table('sync_ledger')->whereIn('entity_id', [$body['template_id'], $body['definition_id']])->get();
    expect($ledger)->toHaveCount(2);
    expect($ledger->pluck('device_id')->unique()->all())->toBe([null]);
    expect($ledger->pluck('org_id')->unique()->all())->toBe([$credential['orgId']]);
    $audit = $this->fx()->table('audit_log')->where('entity_id', $body['definition_id'])->first();
    expect([$audit->entity, $audit->action, $audit->actor_membership_id])->toBe(['form_definitions', 'create', $credential['membershipId']]);
});

test('a new version becomes current, the old one is kept, and a renamed template is pulled again', function () {
    $credential = makeAuthenticatedDevice();
    $first = publishBody();
    publishForm($credential['token'], $first)->assertCreated();
    $second = publishBody(['template_id' => $first['template_id'], 'name' => 'متابعة السكر والضغط']);
    $second['schema']['fields'][] = ['key' => 'bp', 'label' => 'الضغط', 'type' => 'text'];

    $response = publishForm($credential['token'], $second);

    $response->assertCreated();
    expect(collect($response->json('form_definitions'))->map(fn ($row) => [$row['version'], $row['is_current']])->all())
        ->toBe([[1, false], [2, true]]);
    $definitions = $this->fx()->table('form_definitions')->where('template_id', $first['template_id'])->orderBy('version')->get();
    expect($definitions->pluck('is_current')->all())->toBe([false, true]);
    expect($this->fx()->table('specialty_templates')->where('id', $first['template_id'])->value('name'))->toBe('متابعة السكر والضغط');
    // The flip and the rename each reach the other devices.
    expect($this->fx()->table('sync_ledger')->where('entity_id', $first['definition_id'])->pluck('rev')->sort()->values()->all())->toBe([1, 2]);
    expect($this->fx()->table('sync_ledger')->where('entity_id', $first['template_id'])->count())->toBe(2);

    $pulled = collect($this->withToken(publishSecondDevice($credential))->getJson('/api/sync/pull')->assertOk()->json('rows'))
        ->filter(fn ($row) => in_array($row['entity'], ['specialty_templates', 'form_definitions'], true));
    $current = $pulled->where('entity_id', $second['definition_id'])->first();
    expect($current['payload']['schema'])->toEqual($second['schema']);
    expect($pulled->where('entity_id', $first['template_id'])->last()['payload']['name'])->toBe('متابعة السكر والضغط');
});

test('a definition that does not fit, or a key given another type, is refused and writes nothing', function () {
    $credential = makeAuthenticatedDevice();
    $first = publishBody();
    publishForm($credential['token'], $first)->assertCreated();

    $chart = publishBody(['schema' => ['version' => 2, 'fields' => [['key' => 'teeth', 'label' => 'الأسنان', 'type' => 'tooth_chart']]]]);
    $retyped = publishBody(['template_id' => $first['template_id']]);
    $retyped['schema']['fields'][1]['type'] = 'text';
    $empty = publishBody(['schema' => ['version' => 2, 'fields' => []]]);
    $longName = publishBody(['name' => str_repeat('ن', 81)]);

    foreach ([$chart, $retyped, $empty, $longName] as $body) {
        publishForm($credential['token'], $body)->assertStatus(422);
        expect($this->fx()->table('form_definitions')->where('id', $body['definition_id'])->exists())->toBeFalse();
    }
    expect($this->fx()->table('specialty_templates')->where('org_id', $credential['orgId'])->count())->toBe(1);
    expect($this->fx()->table('form_definitions')->where('template_id', $first['template_id'])->count())->toBe(1);
});

test('only an active owner publishes; a system form or another clinic\'s is not_found', function () {
    $assistant = makeAuthenticatedDevice(['role' => 'assistant']);
    $body = publishBody();
    publishForm($assistant['token'], $body)->assertNotFound();
    expect($this->fx()->table('specialty_templates')->where('id', $body['template_id'])->exists())->toBeFalse();

    $owner = makeAuthenticatedDevice();
    $dental = publishBody(['template_id' => PUBLISH_DENTAL_TEMPLATE]);
    publishForm($owner['token'], $dental)->assertNotFound();
    expect($this->fx()->table('form_definitions')->where('template_id', PUBLISH_DENTAL_TEMPLATE)->count())->toBe(1);

    $other = makeAuthenticatedDevice();
    $theirs = publishBody();
    publishForm($other['token'], $theirs)->assertCreated();
    publishForm($owner['token'], publishBody(['template_id' => $theirs['template_id'], 'name' => 'مش بتاعتي']))->assertNotFound();
    expect($this->fx()->table('specialty_templates')->where('id', $theirs['template_id'])->value('name'))->toBe('متابعة السكر');
    $pulled = collect($this->withToken($owner['token'])->getJson('/api/sync/pull')->assertOk()->json('rows'));
    expect($pulled->where('entity_id', $theirs['template_id'])->all())->toBe([]);
});

test('the function refuses a caller with no owner membership even when called directly', function () {
    $assistant = makeAuthenticatedDevice(['role' => 'assistant']);
    $payload = array_merge(publishBody(), ['audit_id' => (string) Str::uuid()]);
    $result = $this->withMembership($this->asApp(), $assistant['membershipId'], fn ($connection) => $connection->selectOne(
        'select publish_form(?::jsonb) as result', [json_encode($payload, JSON_UNESCAPED_UNICODE)]));
    expect(json_decode($result->result, true))->toBe(['ok' => false, 'reason' => 'not_owner']);
    $result = $this->withMembership($this->asApp(), null, fn ($connection) => $connection->selectOne(
        'select publish_form(?::jsonb) as result', [json_encode($payload, JSON_UNESCAPED_UNICODE)]));
    expect(json_decode($result->result, true))->toBe(['ok' => false, 'reason' => 'not_owner']);
});

test('a push naming a template or a definition is refused', function () {
    $credential = makeAuthenticatedDevice();
    $body = publishBody();
    publishForm($credential['token'], $body)->assertCreated();
    $op = ['op_id' => (string) Str::uuid(), 'entity' => 'form_definitions', 'entity_id' => $body['definition_id'], 'action' => 'update',
        'base_rev' => 1, 'payload' => ['id' => $body['definition_id'], 'is_current' => false], 'created_at' => now()->toIso8601String()];

    $response = $this->withToken($credential['token'])->postJson('/api/sync/push', ['ops' => [$op]]);

    $response->assertOk();
    expect($response->json('results.0.status'))->not->toBe('accepted');
    expect($this->fx()->table('form_definitions')->where('id', $body['definition_id'])->value('is_current'))->toBeTrue();
});

test('archiving waits until no doctor fills the form; an archived form is neither published to nor chosen', function () {
    $credential = makeAuthenticatedDevice();
    $body = publishBody();
    publishForm($credential['token'], $body)->assertCreated();
    $practitionerId = $this->makePractitioner($credential['orgId'], $body['template_id'], 'د. منى');

    $this->withToken($credential['token'])->postJson('/api/forms/'.$body['template_id'].'/archive')
        ->assertStatus(409)->assertJson(['error' => 'form_in_use']);
    expect($this->fx()->table('specialty_templates')->where('id', $body['template_id'])->value('archived_at'))->toBeNull();

    $this->fx()->table('practitioners')->where('id', $practitionerId)->update(['specialty_id' => PUBLISH_DENTAL_TEMPLATE]);
    $response = $this->withToken($credential['token'])->postJson('/api/forms/'.$body['template_id'].'/archive');
    $response->assertOk();
    expect($response->json('specialty_template.archived_at'))->not->toBeNull();
    expect($this->fx()->table('sync_ledger')->where('entity_id', $body['template_id'])->count())->toBe(2);
    // Visits already written keep their rows: the definition stays.
    expect($this->fx()->table('form_definitions')->where('id', $body['definition_id'])->exists())->toBeTrue();

    publishForm($credential['token'], publishBody(['template_id' => $body['template_id']]))
        ->assertStatus(409)->assertJson(['error' => 'form_archived']);
    $this->withToken($credential['token'])->postJson('/api/forms/'.$body['template_id'].'/archive')->assertNotFound();

    $row = (array) $this->fx()->table('practitioners')->where('id', $practitionerId)->first();
    $op = publishPractitionerOp($row, 'update', ['specialty_id' => $body['template_id']], $row['rev']);
    $push = $this->withToken($credential['token'])->postJson('/api/sync/push', ['ops' => [$op]]);
    expect($push->json('results.0.reason'))->toBe('practitioner_profile_invalid');
    expect($this->fx()->table('practitioners')->where('id', $practitionerId)->value('specialty_id'))->toBe(PUBLISH_DENTAL_TEMPLATE);
});

test('a doctor\'s form is a system form or the clinic\'s own, the owner\'s choice', function () {
    $credential = makeAuthenticatedDevice();
    $general = $this->makeSpecialtyTemplate(null);
    $practitionerId = $this->makePractitioner($credential['orgId'], $general, 'د. كريم');
    $row = (array) $this->fx()->table('practitioners')->where('id', $practitionerId)->first();

    $push = fn (array $changes, int $rev) => $this->withToken($credential['token'])->postJson('/api/sync/push',
        ['ops' => [publishPractitionerOp($row, 'update', $changes, $rev)]])->json('results.0');

    expect($push(['specialty_id' => PUBLISH_DENTAL_TEMPLATE], 1)['status'])->toBe('accepted');
    $other = makeAuthenticatedDevice();
    $theirs = publishBody();
    publishForm($other['token'], $theirs)->assertCreated();
    expect($push(['specialty_id' => $theirs['template_id']], 2)['reason'])->toBe('practitioner_profile_invalid');
    expect($push(['specialty_id' => 'not-a-uuid'], 2)['reason'])->toBe('practitioner_profile_invalid');
    $ours = publishBody();
    publishForm($credential['token'], $ours)->assertCreated();
    expect($push(['specialty_id' => $ours['template_id']], 2)['status'])->toBe('accepted');
    expect($this->fx()->table('practitioners')->where('id', $practitionerId)->value('specialty_id'))->toBe($ours['template_id']);
});

test('a new device\'s bootstrap brings the clinic\'s own forms, archived ones too, never another clinic\'s', function () {
    $credential = makeAuthenticatedDevice();
    $kept = publishBody();
    $archived = publishBody(['name' => 'نموذج قديم']);
    publishForm($credential['token'], $kept)->assertCreated();
    publishForm($credential['token'], $archived)->assertCreated();
    $this->withToken($credential['token'])->postJson('/api/forms/'.$archived['template_id'].'/archive')->assertOk();
    $other = makeAuthenticatedDevice();
    $theirs = publishBody();
    publishForm($other['token'], $theirs)->assertCreated();

    $rows = collect(drainBootstrap(publishSecondDevice($credential)));

    expect($rows->where('entity', 'specialty_templates')->pluck('entity_id')->sort()->values()->all())
        ->toBe(collect([$kept['template_id'], $archived['template_id']])->sort()->values()->all());
    expect($rows->where('entity', 'form_definitions')->pluck('entity_id')->sort()->values()->all())
        ->toBe(collect([$kept['definition_id'], $archived['definition_id']])->sort()->values()->all());
    expect($rows->firstWhere('entity_id', $kept['definition_id'])['payload']['schema'])->toEqual($kept['schema']);
    bootstrapPull($credential['token'], '16:')->assertOk();
    bootstrapPull($credential['token'], '18:')->assertStatus(422);
});
