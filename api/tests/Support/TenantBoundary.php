<?php

namespace Tests\Support;

use App\Models\Device;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Two organizations for the tenant boundary tests: A (the caller, legacy or
 * enforced) and B (the other clinic, with a branch, a doctor, an invoice, a
 * payment, a cash close and a day state of today). A has an owner and a
 * manager holding staff.manage; both are given listed scopes over A's own
 * branch and doctor so a link row decides what they reach.
 *
 * Fixture rows go in through clintra_fixtures; every row an endpoint writes
 * for either organization is removed before RlsFixtures removes the fixtures.
 */
final class TenantBoundary
{
    /**
     * @return array{orgId: string, locationId: string, ownerId: string, practitionerId: string, patientId: string, invoiceId: string, paymentId: string, cashCloseId: string, dayStateId: string, templateId: string}
     */
    public static function otherOrg(): array
    {
        $t = test();
        $orgId = $t->makeOrganization('boundary-b-'.Str::random(6));
        self::removeAfter($orgId);
        $org = ['orgId' => $orgId, 'locationId' => $t->makeLocation($orgId, 'branch b'),
            'ownerId' => $t->makeMembership($t->makeUser('owner b'), $orgId, ['role' => 'owner'])];
        $templateId = $t->makeSpecialtyTemplate($org['orgId'], 'b-'.Str::random(6));
        $practitionerId = $t->makePractitioner($org['orgId'], $templateId, 'doctor b');
        $patientId = $t->makePatient($org['orgId'], 'patient b');
        $today = now()->toDateString();
        $dayStateId = $t->makeDayState($practitionerId, $org['locationId'], $today);
        $invoiceId = (string) Str::uuid();
        $t->fx()->table('invoices')->insert([
            'id' => $invoiceId, 'org_id' => $org['orgId'], 'location_id' => $org['locationId'], 'number' => 1,
            'issued_year' => (int) now()->format('Y'), 'patient_id' => $patientId, 'practitioner_id' => $practitionerId,
            'visit_id' => null, 'total' => 50000, 'paid' => 20000, 'status' => 'partial',
            'issued_at' => now()->toIso8601String(), 'series' => 1,
        ]);
        $paymentId = (string) Str::uuid();
        $t->fx()->table('payments')->insert([
            'id' => $paymentId, 'invoice_id' => $invoiceId, 'location_id' => $org['locationId'], 'amount' => 20000,
            'method' => 'cash', 'receipt_number' => '1-1', 'note' => 'b note', 'after_close' => false,
            'created_by' => $org['ownerId'], 'created_at' => now()->toIso8601String(), 'series' => 1,
        ]);
        $cashCloseId = (string) Str::uuid();
        $t->fx()->table('cash_close')->insert([
            'id' => $cashCloseId, 'location_id' => $org['locationId'], 'date' => $today, 'total_expected' => 20000,
            'total_collected' => 20000, 'difference' => 0, 'difference_note' => 'b close', 'closed_by' => $org['ownerId'],
            'closed_at' => now()->toIso8601String(), 'opening_amount' => 0,
        ]);

        return [
            'orgId' => $org['orgId'], 'locationId' => $org['locationId'], 'ownerId' => $org['ownerId'],
            'practitionerId' => $practitionerId, 'patientId' => $patientId, 'invoiceId' => $invoiceId,
            'paymentId' => $paymentId, 'cashCloseId' => $cashCloseId, 'dayStateId' => $dayStateId, 'templateId' => $templateId,
        ];
    }

