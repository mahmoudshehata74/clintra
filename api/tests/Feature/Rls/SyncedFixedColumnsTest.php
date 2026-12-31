<?php

use Illuminate\Support\Str;

/**
 * Migration 000088: on every synced table clintra_app updates only the
 * columns devices change (ApplierWritableColumnsTest covers memberships and
 * practitioners). A pushed whole-row update leaves a fixed column alone when
 * it carries the stored value and is refused (column_not_writable) when it
 * would change it; a table with no writable column refuses every update.
 */

/** The whole stored row as a device sends it, with `$changes`. */
function fixedColumnsOp(string $table, array $row, array $changes): array
{
    return [
        'op_id' => (string) Str::uuid(), 'entity' => $table, 'entity_id' => $row['id'], 'action' => 'update',
        'payload' => array_diff_key(array_merge($row, $changes), ['rev' => true]),
        'created_at' => now()->toIso8601String(), 'base_rev' => (int) $row['rev'],
    ];
}

/** Accepted ops leave ledger and audit rows that would block the fixtures' cleanup. */
function fixedColumnsForget(string $entityId): void
{
    test()->cleanupFirst(function () use ($entityId) {
        test()->fx()->table('sync_ledger')->where('entity_id', $entityId)->delete();
        test()->fx()->table('audit_log')->where('entity_id', $entityId)->delete();
    });
}

function fixedColumnsRow(string $table, string $id): array
{
    return (array) test()->fx()->table($table)->where('id', $id)->first();
}

test('every synced table grants clintra_app UPDATE on exactly the columns devices change', function () {
    $migration = require database_path('migrations/2026_09_12_000088_narrow_synced_table_updates.php');
    $writable = (new ReflectionClassConstant($migration, 'WRITABLE'))->getValue();
    // Tables created after 000088 are created with their writable columns (each migration's WRITABLE).
    foreach (['follow_ups' => '2026_09_12_000091_create_follow_ups_table.php',
        'prescription_templates' => '2026_09_12_000092_add_prescription_durations_and_templates.php',
        'patient_clinical_profiles' => '2026_09_12_000093_add_clinical_profiles_and_visit_fields.php',
        'attachments' => '2026_09_12_000096_create_attachments_tables.php',
        'visit_links' => '2026_09_12_000099_add_visit_links.php',
        'turn_settings' => '2026_09_12_000103_add_live_turn.php'] as $table => $file) {
        $writable[$table] = (new ReflectionClassConstant(require database_path('migrations/'.$file), 'WRITABLE'))->getValue();
    }
    // Columns added to a table after 000088 join its grant (each migration's own list).
    $writable['prescription_items'] = [...$writable['prescription_items'], ...(new ReflectionClassConstant(
        require database_path('migrations/2026_09_12_000092_add_prescription_durations_and_templates.php'), 'ITEM_WRITABLE'))->getValue()];
    $writable['patient_clinical_profiles'] = [...$writable['patient_clinical_profiles'], ...(new ReflectionClassConstant(
        require database_path('migrations/2026_09_12_000098_add_visit_reviews.php'), 'PROFILE_WRITABLE'))->getValue()];
    $writable['patients'] = [...$writable['patients'], ...(new ReflectionClassConstant(
        require database_path('migrations/2026_09_12_000099_add_visit_links.php'), 'PATIENT_WRITABLE'))->getValue()];
    foreach ($writable as $table => $columns) {
        $granted = collect($this->asOwner()->select(
            "SELECT column_name FROM information_schema.column_privileges
             WHERE table_schema = 'public' AND table_name = ? AND grantee = 'clintra_app' AND privilege_type = 'UPDATE'", [$table]
        ))->pluck('column_name')->sort()->values()->all();
        $expected = $columns;
        sort($expected);
        expect($granted)->toBe($expected, $table);
        expect($this->asOwner()->select(
            "SELECT 1 FROM information_schema.role_table_grants
             WHERE table_schema = 'public' AND table_name = ? AND grantee = 'clintra_app' AND privilege_type = 'UPDATE'", [$table]
        ))->toBe([], $table);
    }
    // Who recorded a row and when, and the rows a prescription, invoice or payment belongs to, stay fixed.
    foreach (['prescriptions' => ['created_by', 'created_at', 'patient_id', 'visit_id'], 'invoices' => ['patient_id', 'visit_id'],
        'invoice_items' => ['invoice_id'], 'patients' => ['created_at', 'org_id'], 'visits' => ['visit_date', 'practitioner_id', 'location_id'],
        'follow_ups' => ['visit_id', 'patient_id', 'practitioner_id', 'location_id', 'created_by', 'created_at'],
        'prescription_templates' => ['org_id', 'practitioner_id', 'created_by', 'created_at'],
        'patient_clinical_profiles' => ['org_id', 'patient_id'],
        'attachments' => ['org_id', 'location_id', 'patient_id', 'visit_id', 'mime', 'size_bytes', 'sha256', 'width', 'height',
            'has_thumb', 'created_by', 'created_at']] as $table => $fixed) {
        expect(array_intersect($fixed, $writable[$table]))->toBe([], $table);
    }
});

