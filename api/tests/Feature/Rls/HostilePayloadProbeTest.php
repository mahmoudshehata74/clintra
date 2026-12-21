<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

/**
 * Phase 3 probes (local audit plan 3.4/3.5): what the push and pull
 * endpoints do with hostile values. Each case states the behaviour the
 * server must have.
 */

/** @return array{credential: array, invoiceId: string} */
function probeInvoiceFixture(): array
{
    $test = test();
    $credential = makeAuthenticatedDevice();
    $invoiceId = (string) Str::uuid();
    $test->fx()->table('invoices')->insert([
        'id' => $invoiceId, 'org_id' => $credential['orgId'], 'location_id' => $credential['locationId'], 'number' => 1,
        'issued_year' => 2026, 'series' => 1, 'patient_id' => $test->makePatient($credential['orgId']),
        'practitioner_id' => $test->makePractitioner($credential['orgId'], $test->makeSpecialtyTemplate(null)),
        'visit_id' => null, 'total' => 40000, 'paid' => 0, 'status' => 'unpaid', 'issued_at' => now()->toIso8601String(),
    ]);
    $test->cleanupFirst(function () use ($invoiceId) {
        $fx = test()->fx();
        $paymentIds = $fx->table('payments')->where('invoice_id', $invoiceId)->pluck('id')->all();
        $fx->table('sync_ledger')->whereIn('entity_id', [...$paymentIds, $invoiceId])->delete();
        $fx->table('audit_log')->whereIn('entity_id', [...$paymentIds, $invoiceId])->delete();
        $fx->table('payments')->where('invoice_id', $invoiceId)->delete();
        $fx->table('invoices')->where('id', $invoiceId)->delete();
    });

    return ['credential' => $credential, 'invoiceId' => $invoiceId];
}

test('a payment of zero or less is never recorded', function (int $amount) {
    ['credential' => $credential, 'invoiceId' => $invoiceId] = probeInvoiceFixture();
    $id = (string) Str::uuid();
    $op = ['op_id' => (string) Str::uuid(), 'entity' => 'payments', 'entity_id' => $id, 'action' => 'create', 'payload' => [
        'id' => $id, 'invoice_id' => $invoiceId, 'location_id' => $credential['locationId'], 'amount' => $amount,
        'method' => 'cash', 'receipt_number' => '1', 'series' => 1, 'note' => null, 'after_close' => false,
        'created_by' => $credential['membershipId'], 'created_at' => now()->toIso8601String(),
    ], 'created_at' => now()->toIso8601String()];

    pushOps($credential['token'], [$op])->assertOk()
        ->assertJson(['results' => [['op_id' => $op['op_id'], 'status' => 'rejected', 'reason' => 'payment_amount_invalid']]]);

    expect($this->fx()->table('payments')->where('id', $id)->exists())->toBeFalse();
    // Nor can anything else write one.
    expect(fn () => $this->fx()->table('payments')->insert([...$op['payload'], 'id' => (string) Str::uuid()]))
        ->toThrow(QueryException::class, 'payments_amount_positive');
})->with(['zero' => [0], 'negative' => [-5000]]);

test('a pull cursor that is negative, not a number or past the organization\'s history is refused', function (string $cursor) {
    $credential = makeAuthenticatedDevice();

    $status = $this->withToken($credential['token'])->getJson('/api/sync/pull?cursor='.urlencode($cursor))->status();

    expect($status)->toBeIn([400, 422]);
})->with(['negative' => ['-1'], 'text' => ['abc'], 'huge' => ['99999999999999999999'], 'past history' => ['9000000000']]);
