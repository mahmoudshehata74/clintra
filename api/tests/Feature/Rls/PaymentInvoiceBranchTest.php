<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

/**
 * A payment belongs to its invoice's branch: the database references the
 * invoice by (id, location_id), and the sync applier refuses a payment
 * recorded at another branch (payment_location_mismatch).
 */

/** @return array{credential: array, otherLocationId: string, invoiceId: string} */
function branchFixture(): array
{
    $test = test();
    $credential = makeAuthenticatedDevice();
    $otherLocationId = $test->makeLocation($credential['orgId'], 'second branch');
    $patientId = $test->makePatient($credential['orgId']);
    $practitionerId = $test->makePractitioner($credential['orgId'], $test->makeSpecialtyTemplate(null));
    $invoiceId = (string) Str::uuid();
    $test->fx()->table('invoices')->insert([
        'id' => $invoiceId, 'org_id' => $credential['orgId'], 'location_id' => $otherLocationId, 'number' => 1,
        'issued_year' => 2026, 'series' => 1, 'patient_id' => $patientId, 'practitioner_id' => $practitionerId,
        'visit_id' => null, 'total' => 40000, 'paid' => 0, 'status' => 'unpaid', 'issued_at' => now()->toIso8601String(),
    ]);
    $test->cleanupFirst(function () use ($invoiceId) {
        $fx = test()->fx();
        $paymentIds = $fx->table('payments')->where('invoice_id', $invoiceId)->pluck('id')->all();
        $fx->table('sync_ledger')->whereIn('entity_id', $paymentIds)->delete();
        $fx->table('audit_log')->whereIn('entity_id', $paymentIds)->delete();
        $fx->table('payments')->where('invoice_id', $invoiceId)->delete();
        $fx->table('invoices')->where('id', $invoiceId)->delete();
    });

    return ['credential' => $credential, 'otherLocationId' => $otherLocationId, 'invoiceId' => $invoiceId];
}

/** @return array<string, mixed> */
function branchPayment(string $invoiceId, string $locationId, string $createdBy): array
{
    return [
        'id' => (string) Str::uuid(), 'invoice_id' => $invoiceId, 'location_id' => $locationId, 'amount' => 10000,
        'method' => 'cash', 'receipt_number' => '1', 'series' => 1, 'note' => null, 'after_close' => false,
        'created_by' => $createdBy, 'created_at' => now()->toIso8601String(),
    ];
}

test('payments reference their invoice by id and branch', function () {
    $definition = $this->asOwner()->selectOne(
        "SELECT pg_get_constraintdef(oid) AS def FROM pg_constraint WHERE conname = 'payments_invoice_id_foreign'"
    )->def;

    expect($definition)->toBe('FOREIGN KEY (invoice_id, location_id) REFERENCES invoices(id, location_id) ON DELETE RESTRICT');
});

test('the database refuses a payment at another branch than its invoice', function () {
    ['credential' => $credential, 'invoiceId' => $invoiceId] = branchFixture();

    expect(fn () => $this->fx()->table('payments')->insert(branchPayment($invoiceId, $credential['locationId'], $credential['membershipId'])))
        ->toThrow(QueryException::class, 'payments_invoice_id_foreign');
});

test('a pushed payment at another branch than its invoice is refused as payment_location_mismatch, and nothing is written', function () {
    ['credential' => $credential, 'invoiceId' => $invoiceId] = branchFixture();
    $payload = branchPayment($invoiceId, $credential['locationId'], $credential['membershipId']);
    $op = ['op_id' => (string) Str::uuid(), 'entity' => 'payments', 'entity_id' => $payload['id'], 'action' => 'create',
        'payload' => $payload, 'created_at' => now()->toIso8601String()];

    pushOps($credential['token'], [$op])->assertOk()
        ->assertJson(['results' => [['op_id' => $op['op_id'], 'status' => 'rejected', 'reason' => 'payment_location_mismatch']]]);

    expect($this->fx()->table('payments')->where('id', $payload['id'])->exists())->toBeFalse();
    expect($this->fx()->table('sync_ledger')->where('op_id', $op['op_id'])->exists())->toBeFalse();
});

test('a payment at its invoice\'s own branch is written', function () {
    ['credential' => $credential, 'otherLocationId' => $otherLocationId, 'invoiceId' => $invoiceId] = branchFixture();

    $this->fx()->table('payments')->insert(branchPayment($invoiceId, $otherLocationId, $credential['membershipId']));

    expect($this->fx()->table('payments')->where('invoice_id', $invoiceId)->count())->toBe(1);
});