test('a patient update that changes a writable column is accepted and keeps the fixed ones', function () {
    $credential = makeAuthenticatedDevice();
    $row = fixedColumnsRow('patients', $this->makePatient($credential['orgId'], 'منى علي'));
    fixedColumnsForget($row['id']);
    $op = fixedColumnsOp('patients', $row, ['full_name' => 'منى علي حسن']);

    pushOps($credential['token'], [$op])->assertOk()
        ->assertJson(['results' => [['op_id' => $op['op_id'], 'status' => 'accepted', 'rev' => (int) $row['rev'] + 1]]]);
    $stored = fixedColumnsRow('patients', $row['id']);
    expect([$stored['full_name'], $stored['created_at'], $stored['org_id']])->toBe(['منى علي حسن', $row['created_at'], $row['org_id']]);
});

test('a patient update that would backdate created_at is refused and writes nothing', function () {
    $credential = makeAuthenticatedDevice();
    $row = fixedColumnsRow('patients', $this->makePatient($credential['orgId'], 'منى علي'));
    $op = fixedColumnsOp('patients', $row, ['created_at' => '2020-01-01T00:00:00+00:00', 'full_name' => 'اسم آخر']);

    pushOps($credential['token'], [$op])->assertOk()
        ->assertJson(['results' => [['op_id' => $op['op_id'], 'status' => 'rejected', 'reason' => 'column_not_writable']]]);
    $stored = fixedColumnsRow('patients', $row['id']);
    expect([$stored['full_name'], $stored['created_at'], (int) $stored['rev']])->toBe(['منى علي', $row['created_at'], (int) $row['rev']]);
    expect($this->fx()->table('sync_ledger')->where('op_id', $op['op_id'])->exists())->toBeFalse();
});

test('a payment cannot be updated at all, whether the op changes it or not', function (bool $changes) {
    $credential = makeAuthenticatedDevice();
    $patientId = $this->makePatient($credential['orgId']);
    $practitionerId = $this->makePractitioner($credential['orgId'], $this->makeSpecialtyTemplate(null));
    $invoiceId = (string) Str::uuid();
    $paymentId = (string) Str::uuid();
    $this->fx()->table('invoices')->insert([
        'id' => $invoiceId, 'org_id' => $credential['orgId'], 'location_id' => $credential['locationId'], 'number' => 1,
        'issued_year' => 2026, 'series' => 1, 'patient_id' => $patientId, 'practitioner_id' => $practitionerId,
        'visit_id' => null, 'total' => 40000, 'paid' => 10000, 'status' => 'partial', 'issued_at' => now()->toIso8601String(),
    ]);
    $this->fx()->table('payments')->insert([
        'id' => $paymentId, 'invoice_id' => $invoiceId, 'location_id' => $credential['locationId'], 'amount' => 10000,
        'method' => 'cash', 'receipt_number' => '1', 'series' => 1, 'note' => null, 'after_close' => false,
        'created_by' => $credential['membershipId'], 'created_at' => now()->toIso8601String(),
    ]);
    $this->cleanupFirst(function () use ($invoiceId, $paymentId) {
        test()->fx()->table('payments')->where('id', $paymentId)->delete();
        test()->fx()->table('invoices')->where('id', $invoiceId)->delete();
    });
    $row = fixedColumnsRow('payments', $paymentId);
    $op = fixedColumnsOp('payments', $row, $changes ? ['amount' => 1] : []);

    pushOps($credential['token'], [$op])->assertOk()
        ->assertJson(['results' => [['op_id' => $op['op_id'], 'status' => 'rejected', 'reason' => 'column_not_writable']]]);
    expect((int) fixedColumnsRow('payments', $paymentId)['amount'])->toBe(10000);
})->with(['changing the amount' => [true], 'changing nothing' => [false]]);

test('a visit update may not move it to another day; a status change is accepted', function () {
    $credential = makeAuthenticatedDevice();
    $patientId = $this->makePatient($credential['orgId']);
    $practitionerId = $this->makePractitioner($credential['orgId'], $this->makeSpecialtyTemplate(null));
    $visitId = $this->makeVisit($credential['orgId'], $credential['locationId'], $practitionerId, $patientId, $credential['membershipId']);
    $row = fixedColumnsRow('visits', $visitId);
    fixedColumnsForget($visitId);

    $move = fixedColumnsOp('visits', $row, ['visit_date' => '2030-01-01']);
    pushOps($credential['token'], [$move])->assertOk()
        ->assertJson(['results' => [['op_id' => $move['op_id'], 'status' => 'rejected', 'reason' => 'column_not_writable']]]);
    $note = fixedColumnsOp('visits', $row, ['note' => 'ملاحظة']);
    pushOps($credential['token'], [$note])->assertOk()
        ->assertJson(['results' => [['op_id' => $note['op_id'], 'status' => 'accepted']]]);
    expect(fixedColumnsRow('visits', $visitId)['visit_date'])->toBe($row['visit_date']);
});