    /**
     * Organization A. `org` is the IdentityHarness shape for the owner's
     * device; `staffOrg` the same shape for the manager's own device (a
     * legacy organization runs every request as the token's membership).
     * Enforced organizations get a person credential for both people.
     *
     * @return array{org: array, staffOrg: array, practitionerId: string, staffId: string, ownerCredential: ?array, staffCredential: ?array}
     */
    public static function callerOrg(bool $enforced): array
    {
        $t = test();
        // Registered before IdentityHarness's own cleanup, which removes the
        // organization's invoices: payments and links go first.
        $orgId = null;
        self::removeAfter($orgId);
        $org = IdentityHarness::org(enforced: $enforced);
        $orgId = $org['orgId'];
        $templateId = $t->makeSpecialtyTemplate($org['orgId'], 'a-'.Str::random(6));
        $practitionerId = $t->makePractitioner($org['orgId'], $templateId, 'doctor a');
        $staffId = IdentityHarness::member($org, 'manager', ['staff.manage'], 'manager'.Str::lower(Str::random(4)), null, [
            'location_scope' => 'listed', 'practitioner_scope' => 'listed',
        ]);
        $t->fx()->table('memberships')->where('id', $org['ownerId'])
            ->update(['location_scope' => 'listed', 'practitioner_scope' => 'listed']);
        foreach ([$org['ownerId'], $staffId] as $membershipId) {
            $t->makeMembershipLocation($membershipId, $org['locationId']);
            self::linkPractitioner($membershipId, $practitionerId);
        }

        $staffDeviceId = $t->makeDevice($org['orgId'], $org['locationId'], $staffId);
        $staffOrg = [...$org, 'deviceId' => $staffDeviceId, 'deviceKey' => null,
            'token' => (new Device(['id' => $staffDeviceId]))->createToken('boundary', ['membership:'.$staffId])->plainTextToken];

        return [
            'org' => $org, 'staffOrg' => $staffOrg, 'practitionerId' => $practitionerId, 'staffId' => $staffId,
            'ownerCredential' => $enforced ? IdentityHarness::credential($org, $org['ownerId']) : null,
            'staffCredential' => $enforced ? IdentityHarness::credential($org, $staffId) : null,
        ];
    }

    public static function linkPractitioner(string $membershipId, string $practitionerId): string
    {
        $id = (string) Str::uuid();
        test()->fx()->table('membership_practitioners')->insert(['id' => $id, 'membership_id' => $membershipId, 'practitioner_id' => $practitionerId]);

        return $id;
    }

    /** A link row as old data or any writer could have left it: membership of A, location or doctor of B. */
    public static function foreignLinks(string $membershipId, array $b): void
    {
        test()->makeMembershipLocation($membershipId, $b['locationId']);
        self::linkPractitioner($membershipId, $b['practitionerId']);
    }

    /**
     * The four callers of the writer tests: who signs (enforced) or whose
     * token it is (legacy), and the membership whose scope the op runs as.
     *
     * @return array{0: array, 1: ?array, 2: string} [the IdentityHarness org to send with, the credential or null, the acting membership]
     */
    public static function caller(array $a, string $who): array
    {
        return match ($who) {
            'owner' => [$a['org'], $a['ownerCredential'], $a['org']['ownerId']],
            'staff' => $a['ownerCredential'] === null
                ? [$a['staffOrg'], null, $a['staffId']]
                : [$a['org'], $a['staffCredential'], $a['staffId']],
        };
    }

    /** @return array<string, mixed> */
    public static function op(string $entity, string $action, ?array $payload, ?string $id = null, ?int $baseRev = null): array
    {
        $id ??= $payload['id'] ?? (string) Str::uuid();
        $op = [
            'op_id' => (string) Str::uuid(), 'entity' => $entity, 'entity_id' => $id, 'action' => $action,
            'payload' => $action === 'delete' ? null : $payload, 'created_at' => now()->toIso8601String(),
        ];

        return $action === 'create' ? $op : [...$op, 'base_rev' => $baseRev ?? 1];
    }

    /** Pushes one op as the caller; returns its result. */
    public static function push(array $org, ?array $credential, array $op): array
    {
        $body = ['ops' => [$credential === null ? $op : IdentityHarness::signOp($org, $op, $credential)]];

        return IdentityHarness::send($org, 'POST', '/api/sync/push', $body)->assertOk()->json('results.0');
    }

    /** Every entity id GET /api/sync/bootstrap hands this device, drained. */
    public static function bootstrapIds(array $org): array
    {
        $ids = [];
        $cursor = null;
        for ($page = 0; $page < 100; $page++) {
            $response = IdentityHarness::send($org, 'GET', '/api/sync/bootstrap'.($cursor === null ? '' : '?cursor='.urlencode($cursor)))->assertOk();
            $ids = [...$ids, ...array_column($response->json('rows'), 'entity_id')];
            if (! $response->json('has_more')) {
                return $ids;
            }
            $cursor = $response->json('cursor');
        }
        throw new \RuntimeException('bootstrap did not finish');
    }

    /** Every entity id and payload id GET /api/sync/pull hands this device from the start, drained. */
    public static function pullIds(array $org): array
    {
        $ids = [];
        $cursor = 0;
        for ($page = 0; $page < 100; $page++) {
            $response = IdentityHarness::send($org, 'GET', '/api/sync/pull?cursor='.$cursor)->assertOk();
            foreach ($response->json('rows') as $row) {
                $ids[] = $row['entity_id'];
                if (is_array($row['payload'] ?? null) && isset($row['payload']['id'])) {
                    $ids[] = $row['payload']['id'];
                }
            }
            if (! $response->json('has_more')) {
                return $ids;
            }
            $cursor = (int) $response->json('cursor');
        }
        throw new \RuntimeException('pull did not finish');
    }

    public static function json(TestResponse $response): string
    {
        return $response->getContent();
    }

    /**
     * Removes what these tests or the endpoints wrote for $orgId, before
     * IdentityHarness::cleanup and RlsFixtures run (registered first, runs first).
     */
    private static function removeAfter(?string &$orgId): void
    {
        test()->cleanupFirst(function () use (&$orgId) {
            if ($orgId === null) {
                return;
            }
            $fx = test()->fx();
            $locationIds = $fx->table('locations')->where('org_id', $orgId)->pluck('id')->all();
            $memberIds = $fx->table('memberships')->where('org_id', $orgId)->pluck('id')->all();
            $practitionerIds = $fx->table('practitioners')->where('org_id', $orgId)->pluck('id')->all();
            $fx->table('sync_ledger')->where('org_id', $orgId)->delete();
            $fx->table('audit_log')->where('org_id', $orgId)->delete();
            $fx->table('payments')->whereIn('location_id', $locationIds)->delete();
            $fx->table('payments')->whereIn('created_by', $memberIds)->delete();
            $fx->table('cash_close')->whereIn('location_id', $locationIds)->delete();
            $fx->table('cash_close')->whereIn('closed_by', $memberIds)->delete();
            $fx->table('day_state')->whereIn('location_id', $locationIds)->delete();
            $fx->table('day_state')->whereIn('practitioner_id', $practitionerIds)->delete();
            $invoiceIds = $fx->table('invoices')->where('org_id', $orgId)->pluck('id')->all();
            $fx->table('payments')->whereIn('invoice_id', $invoiceIds)->delete();
            $fx->table('invoices')->whereIn('id', $invoiceIds)->delete();
            $fx->table('membership_locations')->whereIn('membership_id', $memberIds)->delete();
            $fx->table('membership_locations')->whereIn('location_id', $locationIds)->delete();
            $fx->table('membership_practitioners')->whereIn('membership_id', $memberIds)->delete();
            $fx->table('membership_practitioners')->whereIn('practitioner_id', $practitionerIds)->delete();
            $fx->table('practitioner_locations')->whereIn('practitioner_id', $practitionerIds)->delete();
            $fx->table('practitioner_locations')->whereIn('location_id', $locationIds)->delete();
            $fx->table('memberships')->whereIn('id', $memberIds)->update(['practitioner_id' => null]);
        });
    }
}
