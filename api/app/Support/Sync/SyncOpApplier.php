<?php

namespace App\Support\Sync;

use App\Support\ClinicDay;
use App\Support\Forms\FormSchema;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Applies one pushed sync op, per docs/sync-plan.md's decisions. Each op
 * runs in its own transaction (SyncPushController is the one that
 * sequences ops and enforces the same-entity_id blocking rule between
 * them — this class only ever sees one op at a time and knows nothing
 * about the batch it came from).
 *
 * Every code path here returns a result array
 * (`{op_id, status, rev?, reason?}`) rather than throwing outward for
 * anything a client could plausibly trigger — an *uncaught* exception is
 * exactly the "leak a SQLSTATE or query text" failure mode this class
 * exists to prevent (see api/docs/rls.md's ApplyMembership hardening
 * pass for the same principle applied to authentication).
 */
class SyncOpApplier
{
    /**
     * The proven person of the op being applied (identity A1), set by apply()
     * for that one call and cleared in its finally — never carried from one
     * op or request to the next. Null for an organization that is not
     * enforced, where everything runs exactly as before.
     *
     * @var array{membership_id: string, role: string, permissions: list<string>, credential_id: string, proof: string}|null
     */
    private ?array $identity = null;

    /**
     * $group is every op of the group $op belongs to, in push order, $op
     * included; empty for an op outside a group. Only the correction rule
     * reads it (applyCorrectionRule).
     *
     * @param  array{op_id: string, entity: string, entity_id: string, action: string, payload: ?array, created_at: string, base_rev: ?int}  $op
     *                                                                                                                                            $identity is the person who proved the op, for an enforced
     *                                                                                                                                            organization only (docs/design-identity-permissions.md, 3.6):
     *                                                                                                                                            SyncPushController has already checked the credential, the signature
     *                                                                                                                                            and that the person is active, and set app.membership_id to them, so
     *                                                                                                                                            $membershipId is theirs. With it, the actor column must name that
     *                                                                                                                                            person (`actor_mismatch`), the person's permissions are checked
     *                                                                                                                                            (`permission_denied`), a membership's role, permissions or username
     *                                                                                                                                            never change by sync (`permission_escalation`), and the ledger keeps
     *                                                                                                                                            the credential and the proof.
     * @param  list<array{op_id: string, entity: string, entity_id: string, action: string, payload: ?array, created_at: string, base_rev: ?int}>  $group
     * @param  array{membership_id: string, role: string, permissions: list<string>, credential_id: string, proof: string}|null  $identity
     * @return array{op_id: string, status: string, rev?: int, reason?: string}
     */
    public function apply(array $op, string $membershipId, string $deviceId, array $group = [], ?array $identity = null): array
    {
        // An entity the server does not sync (a stuck device's `users` op,
        // say) is refused here, for this op alone — never by the request's
        // validation, which would fail the whole batch and leave the device's
        // other uploads stuck behind it. Checked before any query: the name
        // never reaches DB::table().
        if (! in_array($op['entity'], SyncableTables::NAMES, true)) {
            return $this->rejected($op, 'unknown_entity');
        }

        // Doctor–branch links are delivered by pull after a platform action;
        // clinic devices cannot create or alter them through sync push.
        if ($op['entity'] === 'practitioner_locations') {
            return $this->rejected($op, 'practitioner_not_editable');
        }

        $this->identity = $identity;

        try {
            return DB::transaction(fn () => $this->applyInTransaction($op, $membershipId, $deviceId, $group === [] ? [$op] : $group));
        } catch (Throwable $e) {
            report($e);

            return $this->failed($op, 'internal_error');
        } finally {
            $this->identity = null;
        }
    }

    /**
     * @param  array{op_id: string, entity: string, entity_id: string, action: string, payload: ?array, created_at: string, base_rev: ?int}  $op
     */
    private function applyInTransaction(array $op, string $membershipId, string $deviceId, array $group): array
    {
        $applied = DB::table('sync_ledger')->where('op_id', $op['op_id'])->first();

        if ($applied !== null) {
            return $this->matchesAppliedOp($op, $applied)
                ? ['op_id' => $op['op_id'], 'status' => 'duplicate']
                : $this->rejected($op, 'op_id_reused');
        }

        $table = $op['entity'];

        if ($table === 'memberships' && $op['action'] === 'update'
            && is_array($op['payload'] ?? null) && array_key_exists('practitioner_id', $op['payload'])) {
            $linked = DB::table('memberships')->where('id', $op['entity_id'])->value('practitioner_id');
            if (! $this->sameValue($op['payload']['practitioner_id'], $linked)) {
                return $this->rejected($op, 'permission_denied');
            }
        }

        if (SyncableTables::isSlotTable($table)) {
            $clockCheck = $this->checkClientClock($op, $deviceId);

            if ($clockCheck !== null) {
                return $clockCheck;
            }
        }

        $currentOrgId = DB::selectOne('select current_org() as id')->id;

        if (SyncableTables::hasDirectOrgId($table)
            && array_key_exists('org_id', $op['payload'] ?? [])
            && $op['payload']['org_id'] !== $currentOrgId) {
            return $this->failed($op, 'org_mismatch');
        }

        if ($op['action'] === 'create' && SyncableTables::hasNumberSeries($table)
            && ! $this->carriesDeviceSeries($op, $deviceId)) {
            return $this->rejected($op, 'series_mismatch');
        }

        if ($this->identity === null) {
            // Not enforced: a memberships op naming username or permissions
            // fails as it did before those columns existed (an unknown
            // column) — sync never writes them.
            if ($table === 'memberships' && $this->namesIdentityColumns($op)) {
                return $this->failed($op, 'internal_error');
            }

            if (! $this->claimsActorInOrg($op, $table, $currentOrgId)) {
                return $this->rejected($op, 'actor_not_in_org');
            }
        } else {
            if (! $this->claimsProvenActor($op, $table, $membershipId)) {
                return $this->rejected($op, 'actor_mismatch');
            }

            $permissionRefusal = $this->permissionRefusal($op, $table);

            if ($permissionRefusal !== null) {
                return $permissionRefusal;
            }
        }

        $formData = $op['payload']['data'] ?? null;
        $specialtyForm = $table === 'visit_form_data' ? $this->specialtyFormOf($op) : null;
        if ($specialtyForm !== null) {
            $specialtyRefusal = $this->specialtyFormRefusal($op, $specialtyForm);
            if ($specialtyRefusal !== null) {
                return $specialtyRefusal;
            }
        } elseif ($table === 'visit_form_data' && is_array($formData) && ! $this->validVitalValues($formData)) {
            return $this->rejected($op, 'invalid_vitals');
        }

        if ($specialtyForm === null && $table === 'visit_form_data' && is_array($formData) && ! $this->validFormText($formData)) {
            return $this->rejected($op, 'invalid_form_value');
        }

        $clinicalProfileRule = $this->applyClinicalProfileRule($op, $table, $currentOrgId, $membershipId);

        if ($clinicalProfileRule !== null) {
            return $clinicalProfileRule;
        }

        $op = $this->withStoredEmptyTitle($op, $table);
        $profileRule = $this->applyProfileRule($op, $table);

        if ($profileRule !== null) {
            return $profileRule;
        }

        $messageRule = $this->applyMessageRule($op, $table);

        if (isset($messageRule['status'])) {
            return $messageRule;
        }

        $op = $messageRule ?? $op;
        $templateRule = $this->applyTemplateRule($op, $table);

        if ($templateRule !== null) {
            return $templateRule;
        }

        $carePlanRule = $this->applyCarePlanRule($op, $table);

        if ($carePlanRule !== null) {
            return $carePlanRule;
        }

        $patientDetailsRule = $this->applyPatientDetailsRule($op, $table);

        if ($patientDetailsRule !== null) {
            return $patientDetailsRule;
        }

        $followUpRule = $this->applyFollowUpRule($op, $table, $currentOrgId, $membershipId);

        if ($followUpRule !== null) {
            return $followUpRule;
        }

        $attachmentRule = $this->applyAttachmentRule($op, $table, $currentOrgId, $membershipId);

        if ($attachmentRule !== null) {
            return $attachmentRule;
        }

        $scheduleRule = $this->applyScheduleRule($op, $table);

        if ($scheduleRule !== null) {
            return $scheduleRule;
        }

        $turnSettingsRule = $this->applyTurnSettingsRule($op, $table, $currentOrgId);

        if ($turnSettingsRule !== null) {
            return $turnSettingsRule;
        }

        $visitLinkRule = $this->applyVisitLinkRule($op, $table, $currentOrgId, $membershipId);

        if ($visitLinkRule !== null) {
            return $visitLinkRule;
        }

        $prescriptionTemplateRule = $this->applyPrescriptionTemplateRule($op, $table);

        if ($prescriptionTemplateRule !== null) {
            return $prescriptionTemplateRule;
        }

        $prescriptionItemRule = $this->applyPrescriptionItemDurationRule($op, $table);

        if ($prescriptionItemRule !== null) {
            return $prescriptionItemRule;
        }

        $paymentBranchRule = $this->applyPaymentBranchRule($op, $table);

        if ($paymentBranchRule !== null) {
            return $paymentBranchRule;
        }

        $invoicePaymentRule = $this->applyInvoicePaymentRule($op, $table);

        if ($invoicePaymentRule !== null) {
            return $invoicePaymentRule;
        }

        $printedLock = $this->applyPrintedLock($op, $table);

        if ($printedLock !== null) {
            return $printedLock;
        }

        $correctionRule = $this->applyCorrectionRule($op, $table, $group, $membershipId);

        if ($correctionRule !== null) {
            return $correctionRule;
        }

        try {
            return match ($op['action']) {
                'create' => $this->applyCreate($op, $table, $membershipId, $deviceId, $currentOrgId),
                'update' => $this->applyUpdate($op, $table, $membershipId, $deviceId, $currentOrgId),
                'delete' => $this->applyDelete($op, $table, $membershipId, $deviceId, $currentOrgId),
            };
        } catch (QueryException $e) {
            // Any constraint violation not already handled by name above
            // (a foreign key pointing at a row that doesn't exist, for
            // instance) is unexpected — a bug for engineering to look at,
            // not a business conflict for the assistant to resolve.
            report($e);

            return $this->failed($op, 'internal_error');
        }
    }

    /**
     * Only for slot-table ops — created_at is never trusted for anything
     * on an edit-conflict table (rev does that job there), so there is
     * nothing to defend for those. Always records the observed skew,
     * whether or not the op is ultimately rejected on it, so a device's
     * clock drifting slowly stays visible (device.clock_skew_ms) even
     * while every individual op still lands inside the valid window.
     *
     * @return array{op_id: string, status: string, reason: string}|null null means the clock passed both checks.
     */
    private function checkClientClock(array $op, string $deviceId): ?array
    {
        $serverNow = now();
        $clientCreatedAt = Carbon::parse($op['created_at']);

        DB::table('device')->where('id', $deviceId)->update([
            'clock_skew_ms' => (int) round($serverNow->diffInMilliseconds($clientCreatedAt, false)),
            'clock_skew_observed_at' => $serverNow->toIso8601String(),
        ]);

        if ($clientCreatedAt->greaterThan($serverNow)) {
            return $this->failed($op, 'future_dated_created_at');
        }

        if ($clientCreatedAt->lessThan($serverNow->copy()->subDays(SyncWindow::DAYS))) {
            return $this->failed($op, 'created_at_outside_window');
        }

        return null;
    }

    private function applyCreate(array $op, string $table, string $membershipId, string $deviceId, string $orgId): array
    {
        $attributes = $this->buildAttributes($op, $table, $membershipId, $deviceId);

        if ($table === 'memberships' && $this->doctorLinkTaken($orgId,
            $attributes['practitioner_id'] ?? null, $attributes['is_active'] ?? true)) {
            return $this->rejected($op, 'doctor_taken');
        }

        try {
            // A caught QueryException leaves Postgres refusing every
            // further statement in the *current* transaction until a
            // ROLLBACK — including the lookups resolveSlotConflict() needs
            // to run next. Wrapping just this insert in its own nested
            // DB::transaction() makes Laravel issue a real SAVEPOINT
            // (transactionLevel() > 1 triggers this automatically) and
            // roll back to it on failure, so the outer transaction stays
            // usable afterward instead of staying aborted.
            DB::transaction(fn () => DB::table($table)->insert($attributes));
        } catch (QueryException $e) {
            $stateReason = $this->stateViolationReason($e);

            if ($stateReason !== null) {
                return $this->rejected($op, $stateReason);
            }

            if (! $this->isUniqueViolation($e)) {
                throw $e;
            }

            if (SyncableTables::isSlotTable($table)) {
                return $this->resolveSlotConflict($op, $table, $attributes);
            }

            // invoices, payments and prescriptions carry a second unique
            // constraint besides the primary key: their number within a
            // device's series. series_mismatch above already refused a create
            // outside the pushing device's own series, so a device that
            // mints only in its own series can never hit this — but if one
            // ever does, the row it collided with is a *different* entity,
            // never "this entity_id already exists".
            if ($this->violatesNumberConstraint($e, $table)) {
                return $this->rejected($op, 'conflict_number_taken');
            }

            // A one-per-parent rule (a visit's one prescription): the row
            // it collided with is another entity holding the same parent.
            $parentReason = $this->parentUniqueReason($e, $table);

            if ($parentReason !== null) {
                return $this->rejected($op, $parentReason);
            }

            // Otherwise the violated constraint is the primary key: the
            // entity_id this "create" names already has a row. That is a
            // conflict, not something to overwrite.
            return $this->rejected($op, 'conflict_already_exists');
        }

        $rev = (int) DB::table($table)->where('id', $op['entity_id'])->value('rev');
        $this->recordAcceptedWrite($op, $table, $rev, $membershipId, $deviceId, $orgId, before: null);

        return ['op_id' => $op['op_id'], 'status' => 'accepted', 'rev' => $rev];
    }

    private function applyUpdate(array $op, string $table, string $membershipId, string $deviceId, string $orgId): array
    {
        $before = DB::table($table)->where('id', $op['entity_id'])->first();

        if ($before !== null && $this->changesNumber($op, $table, $before)) {
            return $this->rejected($op, 'number_immutable');
        }

        if ($table === 'memberships' && $before !== null && $this->invalidPinChange($op, $before)) {
            return $this->rejected($op, 'pin_change_not_allowed');
        }

        if ($table === 'memberships' && $before !== null && $this->removesLastOwner($op, $before, $orgId)) {
            return $this->rejected($op, 'last_owner');
        }

        $attributes = $this->buildAttributes($op, $table, $membershipId, $deviceId);
        unset($attributes['id']);

        $attributes = $this->writableAttributes($table, $op['entity_id'], $attributes);
        // Nothing left to write: every column the op names is fixed (a payment, a membership link), so
        // there is no update a device may make, whether or not the values differ.
        if ($attributes === null || $attributes === []) {
            return $this->rejected($op, 'column_not_writable');
        }

        if ($table === 'memberships' && $before !== null
            && (int) $before->rev === (int) $op['base_rev']
            && $this->doctorLinkTaken($orgId, $attributes['practitioner_id'] ?? $before->practitioner_id,
                $attributes['is_active'] ?? $before->is_active, $op['entity_id'])) {
            return $this->rejected($op, 'doctor_taken');
        }

        try {
            // In its own savepoint, as applyCreate's insert: a trigger's
            // refusal rolls back to it and leaves the transaction usable.
            $updated = DB::transaction(fn () => DB::table($table)
                ->where('id', $op['entity_id'])
                ->where('rev', $op['base_rev'])
                ->update($attributes));
        } catch (QueryException $e) {
            $stateReason = $this->stateViolationReason($e);

            if ($stateReason !== null) {
                return $this->rejected($op, $stateReason);
            }

            throw $e;
        }

        if ($updated === 0) {
            // Either the row doesn't exist at all, or its rev has moved
            // on — both mean "what you thought was true about this row
            // no longer holds," the same edit-conflict family
            // (docs/sync-plan.md's Q5). Never distinguished further: that
            // distinction isn't useful to the client, only the fact that
            // its base_rev assumption was wrong.
            return $this->rejected($op, 'conflict_stale_rev');
        }

        $rev = (int) DB::table($table)->where('id', $op['entity_id'])->value('rev');
        $this->recordAcceptedWrite($op, $table, $rev, $membershipId, $deviceId, $orgId, before: $before);

        return ['op_id' => $op['op_id'], 'status' => 'accepted', 'rev' => $rev];
    }

    /**
     * The payload's columns as the UPDATE writes them. A device sends the
     * whole row it holds; clintra_app may update only some columns of some
     * tables. A column it may not update is dropped when the op carries its
     * stored value — compared by Postgres in the column's own type, so the
     * same instant, uuid or JSON spelled differently is no change — and makes
     * the op unwritable (null) when it would change it. A column the table
     * does not have stays in, and the UPDATE refuses it as before.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>|null
     */
    private function writableAttributes(string $table, string $id, array $attributes): ?array
    {
        if ($attributes === []) {
            return $attributes;
        }

        // By attribute number, so only the table's own columns are checked: a
        // payload key the table lacks never reaches has_column_privilege (it
        // would raise and abort the push's transaction). In a savepoint all the same.
        $fixed = DB::transaction(fn () => DB::select(
            "SELECT a.attname AS name, format_type(a.atttypid, a.atttypmod) AS type
             FROM jsonb_array_elements_text(?::jsonb) AS c(name)
             JOIN pg_attribute a ON a.attrelid = ?::regclass AND a.attname = c.name AND a.attnum > 0 AND NOT a.attisdropped
             WHERE NOT has_column_privilege(a.attrelid, a.attnum, 'UPDATE')",
            [json_encode(array_keys($attributes), JSON_THROW_ON_ERROR), $table],
        ));
        if ($fixed === []) {
            return $attributes;
        }

        $comparisons = [];
        $bindings = [];
        foreach ($fixed as $index => $column) {
            $comparisons[] = '("'.str_replace('"', '""', $column->name).'" IS DISTINCT FROM ?::'.$column->type.") AS c{$index}";
            $value = $attributes[$column->name];
            $bindings[] = is_bool($value) ? ($value ? 'true' : 'false') : $value;
        }
        $bindings[] = $id;

        try {
            // In its own savepoint: a value that cannot even be cast to the
            // column's type is a change, and the transaction stays usable.
            $differs = DB::transaction(fn () => DB::selectOne(
                'SELECT '.implode(', ', $comparisons)." FROM {$table} WHERE id = ?", $bindings));
        } catch (QueryException) {
            return null;
        }

        foreach ($fixed as $index => $column) {
            if ($differs !== null && $differs->{"c{$index}"}) {
                return null;
            }
            unset($attributes[$column->name]);
        }

        return $attributes;
    }

    private function doctorLinkTaken(string $orgId, mixed $practitionerId, mixed $isActive,
        ?string $exceptMembershipId = null): bool
    {
        if (! is_string($practitionerId) || ! Str::isUuid($practitionerId) || $isActive !== true) {
            return false;
        }

        DB::selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?::text,0))',
            ['member_practitioner:'.$orgId.':'.$practitionerId]);
        return DB::table('memberships')->where('org_id', $orgId)
            ->where('practitioner_id', $practitionerId)->where('is_active', true)
            ->when($exceptMembershipId !== null,
                fn ($query) => $query->where('id', '<>', $exceptMembershipId))->exists();
    }

    private function applyDelete(array $op, string $table, string $membershipId, string $deviceId, string $orgId): array
    {
        $before = DB::table($table)->where('id', $op['entity_id'])->first();

        try {
            $deleted = DB::transaction(fn () => DB::table($table)
                ->where('id', $op['entity_id'])
                ->where('rev', $op['base_rev'])
                ->delete());
        } catch (QueryException $e) {
            $stateReason = $this->stateViolationReason($e);

            if ($stateReason !== null) {
                return $this->rejected($op, $stateReason);
            }

            throw $e;
        }

        if ($deleted === 0) {
            return $this->rejected($op, 'conflict_stale_rev');
        }

        $this->recordAcceptedWrite($op, $table, (int) $op['base_rev'], $membershipId, $deviceId, $orgId, before: $before);

        return ['op_id' => $op['op_id'], 'status' => 'accepted', 'rev' => (int) $op['base_rev']];
    }

    /**
     * A "create" that collides with an existing row on a slot's natural
     * key (not the primary key — a genuinely different entity_id) always
     * loses, regardless of `created_at`. This endpoint accepts or rejects
     * the op in front of it — it never mutates a row it wasn't given
     * (see api/docs/rls.md's "The sync push endpoint is accept-or-reject
     * only" for the standing rule and why an earlier version of this
     * method violated it). The brief's "chronologically older wins" is
     * therefore honoured only when the older op happens to arrive first;
     * see docs/sync-plan.md's Q4/Q5 for the accepted cost of that and the
     * exact scenario it gives up.
     */
    private function resolveSlotConflict(array $op, string $table, array $attributes): array
    {
        foreach (SyncableTables::SLOT_CONSTRAINTS[$table] as $columns) {
            $values = [];

            foreach ($columns as $column) {
                if (! array_key_exists($column, $attributes) || $attributes[$column] === null) {
                    continue 2;
                }

                $values[$column] = $attributes[$column];
            }

            if (DB::table($table)->where($values)->exists()) {
                return $this->rejected($op, 'conflict_slot_taken');
            }
        }

        // Every constraint's key had a null component (so none of them
        // should have been able to collide) yet the insert still raised a
        // unique violation — something this method doesn't model. Treat
        // as unexpected rather than guessing.
        return $this->failed($op, 'internal_error');
    }

    /**
     * A create on a numbered table (invoices, payments, prescriptions) must
     * be minted in the pushing device's own series — the guarantee that two devices can
     * never mint the same number (docs/schema.md's v16 additions). The
     * device's series is read through device's own RLS policy (its own org
     * only), so the comparison can never reveal another org's device.
     */
    private function carriesDeviceSeries(array $op, string $deviceId): bool
    {
        $payloadSeries = ($op['payload'] ?? [])['series'] ?? null;

        return is_int($payloadSeries) && $payloadSeries === DeviceSeries::of($deviceId);
    }

    /**
     * A printed number never changes: an update that would alter a
     * numbered row's series or number columns is refused outright. A
     * column the payload leaves out is not a change (the update only ever
     * sets the columns it is given).
     */
    private function changesNumber(array $op, string $table, object $before): bool
    {
        $payload = $op['payload'] ?? [];

        foreach (SyncableTables::NUMBER_COLUMNS[$table] ?? [] as $column) {
            if (array_key_exists($column, $payload) && (string) $payload[$column] !== (string) $before->{$column}) {
                return true;
            }
        }

        return false;
    }

    /**
     * The printed lock (docs/schema.md's v17 additions): once a
     * prescription's printed_at is set, that prescription and its items
     * never change again.
     *
     * - A prescription that is already printed refuses every delete, and
     *   every update that would change any column it names — including
     *   clearing or changing printed_at or diagnosis — as
     *   `prescription_printed`. The push that first sets printed_at finds
     *   the row unprinted and goes through normally.
     * - An update to an already-printed prescription that changes nothing
     *   (a second device re-sending the same print, for instance) is
     *   `accepted` as a no-op: nothing is written — no rev bump, no ledger
     *   or audit row — and the result carries the row's current rev. The
     *   actor column (created_by) is left out of the comparison: it says
     *   who acted, not what the prescription holds, and a no-op writes
     *   nothing, so the stored creator stays.
     * - A prescription_items create, update or delete is refused as
     *   `prescription_printed` when its parent is printed — the parent the
     *   payload names and, for an update or delete, the parent the row
     *   currently has.
     *
     * The parent row is read FOR UPDATE, so an item write and a concurrent
     * first print of the same prescription are serialised: whichever
     * commits second sees the other's result. Every read goes through the
     * table's own RLS policy; a row the caller cannot see is simply not
     * locked here, and the write itself then fails exactly as it would
     * without this check.
     *
     * @return array{op_id: string, status: string, rev?: int, reason?: string}|null null means the op is not affected by the lock.
     */
    private function applyPrintedLock(array $op, string $table): ?array
    {
        if (in_array($table, SyncableTables::PRINTED_LOCK_TABLES, true) && $op['action'] !== 'create') {
            $current = DB::table($table)->where('id', $op['entity_id'])->lockForUpdate()->first();

            if ($current === null || $current->printed_at === null) {
                return null;
            }

            if ($op['action'] === 'delete' || ! $this->leavesRowUnchanged($op, $table, $current)) {
                return $this->rejected($op, 'prescription_printed');
            }

            return ['op_id' => $op['op_id'], 'status' => 'accepted', 'rev' => (int) $current->rev];
        }

        $child = SyncableTables::PRINTED_LOCK_CHILDREN[$table] ?? null;

        if ($child === null) {
            return null;
        }

        [$parentTable, $parentColumn] = $child;
        $parentIds = [];

        if ($op['action'] !== 'delete' && isset(($op['payload'] ?? [])[$parentColumn])) {
            $parentIds[] = $op['payload'][$parentColumn];
        }

        if ($op['action'] !== 'create') {
            $currentParentId = DB::table($table)->where('id', $op['entity_id'])->value($parentColumn);

            if ($currentParentId !== null) {
                $parentIds[] = $currentParentId;
            }
        }

        foreach (array_unique($parentIds) as $parentId) {
            $printedAt = DB::table($parentTable)->where('id', $parentId)->lockForUpdate()->value('printed_at');

            if ($printedAt !== null) {
                return $this->rejected($op, 'prescription_printed');
            }
        }

        return null;
    }

    /**
     * The clinical correction rule (docs/design-clinical-corrections.md,
     * section 3.2): once a visit is completed, its form changes only through
     * a correction — one group of [an empty visit_form_data create, when the
     * visit had no form row], a visit_form_revisions create, and the
     * visit_form_data update it describes — applied whole or not at all
     * (SyncPushController::applyGroup).
     *
     * - visit_form_revisions: create only; an update or delete is
     *   `revision_immutable`. A create is `correction_invalid` unless its
     *   group is exactly that shape — the update of the same row next, with
     *   base_rev = replaced_rev and data = new_data, and before it at most
     *   the empty create of that row — so a correction never carries an
     *   invoice, a payment, a visit status or anything else. It is
     *   `conflict_stale_rev` when the stored row's rev is no longer
     *   replaced_rev (another device's correction got there first), and
     *   `correction_invalid` when the visit is not completed, the previous
     *   data is not the stored row's, the number is not the next one, or the
     *   reason is not 3 to 500 characters. `corrected_by` (or, without it,
     *   the token's membership) must be an active owner of the organization
     *   or the visit's own practitioner's membership, else
     *   `correction_not_allowed`.
     * - visit_form_data on a completed visit, only while
     *   visit_form_data_completed_guard is installed (the design's decision
     *   7: until then an older device still saves a late edit): a delete is
     *   `correction_required`; so is a create carrying any non-empty value,
     *   and an update that changes data without its revision just before it
     *   in the group.
     *
     * The triggers hold the same rules for every writer
     * (stateViolationReason maps their messages); this rule gives the
     * reasons first, before anything is written. Every read goes through the
     * table's own RLS policy: a row or visit the caller cannot see reads as
     * absent, which refuses a revision (`correction_invalid`) and leaves a
     * form write to the write itself.
     *
     * @return array{op_id: string, status: string, reason: string}|null null means the op passes the rule.
     */
    private function applyCorrectionRule(array $op, string $table, array $group, string $membershipId): ?array
    {
        if ($table === 'visit_form_revisions') {
            return $this->applyRevisionRule($op, $group, $membershipId);
        }

        if ($table === 'visit_form_data' && $this->isCompletedGuardInstalled()) {
            return $this->applyCompletedFormRule($op, $group);
        }

        return null;
    }

    /** @return array{op_id: string, status: string, reason: string}|null */
    private function applyRevisionRule(array $op, array $group, string $membershipId): ?array
    {
        if ($op['action'] !== 'create') {
            return $this->rejected($op, 'revision_immutable');
        }

        $payload = $op['payload'] ?? [];
        $formId = $payload['visit_form_data_id'] ?? null;
        $replacedRev = $payload['replaced_rev'] ?? null;

        if (! is_string($formId) || ! Str::isUuid($formId) || ! is_int($replacedRev)
            || ! is_array($payload['previous_data'] ?? null) || ! is_array($payload['new_data'] ?? null)
            || ! $this->isCorrectionReason($payload['reason'] ?? null)
            || ! $this->isCorrectionGroup($op, $group, $formId, $replacedRev, $payload['new_data'])) {
            return $this->rejected($op, 'correction_invalid');
        }

        $form = DB::table('visit_form_data')->where('id', $formId)->lockForUpdate()->first();

        if ($form === null) {
            return $this->rejected($op, 'correction_invalid');
        }

        if ((int) $form->rev !== $replacedRev) {
            return $this->rejected($op, 'conflict_stale_rev');
        }

        $visit = DB::table('visits')->where('id', $form->visit_id)->first();
        $lastNumber = (int) DB::table('visit_form_revisions')->where('visit_form_data_id', $formId)->max('revision_no');

        if ($visit === null || $visit->status !== 'completed'
            || strtolower((string) ($payload['visit_id'] ?? '')) !== strtolower($visit->id)
            || ! $this->sameJson($payload['previous_data'], $form->data)
            || ($payload['revision_no'] ?? null) !== $lastNumber + 1) {
            return $this->rejected($op, 'correction_invalid');
        }

        $correctedBy = $payload['corrected_by'] ?? $membershipId;
        $actor = is_string($correctedBy) && Str::isUuid($correctedBy)
            ? DB::table('memberships')->where('id', $correctedBy)->where('is_active', true)->first()
            : null;

        if ($actor === null || ! ($actor->role === 'owner' || $actor->practitioner_id === $visit->practitioner_id)) {
            return $this->rejected($op, 'correction_not_allowed');
        }

        return null;
    }

    /**
     * Whether a revision's group is a correction and nothing else: at most
     * the empty create of its form row before it, then itself, then the
     * update of that row naming replaced_rev as base_rev and new_data as
     * data, and no other op.
     */
    private function isCorrectionGroup(array $op, array $group, string $formId, int $replacedRev, array $newData): bool
    {
        $index = array_search($op['op_id'], array_column($group, 'op_id'), true);

        if ($index === false || $index > 1 || count($group) !== $index + 2) {
            return false;
        }

        if ($index === 1) {
            $create = $group[0];

            if ($create['entity'] !== 'visit_form_data' || $create['action'] !== 'create'
                || strtolower($create['entity_id']) !== strtolower($formId)
                || $this->hasFilledValue($create['payload']['data'] ?? null)) {
                return false;
            }
        }

        $next = $group[$index + 1];
        $data = $next['payload']['data'] ?? null;

        return $next['entity'] === 'visit_form_data' && $next['action'] === 'update'
            && strtolower($next['entity_id']) === strtolower($formId)
            && $next['base_rev'] === $replacedRev
            && is_array($data) && $this->sameJson($data, $newData);
    }

    /** @return array{op_id: string, status: string, reason: string}|null */
    private function applyCompletedFormRule(array $op, array $group): ?array
    {
        $payload = $op['payload'] ?? [];
        $stored = $op['action'] === 'create' ? null : DB::table('visit_form_data')->where('id', $op['entity_id'])->first();
        $visitIds = array_values(array_filter(
            [$op['action'] === 'delete' ? null : ($payload['visit_id'] ?? null), $stored?->visit_id],
            fn ($id) => is_string($id) && Str::isUuid($id),
        ));

        if ($visitIds === [] || ! DB::table('visits')->whereIn('id', $visitIds)->where('status', 'completed')->exists()) {
            return null;
        }

        if ($op['action'] === 'delete') {
            return $this->rejected($op, 'correction_required');
        }

        if ($op['action'] === 'create') {
            return $this->hasFilledValue($payload['data'] ?? null) ? $this->rejected($op, 'correction_required') : null;
        }

        if ($stored === null || ! array_key_exists('data', $payload) || $this->sameJson($payload['data'], $stored->data)) {
            return null;
        }

        $index = array_search($op['op_id'], array_column($group, 'op_id'), true);
        $revision = $index === false || $index === 0 ? null : $group[$index - 1];
        $revisionPayload = $revision['payload'] ?? [];

        $isCorrected = $revision !== null
            && $revision['entity'] === 'visit_form_revisions' && $revision['action'] === 'create'
            && strtolower((string) ($revisionPayload['visit_form_data_id'] ?? '')) === strtolower($op['entity_id'])
            && ($revisionPayload['replaced_rev'] ?? null) === $op['base_rev']
            && is_array($payload['data']) && is_array($revisionPayload['new_data'] ?? null)
            && $this->sameJson($payload['data'], $revisionPayload['new_data']);

        return $isCorrected ? null : $this->rejected($op, 'correction_required');
    }

    /** A correction's reason: a string of 3 to 500 characters, as stored (trimmed). */
    private function isCorrectionReason(mixed $reason): bool
    {
        return is_string($reason) && $reason === trim($reason)
            && mb_strlen($reason) >= 3 && mb_strlen($reason) <= 500;
    }

    /**
     * Whether a form's values hold any text, as the guard trigger reads them
     * (a value other than ''). A pushed "" arrives as null
     * (ConvertEmptyStringsToNull), which is as empty as "".
     */
    private function hasFilledValue(mixed $data): bool
    {
        if (! is_array($data)) {
            return $data !== null;
        }

        foreach ($data as $value) {
            if ($value !== null && $value !== '') {
                return true;
            }
        }

        return false;
    }

    /** Two jsonb values compared as Postgres compares them (key order and spacing aside). */
    private function sameJson(mixed $incoming, mixed $stored): bool
    {
        $encode = fn (mixed $value) => is_string($value) ? $value : json_encode($value);

        return (bool) DB::selectOne('select ?::jsonb = ?::jsonb as same', [$encode($incoming), $encode($stored)])->same;
    }

    /** Read for each visit_form_data op, never cached: the second migration can land between two requests. */
    private function isCompletedGuardInstalled(): bool
    {
        return (bool) DB::selectOne(<<<'SQL'
            select exists (
                select 1 from pg_trigger
                where tgname = 'visit_form_data_completed_guard'
                  and tgrelid = 'visit_form_data'::regclass and not tgisinternal
            ) as installed
            SQL)->installed;
    }

    /**
     * A payment's amount is above zero, and it is recorded at its invoice's
     * branch (payments reference invoices by id and location_id). Refused
     * here by name; the database constraints would otherwise end each as an
     * unexpected failure.
     */
    private function applyPaymentBranchRule(array $op, string $table): ?array
    {
        $payload = $op['payload'] ?? [];

        // A payment's amount is a whole number of piastres above zero; the app
        // records no refunds (payments_amount_positive).
        if ($table === 'payments' && $op['action'] !== 'delete' && array_key_exists('amount', $payload)
            && (! is_int($payload['amount']) || $payload['amount'] <= 0)) {
            return $this->rejected($op, 'payment_amount_invalid');
        }

        if ($table !== 'payments' || $op['action'] === 'delete'
            || ! is_string($payload['invoice_id'] ?? null) || ! is_string($payload['location_id'] ?? null)
            || ! Str::isUuid($payload['invoice_id']) || ! Str::isUuid($payload['location_id'])) {
            return null;
        }

        $invoiceLocation = DB::table('invoices')->where('id', $payload['invoice_id'])->value('location_id');

        if ($invoiceLocation !== null && strtolower($invoiceLocation) !== strtolower($payload['location_id'])) {
            return $this->rejected($op, 'payment_location_mismatch');
        }

        return null;
    }

    /**
     * Invoice item editing (docs/schema.md's "Invoice item editing"): what an
     * invoice bills changes only while it has no payment.
     *
     * - An invoice_items create, update or delete is refused as
     *   `invoice_has_payment` when its invoice has a payment — the invoice
     *   the payload names and, for an update or delete, the one the row has
     *   now.
     * - An invoices update that changes `total` is refused the same way. A
     *   payment's own update of the invoice (paid and status, db/payments.ts)
     *   leaves the total as it is and goes through.
     *
     * Payments are read through their own policy, so another organization's
     * invoice never reads as paid: an op naming one is left to the write
     * itself, which RLS refuses. The push request holds the organization's
     * sync lock (SyncSeqLock), so no payment of this organization commits
     * between this check and the write.
     *
     * @return array{op_id: string, status: string, reason: string}|null null means the op is not affected by the rule.
     */
    private function applyInvoicePaymentRule(array $op, string $table): ?array
    {
        $payload = $op['payload'] ?? [];
        $invoiceIds = [];

        if ($table === 'invoices') {
            if ($op['action'] !== 'update' || ! array_key_exists('total', $payload)) {
                return null;
            }

            $storedTotal = DB::table('invoices')->where('id', $op['entity_id'])->value('total');

            if ($storedTotal === null || (string) $storedTotal === (string) $payload['total']) {
                return null;
            }

            $invoiceIds[] = $op['entity_id'];
        } elseif ($table === 'invoice_items') {
            if ($op['action'] !== 'delete' && isset($payload['invoice_id'])) {
                $invoiceIds[] = $payload['invoice_id'];
            }

            if ($op['action'] !== 'create') {
                $currentInvoiceId = DB::table('invoice_items')->where('id', $op['entity_id'])->value('invoice_id');

                if ($currentInvoiceId !== null) {
                    $invoiceIds[] = $currentInvoiceId;
                }
            }
        }

        if ($invoiceIds === [] || ! DB::table('payments')->whereIn('invoice_id', array_unique($invoiceIds))->exists()) {
            return null;
        }

        return $this->rejected($op, 'invoice_has_payment');
    }

    /**
     * The practitioner profile rule (docs/schema.md's v18 additions):
     * practitioners are created only by provisioning, so a pushed create or
     * delete is refused as `practitioner_not_editable`, and an update may
     * change only full_name, title and syndicate_number — any other column
     * the payload names with a value different from the stored one is
     * refused the same way (a column carried unchanged, as a device's whole
     * row is, is fine). The profile itself is validated as the device
     * validates it: full_name is not empty once trimmed, title is a string
     * ("" is no title; the column is NOT NULL — see withStoredEmptyTitle),
     * and syndicate_number is null or at most 50 characters
     * (`practitioner_profile_invalid`).
     *
     * Who may edit — the owner — is enforced on the device only, like every
     * other settings write (api/docs/rls.md's "Practitioners"). The row is
     * read through practitioners' own policy; one the caller cannot see is
     * left to the update itself, which then matches nothing
     * (`conflict_stale_rev`).
     *
     * @return array{op_id: string, status: string, reason: string}|null null means the op is not affected by the rule.
     */
    private function applyProfileRule(array $op, string $table): ?array
    {
        $editable = SyncableTables::PROFILE_ONLY_COLUMNS[$table] ?? null;

        if ($editable === null) {
            return null;
        }

        if ($op['action'] !== 'update') {
            return $this->rejected($op, 'practitioner_not_editable');
        }

        $payload = $op['payload'] ?? [];
        $current = DB::table($table)->where('id', $op['entity_id'])->first();

        if ($current !== null) {
            foreach ($payload as $column => $incoming) {
                if ($column === 'id' || $column === 'rev' || in_array($column, $editable, true)) {
                    continue;
                }

                if (! property_exists($current, $column) || ! $this->sameValue($incoming, $current->{$column})) {
                    return $this->rejected($op, 'practitioner_not_editable');
                }
            }
        }

        $isValid = (! array_key_exists('full_name', $payload)
                || (is_string($payload['full_name']) && trim($payload['full_name']) !== ''))
            && (! array_key_exists('title', $payload) || is_string($payload['title']))
            && (($payload['syndicate_number'] ?? null) === null
                || (is_string($payload['syndicate_number']) && mb_strlen($payload['syndicate_number']) <= 50));

        if (! $isValid) {
            return $this->rejected($op, 'practitioner_profile_invalid');
        }

        // Which specialty form the doctor fills (docs/design-phase-2-4.md, P6): a system template or the
        // clinic's own, read through specialty_templates' own policy, never an archived one; in an enforced
        // clinic the owner's choice.
        if ($table === 'practitioners' && array_key_exists('specialty_id', $payload)
            && ($current === null || ! $this->sameValue($payload['specialty_id'], $current->specialty_id))) {
            $specialty = $payload['specialty_id'];
            if (! is_string($specialty) || ! Str::isUuid($specialty)
                || ! DB::table('specialty_templates')->where('id', $specialty)->whereNull('archived_at')->exists()) {
                return $this->rejected($op, 'practitioner_profile_invalid');
            }
            if ($this->identity !== null && $this->identity['role'] !== 'owner') {
                return $this->rejected($op, 'permission_denied');
            }
        }

        return null;
    }

    /**
     * The message rule (docs/schema.md's v19 additions): a message is written
     * once, when the device opens WhatsApp or SMS for it, and only
     * `marked_sent_at` may change afterwards (SyncableTables::APPEND_ONLY_COLUMNS).
     *
     * - A delete is refused as `message_immutable`: messages are never deleted.
     * - An update whose payload names any other column with a value different
     *   from the stored one is refused as `message_immutable` (a column
     *   carried unchanged, as a device's whole row is, is fine; timestamps
     *   compare as instants; the actor column is left out of the comparison,
     *   as in leavesRowUnchanged, since an update never writes it). An
     *   accepted update is narrowed to the allowed
     *   columns, so it writes `marked_sent_at` and nothing else — not even the
     *   actor column, which stays the creator's (buildAttributes).
     *   `marked_sent_at` must be null or a timestamp (`message_invalid`).
     * - A create is validated as the device validates it (`message_invalid`):
     *   a known template key, a channel of whatsapp or sms, an E.164 phone, a
     *   timestamp attempted_at, and a body that is a string not empty once
     *   trimmed. The request pipeline delivers a pushed "" as null (Laravel's
     *   global ConvertEmptyStringsToNull middleware), so an empty body arrives
     *   as null and is refused here — never stored, and never left to the NOT
     *   NULL column to surface as an internal_error.
     *
     * The row is read through messages' own policy; one the caller cannot see
     * is left to the update itself, which then matches nothing
     * (`conflict_stale_rev`).
     *
     * @return array<string, mixed>|null null when the op is not a message op;
     *                                   a result (it carries `status`) when it is refused;
     *                                   otherwise the op to apply, narrowed for an update.
     */
    private function applyMessageRule(array $op, string $table): ?array
    {
        $editable = SyncableTables::APPEND_ONLY_COLUMNS[$table] ?? null;

        if ($editable === null) {
            return null;
        }

        if ($op['action'] === 'delete') {
            return $this->rejected($op, 'message_immutable');
        }

        $payload = $op['payload'] ?? [];

        if ($op['action'] === 'create') {
            return $this->isValidMessage($payload) ? $op : $this->rejected($op, 'message_invalid');
        }

        $current = DB::table($table)->where('id', $op['entity_id'])->first();
        $actorColumn = SyncableTables::actorColumn($table);

        if ($current !== null) {
            foreach ($payload as $column => $incoming) {
                if ($column === 'id' || $column === 'rev' || $column === $actorColumn || in_array($column, $editable, true)) {
                    continue;
                }

                if (! property_exists($current, $column) || ! $this->sameColumnValue($column, $incoming, $current->{$column})) {
                    return $this->rejected($op, 'message_immutable');
                }
            }
        }

        $markedSentAt = $payload['marked_sent_at'] ?? null;

        if ($markedSentAt !== null && ! $this->isTimestamp($markedSentAt)) {
            return $this->rejected($op, 'message_invalid');
        }

        $op['payload'] = array_intersect_key($payload, array_flip($editable));

        return $op;
    }

    /** @param  array<string, mixed>  $payload */
    private function isValidMessage(array $payload): bool
    {
        $body = $payload['body'] ?? null;
        $phone = $payload['phone'] ?? null;
        $markedSentAt = $payload['marked_sent_at'] ?? null;

        return in_array($payload['template_key'] ?? null, SyncableTables::MESSAGE_TEMPLATE_KEYS, true)
            && in_array($payload['channel'] ?? null, ['whatsapp', 'sms'], true)
            && is_string($phone) && preg_match('/^\+[1-9]\d{7,14}$/', $phone) === 1
            && is_string($body) && trim($body) !== ''
            && $this->isTimestamp($payload['attempted_at'] ?? null)
            && ($markedSentAt === null || $this->isTimestamp($markedSentAt));
    }

    /**
     * The template override rule (docs/schema.md's v19 additions): an
     * organization's edited body for one of the five editable keys may be
     * created, updated and deleted ("reset to default" deletes it). A create
     * or update is refused as `template_invalid` unless its key is one of
     * SyncableTables::EDITABLE_TEMPLATE_KEYS ("custom" has no override) and
     * its body is a string, not empty once trimmed and at most 4000
     * characters. An empty body arrives as null (ConvertEmptyStringsToNull,
     * as for messages) and is refused, never stored.
     *
     * Who may edit — the owner — is enforced on the device only, like every
     * other settings write (api/docs/rls.md's "Messages and message templates").
     *
     * @return array{op_id: string, status: string, reason: string}|null null means the op is not affected by the rule.
     */
    private function applyTemplateRule(array $op, string $table): ?array
    {
        if ($table !== 'message_templates' || $op['action'] === 'delete') {
            return null;
        }

        $payload = $op['payload'] ?? [];
        $body = $payload['body'] ?? null;

        $isValid = in_array($payload['key'] ?? null, SyncableTables::EDITABLE_TEMPLATE_KEYS, true)
            && is_string($body) && trim($body) !== ''
            && mb_strlen($body) <= SyncableTables::TEMPLATE_BODY_MAX_LENGTH;

        return $isValid ? null : $this->rejected($op, 'template_invalid');
    }

    /**
     * The care plan rule (docs/schema.md's v20 additions). Plans and their
     * sessions are never deleted, a session never changes plan, service or
     * place, and only what the device stores is accepted:
     *
     * - A delete of either table is refused as `care_plan_immutable`.
     * - A care_plan_items update whose payload changes care_plan_id,
     *   service_id or sequence from the stored value is refused as
     *   `care_plan_immutable` (a column carried unchanged, as a device's whole
     *   row is, is fine).
     * - A status outside its table's set (plans: active, stopped; sessions:
     *   planned, skipped), on a create or wherever an update names one, is
     *   `care_plan_invalid`; so is a care_plans.paid other than 0 — a plan's
     *   paid amount is derived on the device from the payments on its
     *   sessions' invoices, and the column is never written with anything
     *   else.
     * - A session's visit_id, when not null, must name a visit of the plan's
     *   own patient and practitioner (`care_plan_invalid`). The visit and the
     *   plan are read through their own policies: a visit the caller cannot
     *   see is refused the same way; a plan the caller cannot see (or a row it
     *   cannot see, on an update) is left to the write itself, which then
     *   fails or matches nothing exactly as it would without this rule.
     *
     * Who writes — only the plan's own practitioner — is enforced on the
     * device only, the same known gap as prescriptions (api/docs/rls.md's
     * "Care plans").
     *
     * @return array{op_id: string, status: string, reason: string}|null null means the op passes the rule.
     */
    private function applyCarePlanRule(array $op, string $table): ?array
    {
        if (! SyncableTables::isCarePlanTable($table)) {
            return null;
        }

        if ($op['action'] === 'delete') {
            return $this->rejected($op, 'care_plan_immutable');
        }

        $payload = $op['payload'] ?? [];
        $current = $op['action'] === 'update' ? DB::table($table)->where('id', $op['entity_id'])->first() : null;

        if ($op['action'] === 'update' && $current === null) {
            return null;
        }

        if ($current !== null && $table === 'care_plan_items') {
            foreach (SyncableTables::CARE_PLAN_ITEM_FIXED_COLUMNS as $column) {
                if (array_key_exists($column, $payload) && ! $this->sameValue($payload[$column], $current->{$column})) {
                    return $this->rejected($op, 'care_plan_immutable');
                }
            }
        }

        if (($op['action'] === 'create' || array_key_exists('status', $payload))
            && ! in_array($payload['status'] ?? null, SyncableTables::CARE_PLAN_STATUSES[$table], true)) {
            return $this->rejected($op, 'care_plan_invalid');
        }

        if ($table === 'care_plans') {
            $paidIsZero = array_key_exists('paid', $payload) ? $payload['paid'] === 0 : $op['action'] === 'update';

            return $paidIsZero ? null : $this->rejected($op, 'care_plan_invalid');
        }

        $visitId = $payload['visit_id'] ?? null;

        if ($visitId === null) {
            return null;
        }

        $plan = DB::table('care_plans')->where('id', $current->care_plan_id ?? $payload['care_plan_id'] ?? null)->first();

        if ($plan === null) {
            return null;
        }

        $visit = is_string($visitId) ? DB::table('visits')->where('id', $visitId)->first() : null;

        return $visit !== null && $visit->patient_id === $plan->patient_id && $visit->practitioner_id === $plan->practitioner_id
            ? null
            : $this->rejected($op, 'care_plan_invalid');
    }

    /**
     * The follow-up rule (docs/design-phase-2-4.md, P1; docs/schema.md's v32
     * additions). A follow-up is one row per visit and is never deleted; its
     * visit, patient, practitioner, branch and creator never change (fixed
     * columns: column_not_writable), only its due date and its state.
     *
     * - A delete is `follow_up_immutable`.
     * - The row as it would be stored (the stored row with the payload over
     *   it) must be a well-formed follow-up (`follow_up_invalid`): a due date
     *   after the visit's day and at most 730 days after it; open with no
     *   reason, closer or time, or closed with a known reason, a closer and a
     *   time. A create names a visit of its own patient, practitioner and
     *   branch, read through visits' own policy (a visit the caller cannot see
     *   is refused the same way).
     * - Setting it — a create, a due date change, reopening — happens while
     *   the visit is in the room or completed (`follow_up_invalid`); closing
     *   it happens any time, from the follow-ups page.
     * - created_by on a create and closed_by on a close name the acting
     *   person: a membership of the token's organization (`actor_not_in_org`),
     *   and in an enforced organization the proven person (`actor_mismatch`).
     * - In an enforced organization only the visit's practitioner sets it
     *   (`permission_denied`, isClinicalPractitioner's visit test); anyone who
     *   can see the row may close it. In an unenforced organization who sets
     *   it is the web writer's rule only, as for prescriptions.
     * - In every organization, a close as not needed names the follow-up's
     *   own doctor as its closer (`permission_denied`): the front desk closes
     *   only as refused or unreachable.
     *
     * An update of a row the caller cannot see is left to the update itself,
     * which then matches nothing (`conflict_stale_rev`).
     *
     * @return array{op_id: string, status: string, reason: string}|null null means the op passes the rule.
     */
    private function applyFollowUpRule(array $op, string $table, string $orgId, string $membershipId): ?array
    {
        if ($table !== 'follow_ups') {
            return null;
        }

        if ($op['action'] === 'delete') {
            return $this->rejected($op, 'follow_up_immutable');
        }

        $payload = is_array($op['payload'] ?? null) ? $op['payload'] : [];
        $stored = $op['action'] === 'update' ? DB::table('follow_ups')->where('id', $op['entity_id'])->first() : null;

        if ($op['action'] === 'update' && $stored === null) {
            return null;
        }

        $row = array_merge($stored === null ? [] : (array) $stored, $payload);
        $visitId = $row['visit_id'] ?? null;
        $visit = is_string($visitId) && Str::isUuid($visitId) ? DB::table('visits')->where('id', $visitId)->first() : null;

        if ($visit === null || ! $this->isFollowUpRow($row, $visit, $stored === null)) {
            return $this->rejected($op, 'follow_up_invalid');
        }

        $sets = $stored === null
            || (string) $row['due_date'] !== (string) $stored->due_date
            || ($stored->status === 'closed' && $row['status'] === 'open');
        $closes = $row['status'] === 'closed' && ($stored === null || $stored->status === 'open'
            || ! $this->sameValue($row['closed_reason'], $stored->closed_reason)
            || ! $this->sameValue($row['closed_by'], $stored->closed_by));

        if ($sets && ! in_array($visit->status, SyncableTables::FOLLOW_UP_VISIT_STATUSES, true)) {
            return $this->rejected($op, 'follow_up_invalid');
        }

        $claims = [];
        if ($stored === null) {
            $claims[] = $row['created_by'] ?? null;
        }
        if ($closes) {
            $claims[] = $row['closed_by'];
        }
        foreach ($claims as $claim) {
            $refusal = $this->followUpActorRefusal($op, $claim, $orgId, $membershipId);

            if ($refusal !== null) {
                return $refusal;
            }
        }

        if ($sets && $this->identity !== null && ! $this->isClinicalPractitioner('follow_ups', $payload, $stored)) {
            return $this->rejected($op, 'permission_denied');
        }

        // "Not needed" is a clinical call: only the follow-up's own doctor closes it so, in any clinic.
        if ($closes && $row['closed_reason'] === 'not_needed' && ! DB::table('memberships')->where('id', $row['closed_by'])
            ->where('practitioner_id', $row['practitioner_id'] ?? null)->exists()) {
            return $this->rejected($op, 'permission_denied');
        }

        return null;
    }

    /**
     * A doctor's hours (START-5): an end before the start is the next morning, up to 06:00; an end equal to the start,
     * or past 06:00, is refused (`schedule_invalid`), for weekly hours and a day's own hours (a `shifted` exception)
     * alike. Two weekly sessions of one doctor on one weekday may not overlap, in any branch, read on the clinic day's
     * clock (`schedule_overlap`). App\Support\ClinicDay, as the device's web/src/db/scheduleSettings.ts. Only a
     * create or a change of the hours is checked: the device pushes the whole row, so an update whose hours equal the
     * stored ones (a mode switch, a new slot length) passes even if the stored hours would not. The check of the other
     * sessions holds a lock on that doctor and weekday until the push commits, so two devices cannot both pass it.
     *
     * @return array{op_id: string, status: string, reason: string}|null
     */
    private function applyScheduleRule(array $op, string $table): ?array
    {
        if (! in_array($table, ['schedules', 'schedule_exceptions'], true) || $op['action'] === 'delete') {
            return null;
        }
        $payload = is_array($op['payload'] ?? null) ? $op['payload'] : [];
        $stored = $op['action'] === 'update' ? DB::table($table)->where('id', $op['entity_id'])->first() : null;
        if ($op['action'] === 'update' && $stored === null) {
            return null;
        }
        $row = array_merge($stored === null ? [] : (array) $stored, $payload);
        if ($table === 'schedule_exceptions' && ($row['type'] ?? null) !== 'shifted') {
            return null;
        }
        $start = $row['start_time'] ?? null;
        $end = $row['end_time'] ?? null;
        $clock = '/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/';
        $hour = fn ($time) => is_string($time) ? substr($time, 0, 5) : $time;
        if ($stored !== null && $hour($start) === $hour($stored->start_time) && $hour($end) === $hour($stored->end_time)) {
            return null;
        }
        if (! is_string($start) || ! is_string($end) || preg_match($clock, $start) !== 1 || preg_match($clock, $end) !== 1
            || ClinicDay::session($start, $end) === null) {
            return $this->rejected($op, 'schedule_invalid');
        }
        if ($table !== 'schedules' || ! is_string($row['practitioner_id'] ?? null) || ! Str::isUuid($row['practitioner_id'])
            || ! is_int($row['weekday'] ?? null)) {
            return null;
        }
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['schedules:'.strtolower($row['practitioner_id']).':'.$row['weekday']]);
        // Every branch's rows of that doctor and weekday the clinic can read (schedules are org-wide).
        $others = DB::table('schedules')->where('practitioner_id', $row['practitioner_id'])->where('weekday', $row['weekday'])
            ->where('id', '<>', $op['entity_id'])->get(['start_time', 'end_time']);
        foreach ($others as $other) {
            if (ClinicDay::overlap($start, $end, (string) $other->start_time, (string) $other->end_time)) {
                return $this->rejected($op, 'schedule_overlap');
            }
        }

        return null;
    }

    /**
     * A branch's live turn settings (TURN.md, part 3; screen 35): one row per
     * branch, never deleted (`turn_settings_immutable`); on or off and a
     * near setting of 1 to 4 for a branch of the clinic (`turn_settings_invalid`);
     * set by the clinic's owner only, in every clinic: the row's updated_by
     * names an active owner (`permission_denied`).
     *
     * @return array{op_id: string, status: string, reason: string}|null
     */
    private function applyTurnSettingsRule(array $op, string $table, string $orgId): ?array
    {
        if ($table !== 'turn_settings') {
            return null;
        }
        if ($op['action'] === 'delete') {
            return $this->rejected($op, 'turn_settings_immutable');
        }
        $stored = $op['action'] === 'update' ? DB::table('turn_settings')->where('id', $op['entity_id'])->first() : null;
        if ($op['action'] === 'update' && $stored === null) {
            return null;
        }
        $row = array_merge($stored === null ? [] : (array) $stored, is_array($op['payload'] ?? null) ? $op['payload'] : []);
        $locationId = $row['location_id'] ?? null;
        if (! is_bool($row['enabled'] ?? null) || ! is_int($row['near_at'] ?? null) || $row['near_at'] < 1 || $row['near_at'] > 4
            || ! is_string($locationId) || ! Str::isUuid($locationId) || ! $this->isTimestamp($row['updated_at'] ?? null)
            || ! DB::table('locations')->where('id', $locationId)->where('org_id', $orgId)->exists()) {
            return $this->rejected($op, 'turn_settings_invalid');
        }
        $byOwner = is_string($row['updated_by'] ?? null) && Str::isUuid($row['updated_by'])
            && DB::table('memberships')->where('id', $row['updated_by'])->where('org_id', $orgId)->where('role', 'owner')->where('is_active', true)->exists();

        return $byOwner ? null : $this->rejected($op, 'permission_denied');
    }

    /**
     * A patient's sex and birth year, both optional (the new-patient form and
     * the profile): a sex is male or female, a birth year 1900 to this year in
     * Cairo (`patient_invalid`). Only a value the op sets or changes is
     * checked, so an older row is never refused for what it already holds.
     *
     * @return array{op_id: string, status: string, reason: string}|null
     */
    private function applyPatientDetailsRule(array $op, string $table): ?array
    {
        if ($table !== 'patients' || $op['action'] === 'delete' || ! is_array($op['payload'] ?? null)) {
            return null;
        }
        $stored = $op['action'] === 'update' ? DB::table('patients')->where('id', $op['entity_id'])->first(['gender', 'birth_year']) : null;
        foreach (['gender', 'birth_year'] as $column) {
            if (! array_key_exists($column, $op['payload']) || ($stored !== null && $this->sameValue($op['payload'][$column], $stored->{$column}))) {
                continue;
            }
            $value = $op['payload'][$column];
            $valid = $value === null || ($column === 'gender'
                ? in_array($value, ['male', 'female'], true)
                : is_int($value) && $value >= 1900 && $value <= (int) now('Africa/Cairo')->format('Y'));
            if (! $valid) {
                return $this->rejected($op, 'patient_invalid');
            }
        }

        return null;
    }

    /** @param  array<string, mixed>  $row */
    /**
     * $isCreate: the patient, practitioner and branch are compared with the
     * visit's on a create only. They are fixed afterwards (column_not_writable),
     * while a freed visit row can be reused for another patient's booking
     * (visits.patient_id stays writable), so comparing them again would
     * refuse every later close of the original patient's follow-up.
     */
    private function isFollowUpRow(array $row, object $visit, bool $isCreate): bool
    {
        foreach ($isCreate ? ['patient_id', 'practitioner_id', 'location_id'] : [] as $column) {
            if (! is_string($row[$column] ?? null) || strtolower($row[$column]) !== strtolower($visit->{$column} ?? '')) {
                return false;
            }
        }

        $due = $row['due_date'] ?? null;
        if (! is_string($due) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $due) !== 1 || ! checkdate(
            (int) substr($due, 5, 2), (int) substr($due, 8, 2), (int) substr($due, 0, 4))) {
            return false;
        }
        // Calendar days in UTC: a Cairo day that starts at 01:00 (the spring-forward day) is still a whole day.
        $daysAfterVisit = (int) round(Carbon::createFromFormat('!Y-m-d', (string) $visit->visit_date, 'UTC')
            ->diffInDays(Carbon::createFromFormat('!Y-m-d', $due, 'UTC'), false));
        if ($daysAfterVisit < 1 || $daysAfterVisit > 730) {
            return false;
        }

        $status = $row['status'] ?? null;
        if ($status === 'open') {
            return ($row['closed_reason'] ?? null) === null && ($row['closed_by'] ?? null) === null
                && ($row['closed_at'] ?? null) === null;
        }

        return $status === 'closed'
            && in_array($row['closed_reason'] ?? null, SyncableTables::FOLLOW_UP_CLOSE_REASONS, true)
            && is_string($row['closed_by'] ?? null) && $this->isTimestamp($row['closed_at'] ?? null);
    }

    /**
     * The saved prescription list rule ("روشتات محفوظة", docs/design-phase-2-4.md's
     * P3; docs/schema.md's v33 additions):
     *
     * - A delete is `prescription_template_immutable` (a list is archived).
     * - The merged row must hold a name (1 to 80 characters), 1 to 20 items
     *   each shaped as a drug line (SyncableTables::PRESCRIPTION_TEMPLATE_ITEM_KEYS
     *   only; a name and instructions; a duration of 1 to 730 days or none,
     *   and none when ongoing), and archived_at empty or a time
     *   (`prescription_template_invalid`).
     * - An active list's name, compared trimmed and case-blind, is not
     *   another active list's of the same practitioner
     *   (`conflict_template_name_taken`).
     * - In an enforced organization only the practitioner it belongs to
     *   creates or changes it (`permission_denied`). In an unenforced one that
     *   is the web writer's rule only, as for prescriptions.
     *
     * An update of a row the caller cannot see is left to the update itself.
     *
     * @return array{op_id: string, status: string, reason: string}|null null means the op passes the rule.
     */
    private function applyPrescriptionTemplateRule(array $op, string $table): ?array
    {
        if ($table !== 'prescription_templates') {
            return null;
        }

        if ($op['action'] === 'delete') {
            return $this->rejected($op, 'prescription_template_immutable');
        }

        $payload = is_array($op['payload'] ?? null) ? $op['payload'] : [];
        $stored = $op['action'] === 'update' ? DB::table('prescription_templates')->where('id', $op['entity_id'])->first() : null;

        if ($op['action'] === 'update' && $stored === null) {
            return null;
        }

        $row = array_merge($stored === null ? [] : (array) $stored, $payload);
        if (is_string($row['items'] ?? null)) {
            $row['items'] = json_decode($row['items'], true);
        }

        $name = $row['name'] ?? null;
        $archivedAt = $row['archived_at'] ?? null;
        if (! is_string($name) || trim($name) === '' || mb_strlen($name) > SyncableTables::PRESCRIPTION_TEMPLATE_NAME_MAX_LENGTH
            || ! $this->isTemplateItemList($row['items'] ?? null)
            || ($archivedAt !== null && ! $this->isTimestamp($archivedAt))
            || ! is_string($row['practitioner_id'] ?? null) || ! Str::isUuid($row['practitioner_id'])) {
            return $this->rejected($op, 'prescription_template_invalid');
        }

        if ($this->identity !== null) {
            $practitioner = DB::table('memberships')->where('id', $this->identity['membership_id'])->value('practitioner_id');
            if ($practitioner === null || strtolower((string) $practitioner) !== strtolower($row['practitioner_id'])) {
                return $this->rejected($op, 'permission_denied');
            }
        }

        if ($archivedAt === null && DB::table('prescription_templates')
            ->where('practitioner_id', $row['practitioner_id'])
            ->whereNull('archived_at')
            ->where('id', '<>', $op['entity_id'])
            ->whereRaw('lower(btrim(name)) = lower(btrim(?))', [$name])
            ->exists()) {
            return $this->rejected($op, 'conflict_template_name_taken');
        }

        return null;
    }

    /** A saved list's items: 1 to 20 drug lines, each holding only the keys a doctor types, shaped as prescription_items holds them. */
    private function isTemplateItemList(mixed $items): bool
    {
        if (! is_array($items) || ! array_is_list($items) || $items === []
            || count($items) > SyncableTables::PRESCRIPTION_TEMPLATE_MAX_ITEMS) {
            return false;
        }

        foreach ($items as $item) {
            if (! is_array($item) || array_is_list($item)
                || array_diff(array_keys($item), SyncableTables::PRESCRIPTION_TEMPLATE_ITEM_KEYS) !== []) {
                return false;
            }
            foreach (['name', 'instructions'] as $required) {
                if (! is_string($item[$required] ?? null) || trim($item[$required]) === '' || mb_strlen($item[$required]) > 500) {
                    return false;
                }
            }
            foreach (['form', 'duration', 'note'] as $optional) {
                $value = $item[$optional] ?? null;
                if ($value !== null && (! is_string($value) || mb_strlen($value) > 500)) {
                    return false;
                }
            }
            if (! $this->isDuration($item['duration_days'] ?? null, $item['is_ongoing'] ?? false)) {
                return false;
            }
        }

        return true;
    }

    /** A drug line's number of days and its "مستمر": days 1 to 730 or none, a boolean, and no days when ongoing. */
    private function isDuration(mixed $days, mixed $ongoing): bool
    {
        if (! is_bool($ongoing)) {
            return false;
        }
        if ($days === null) {
            return true;
        }

        return is_int($days) && $days >= 1 && $days <= SyncableTables::PRESCRIPTION_MAX_DURATION_DAYS && ! $ongoing;
    }

    /**
     * prescription_items' duration_days and is_ongoing (docs/schema.md's v33
     * additions), on a create or wherever an update names either: the merged
     * row must hold a duration of 1 to 730 days or none, a boolean, and no
     * days when ongoing (`prescription_item_invalid`). A device from before
     * them names neither; the columns' defaults then apply.
     *
     * @return array{op_id: string, status: string, reason: string}|null null means the op passes the rule.
     */
    private function applyPrescriptionItemDurationRule(array $op, string $table): ?array
    {
        $payload = is_array($op['payload'] ?? null) ? $op['payload'] : [];
        if ($table !== 'prescription_items' || $op['action'] === 'delete'
            || (! array_key_exists('duration_days', $payload) && ! array_key_exists('is_ongoing', $payload))) {
            return null;
        }

        $stored = $op['action'] === 'update' ? DB::table('prescription_items')->where('id', $op['entity_id'])->first() : null;
        $days = array_key_exists('duration_days', $payload) ? $payload['duration_days'] : ($stored->duration_days ?? null);
        $ongoing = array_key_exists('is_ongoing', $payload) ? $payload['is_ongoing'] : ($stored === null ? false : (bool) $stored->is_ongoing);

        return $this->isDuration($days === null ? null : $days, $ongoing) ? null : $this->rejected($op, 'prescription_item_invalid');
    }

    /**
     * The confirmation link rule (visit_links, SPEC P9 A): a link is made once
     * and never changed or deleted (`visit_link_immutable`); its token hash is
     * lower-case sha256 hex, it ends no later than the end of its visit's day
     * in Cairo (and after it was made), and its visit is one still to come
     * (`visit_link_invalid`); who made it is held as an actor column.
     *
     * @return array{op_id: string, status: string, reason: string}|null null means the op passes the rule.
     */
    private function applyVisitLinkRule(array $op, string $table, string $orgId, string $membershipId): ?array
    {
        if ($table !== 'visit_links') {
            return null;
        }
        if ($op['action'] !== 'create') {
            return $this->rejected($op, 'visit_link_immutable');
        }
        $row = is_array($op['payload'] ?? null) ? $op['payload'] : [];
        $visitId = $row['visit_id'] ?? null;
        $visit = is_string($visitId) && Str::isUuid($visitId) ? DB::table('visits')->where('id', $visitId)->first(['visit_date', 'status']) : null;
        $valid = $visit !== null && in_array($visit->status, ['booked', 'confirmed'], true)
            && is_string($row['token_hash'] ?? null) && preg_match('/^[0-9a-f]{64}$/', $row['token_hash']) === 1
            && $this->isTimestamp($row['expires_at'] ?? null) && $this->isTimestamp($row['created_at'] ?? null)
            && Carbon::parse($row['expires_at'])->lte(ClinicDay::end((string) $visit->visit_date))
            && Carbon::parse($row['expires_at'])->gt(Carbon::parse($row['created_at']));
        if (! $valid) {
            return $this->rejected($op, 'visit_link_invalid');
        }

        // Who made it is an actor column (SyncableTables::ACTOR_COLUMNS): filled with the acting member when left out,
        // refused when it names someone outside the clinic, as every actor claim is.
        return null;
    }

    /**
     * The attachment rule (docs/design-phase-2-4.md, P7; docs/schema.md's v36
     * additions). An attachment's row is its metadata; the bytes follow
     * through the attachment endpoints once this create is accepted.
     *
     * - A delete is `attachment_immutable`: removing one sets removed_at and
     *   removed_by, and its bytes stay.
     * - The row as it would be stored must be well formed
     *   (`attachment_invalid`): a known kind and type, a trimmed title of 1
     *   to 120 characters, a date, a size of 1 byte to 8 MB, a sha256 in
     *   lower-case hex, both dimensions or neither; a visit, when named, of
     *   the same patient, read through visits' own policy. Everything but the
     *   title, kind, date and removal is fixed after the create
     *   (column_not_writable); a removal is not undone.
     * - created_by on the create and removed_by on a removal name the acting
     *   person (`actor_not_in_org`, `actor_mismatch` when enforced).
     * - Anyone of the clinic who sees the patient may add one, the front desk
     *   too (it never reads the bytes); in an enforced clinic only the
     *   uploader or an owner removes one or changes it (`permission_denied`).
     *
     * @return array{op_id: string, status: string, reason: string}|null null means the op passes the rule.
     */
    private function applyAttachmentRule(array $op, string $table, string $orgId, string $membershipId): ?array
    {
        if ($table !== 'attachments') {
            return null;
        }
        if ($op['action'] === 'delete') {
            return $this->rejected($op, 'attachment_immutable');
        }

        $payload = is_array($op['payload'] ?? null) ? $op['payload'] : [];
        $stored = $op['action'] === 'update' ? DB::table('attachments')->where('id', $op['entity_id'])->first() : null;
        if ($op['action'] === 'update' && $stored === null) {
            return null;
        }

        $row = array_merge($stored === null ? [] : (array) $stored, $payload);
        if (! $this->isAttachmentRow($row) || ($stored !== null && $stored->removed_at !== null && ($row['removed_at'] ?? null) === null)) {
            return $this->rejected($op, 'attachment_invalid');
        }
        $visitId = $row['visit_id'] ?? null;
        if ($stored === null && $visitId !== null) {
            $visitPatient = is_string($visitId) && Str::isUuid($visitId) ? DB::table('visits')->where('id', $visitId)->value('patient_id') : null;
            if ($visitPatient === null || strtolower($visitPatient) !== strtolower((string) $row['patient_id'])) {
                return $this->rejected($op, 'attachment_invalid');
            }
        }

        $removes = ($row['removed_at'] ?? null) !== null && ($stored === null || $stored->removed_at === null);
        $claims = [];
        if ($stored === null) {
            $claims[] = $row['created_by'] ?? null;
        }
        if ($removes) {
            $claims[] = $row['removed_by'] ?? null;
        }
        foreach ($claims as $claim) {
            $refusal = $this->followUpActorRefusal($op, $claim, $orgId, $membershipId);
            if ($refusal !== null) {
                return $refusal;
            }
        }

        if ($stored !== null && $this->identity !== null && $this->identity['role'] !== 'owner'
            && strtolower((string) $stored->created_by) !== strtolower($membershipId)) {
            return $this->rejected($op, 'permission_denied');
        }

        return null;
    }

    /** @param  array<string, mixed>  $row */
    private function isAttachmentRow(array $row): bool
    {
        $title = $row['title'] ?? null;
        $size = $row['size_bytes'] ?? null;
        $width = $row['width'] ?? null;
        $height = $row['height'] ?? null;

        return in_array($row['kind'] ?? null, SyncableTables::ATTACHMENT_KINDS, true)
            && in_array($row['mime'] ?? null, SyncableTables::ATTACHMENT_TYPES, true)
            && is_string($title) && $title === trim($title) && mb_strlen($title) >= 1 && mb_strlen($title) <= SyncableTables::ATTACHMENT_TITLE_MAX
            && is_string($row['taken_on'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $row['taken_on']) === 1
            // Not after today in Cairo (a day of slack for a device clock ahead).
            && $row['taken_on'] <= now('Africa/Cairo')->addDay()->toDateString()
            && is_int($size) && $size >= 1 && $size <= SyncableTables::ATTACHMENT_MAX_BYTES
            && is_string($row['sha256'] ?? null) && preg_match('/^[0-9a-f]{64}$/', $row['sha256']) === 1
            && (($width === null && $height === null) || (is_int($width) && is_int($height) && $width >= 1 && $height >= 1
                && $width <= 20000 && $height <= 20000))
            && (($row['removed_at'] ?? null) === null) === (($row['removed_by'] ?? null) === null)
            && (($row['removed_at'] ?? null) === null || $this->isTimestamp($row['removed_at']));
    }

    /** A follow-up's created_by or closed_by claim, held as SyncableTables::ACTOR_COLUMNS are (claimsActorInOrg, claimsProvenActor). */
    private function followUpActorRefusal(array $op, mixed $claim, string $orgId, string $membershipId): ?array
    {
        if ($this->identity !== null) {
            return is_string($claim) && strtolower($claim) === strtolower($membershipId) ? null : $this->rejected($op, 'actor_mismatch');
        }

        return is_string($claim) && Str::isUuid($claim)
            && DB::table('memberships')->where('id', $claim)->where('org_id', $orgId)->exists()
            ? null : $this->rejected($op, 'actor_not_in_org');
    }

    private function isTimestamp(mixed $value): bool
    {
        if (! is_string($value) || trim($value) === '') {
            return false;
        }

        try {
            Carbon::parse($value);
        } catch (Throwable) {
            return false;
        }

        return true;
    }

    /** A payload value against a stored one, comparing timestamp columns as instants (as leavesRowUnchanged does). */
    private function sameColumnValue(string $column, mixed $incoming, mixed $stored): bool
    {
        if ($incoming !== null && $stored !== null && str_ends_with($column, '_at') && $this->isTimestamp($incoming)) {
            return Carbon::parse($incoming)->equalTo(Carbon::parse($stored));
        }

        return $this->sameValue($incoming, $stored);
    }

    /**
     * A practitioner's title is NOT NULL, and "" means "no title"
     * (docs/schema.md's v18 additions). The request pipeline turns every
     * empty string in a pushed payload into null (Laravel's global
     * ConvertEmptyStringsToNull middleware), so the "" a device sends for no
     * title arrives as null; it is stored as "" again. Every other table's
     * payload is left as it arrives.
     */
    private function withStoredEmptyTitle(array $op, string $table): array
    {
        if ($table === 'practitioners' && is_array($op['payload'] ?? null)
            && array_key_exists('title', $op['payload']) && $op['payload']['title'] === null) {
            $op['payload']['title'] = '';
        }

        return $op;
    }

    /** A payload value against a stored one: null only equals null; booleans and numbers compare as Postgres returns them. */
    private function sameValue(mixed $incoming, mixed $stored): bool
    {
        if ($incoming === null || $stored === null) {
            return $incoming === $stored;
        }

        if (is_array($incoming)) {
            return false;
        }

        return (string) $incoming === (string) $stored;
    }

    /**
     * True when every column the update names already holds that value.
     * Timestamps are compared as instants: a payload's ISO 8601 string and
     * Postgres' own rendering of the same moment differ as text.
     */
    private function leavesRowUnchanged(array $op, string $table, object $current): bool
    {
        $actorColumn = SyncableTables::actorColumn($table);

        foreach ($op['payload'] ?? [] as $column => $incoming) {
            if ($column === 'id' || $column === 'rev' || $column === $actorColumn) {
                continue;
            }

            if (! property_exists($current, $column)) {
                return false;
            }

            $stored = $current->{$column};

            if ($incoming === null || $stored === null) {
                if ($incoming !== $stored) {
                    return false;
                }

                continue;
            }

            if (is_array($incoming)) {
                return false;
            }

            $same = str_ends_with($column, '_at')
                ? Carbon::parse($incoming)->equalTo(Carbon::parse($stored))
                : (string) $incoming === (string) $stored;

            if (! $same) {
                return false;
            }
        }

        return true;
    }

    private function parentUniqueReason(QueryException $e, string $table): ?string
    {
        foreach (SyncableTables::PARENT_UNIQUE_CONSTRAINTS[$table] ?? [] as $constraint => $reason) {
            if (str_contains($e->getMessage(), "\"{$constraint}\"")) {
                return $reason;
            }
        }

        return null;
    }

    private function violatesNumberConstraint(QueryException $e, string $table): bool
    {
        $constraint = SyncableTables::NUMBER_CONSTRAINTS[$table] ?? null;

        return $constraint !== null && str_contains($e->getMessage(), "\"{$constraint}\"");
    }

    /**
     * The actor column's claim (SyncableTables::ACTOR_COLUMNS): the person
     * signed in on the device, which the token cannot tell — every device's
     * token carries the owner who registered it. A claim is accepted when it
     * names a membership of the token's own organization, active or not (a
     * row written offline before a deactivation must still go up), the same
     * rule as device audit rows (docs/audit-sync.md's decision 2). A claim
     * that is not one — another organization's membership, a membership that
     * does not exist, anything but a uuid — is refused as `actor_not_in_org`.
     * An absent or null claim is not checked: buildAttributes falls back to
     * the token's membership.
     *
     * Attribution only: no permission check reads the claim — every one
     * stays on the token's membership (the RLS policies' current_membership(),
     * the ledger and the server's own audit_log). A device with a stolen
     * token could name any staff member of its organization; server-side
     * per-person identity (the backlog) closes that (api/docs/rls.md's
     * "Actor attribution").
     *
     * Not checked where the column is not written: a delete, and an update
     * of an append-only row (it keeps its creator).
     */
    private function claimsActorInOrg(array $op, string $table, string $orgId): bool
    {
        $actorColumn = SyncableTables::actorColumn($table);

        if ($actorColumn === null || $op['action'] === 'delete' || $this->keepsCreator($op, $table)) {
            return true;
        }

        $claim = ($op['payload'] ?? [])[$actorColumn] ?? null;

        if ($claim === null) {
            return true;
        }

        // Read through memberships' own policy (the caller's organization
        // only), with the organization named as well; a non-uuid never
        // reaches the uuid column.
        return is_string($claim) && Str::isUuid($claim)
            && DB::table('memberships')->where('id', $claim)->where('org_id', $orgId)->exists();
    }

    /**
     * For a proven op: the actor column names the person who proved it, or
     * nothing (then buildAttributes fills it with them). Not checked where
     * the column is not written, as claimsActorInOrg.
     */
    private function claimsProvenActor(array $op, string $table, string $membershipId): bool
    {
        $actorColumn = SyncableTables::actorColumn($table);

        if ($actorColumn === null || $op['action'] === 'delete' || $this->keepsCreator($op, $table)) {
            return true;
        }

        $claim = ($op['payload'] ?? [])[$actorColumn] ?? null;

        return $claim === null || (is_string($claim) && strtolower($claim) === strtolower($membershipId));
    }

    /** A memberships payload naming a column only the online endpoints write. */
    private function namesIdentityColumns(array $op): bool
    {
        $payload = $op['payload'] ?? [];

        return is_array($payload) && (array_key_exists('username', $payload) || array_key_exists('permissions', $payload));
    }

    /**
     * A clinic keeps an active owner: an update that deactivates or demotes
     * its last one is refused. Pushes of one organization run under its sync
     * lock, so two devices cannot each remove a different last owner.
     */
    private function removesLastOwner(array $op, object $stored, string $orgId): bool
    {
        $payload = is_array($op['payload'] ?? null) ? $op['payload'] : [];
        $role = array_key_exists('role', $payload) ? $payload['role'] : $stored->role;
        $active = array_key_exists('is_active', $payload) ? $payload['is_active'] : $stored->is_active;

        if ($stored->role !== 'owner' || $stored->is_active !== true || ($role === 'owner' && $active === true)) {
            return false;
        }

        return ! DB::table('memberships')->where('org_id', $orgId)->where('id', '<>', $stored->id)
            ->where('role', 'owner')->where('is_active', true)->exists();
    }

    /** The first owner PIN is online-only; later changes replace a complete non-null pair. */
    private function invalidPinChange(array $op, object $stored): bool
    {
        $payload = is_array($op['payload'] ?? null) ? $op['payload'] : [];
        $hash = array_key_exists('pin_hash', $payload) ? $payload['pin_hash'] : $stored->pin_hash;
        $salt = array_key_exists('pin_salt', $payload) ? $payload['pin_salt'] : $stored->pin_salt;
        $hashChanged = $hash !== $stored->pin_hash;
        $saltChanged = $salt !== $stored->pin_salt;

        return $hashChanged !== $saltChanged
            || ($stored->pin_hash === null && $hashChanged)
            || ($stored->pin_hash !== null && ($hash === null || $salt === null));
    }

    /**
     * The person's permissions against the op (docs/design-identity-permissions.md,
     * section 4). An owner holds every permission by role. A membership's
     * role, permissions and username never change by sync, whoever asks: a
     * create (it sets a role), an op naming username or permissions, or an
     * update changing role is `permission_escalation`. Nobody but an owner
     * touches an owner's membership or its links.
     *
     * @return array{op_id: string, status: string, reason: string}|null null means the op passes.
     */
    private function permissionRefusal(array $op, string $table): ?array
    {
        $payload = is_array($op['payload'] ?? null) ? $op['payload'] : [];
        $stored = $op['action'] === 'create' ? null : DB::table($table)->where('id', $op['entity_id'])->first();

        if ($table === 'memberships' && ($op['action'] === 'create' || $this->namesIdentityColumns($op)
            || ($op['action'] === 'update' && array_key_exists('role', $payload) && $stored !== null
                && ! $this->sameValue($payload['role'], $stored->role)))) {
            return $this->rejected($op, 'permission_escalation');
        }

        if (in_array($table, ['visit_form_data', 'visit_form_revisions', 'prescriptions', 'prescription_items'], true)
            && ! $this->isClinicalPractitioner($table, $payload, $stored)
            && ! ($table === 'visit_form_data' && $this->isVitalsOnlyWrite($op, $payload, $stored))) {
            return $this->rejected($op, 'permission_denied');
        }

        if ($this->identity['role'] === 'owner') {
            return null;
        }

        if ($this->touchesOwnerMembership($table, $payload, $stored)) {
            return $this->rejected($op, 'permission_denied');
        }

        foreach ($this->requiredPermissions($op, $table, $payload, $stored) as $permission) {
            if (! in_array($permission, $this->identity['permissions'], true)) {
                return $this->rejected($op, 'permission_denied');
            }
        }

        return null;
    }

    /** Reception may change measurements after arrival, but never any clinical text or a form's parent. */
    private function isVitalsOnlyWrite(array $op, array $payload, ?object $stored): bool
    {
        if (! in_array($this->identity['role'], ['assistant', 'manager'], true)
            || ! in_array($op['action'], ['create', 'update'], true)
            || ! is_array($payload['data'] ?? null)) {
            return false;
        }

        $visitId = $stored?->visit_id ?? ($payload['visit_id'] ?? null);
        if (! is_string($visitId) || ! Str::isUuid($visitId)
            || ($stored !== null && (array_key_exists('visit_id', $payload) && $payload['visit_id'] !== $stored->visit_id
                || array_key_exists('form_definition_id', $payload) && $payload['form_definition_id'] !== $stored->form_definition_id))) {
            return false;
        }
        if (! DB::table('visits')->where('id', $visitId)->whereIn('status', ['arrived', 'in_room'])->exists()) {
            return false;
        }
        $formId = $stored?->form_definition_id ?? ($payload['form_definition_id'] ?? null);
        if (! is_string($formId) || ! Str::isUuid($formId)
            || ! DB::table('form_definitions as form')->join('specialty_templates as template', 'template.id', '=', 'form.template_id')
                ->where('form.id', $formId)->where('form.is_current', true)
                ->whereNull('template.org_id')->where('template.key', 'general')->exists()) {
            return false;
        }

        $vitalKeys = ['systolic', 'diastolic', 'pulse', 'temperature', 'weight', 'height'];
        $incoming = $payload['data'];
        $previous = $stored ? json_decode($stored->data, true, flags: JSON_THROW_ON_ERROR) : [];
        if (! is_array($previous)) return false;
        $clinical = array_diff_key($incoming, array_flip($vitalKeys));
        $earlierClinical = array_diff_key($previous, array_flip($vitalKeys));
        if ($stored === null) {
            if (array_diff(array_keys($clinical), SyncableTables::GENERAL_FORM_TEXT_KEYS) !== []) return false;
            foreach ($clinical as $value) {
                if ($value !== null && $value !== '') return false;
            }
        } elseif (! $this->sameJson($clinical, $earlierClinical)) {
            return false;
        }

        return true;
    }

    /**
     * The general form's text keys (docs/schema.md's v34 additions): exam and
     * investigations are text or empty; pregnancy is one of
     * SyncableTables::PREGNANCY_VALUES or empty. A key left out reads as empty.
     */
    private function validFormText(array $data): bool
    {
        foreach (['complaint', 'exam', 'investigations', 'diagnosis'] as $key) {
            $value = $data[$key] ?? null;
            if ($value !== null && ! is_string($value)) {
                return false;
            }
        }
        $pregnancy = $data['pregnancy'] ?? null;

        return $pregnancy === null || $pregnancy === '' || in_array($pregnancy, SyncableTables::PREGNANCY_VALUES, true);
    }

    /**
     * The clinical profile rule (patient_clinical_profiles, docs/schema.md's v34
     * additions):
     *
     * - A delete is `clinical_profile_immutable`.
     * - The merged row's lists must be lists of trimmed, non-empty text of at
     *   most 200 characters (allergies and chronic conditions, 20 each) and of
     *   `{name, dose}` (current medications, 30; a name, a dose or none), and
     *   "مفيش حساسية معروفة" excludes a recorded allergy
     *   (`clinical_profile_invalid`).
     * - In an enforced organization only a practitioner writes it
     *   (`permission_denied`); the front desk neither reads nor writes it.
     * - The review consent (P10, AI.md): `review_consent` is yes, no or none,
     *   with its `review_consent_by` and `review_consent_at` set exactly when
     *   it is (`clinical_profile_invalid`); a consent the op changes is
     *   claimed by the acting person, as an actor column is
     *   (`actor_mismatch`, `actor_not_in_org`). A recorded answer is never
     *   cleared back to none.
     *
     * @return array{op_id: string, status: string, reason: string}|null null means the op passes the rule.
     */
    private function applyClinicalProfileRule(array $op, string $table, string $orgId, string $membershipId): ?array
    {
        if ($table !== 'patient_clinical_profiles') {
            return null;
        }

        if ($op['action'] === 'delete') {
            return $this->rejected($op, 'clinical_profile_immutable');
        }

        $payload = is_array($op['payload'] ?? null) ? $op['payload'] : [];
        $stored = $op['action'] === 'update' ? DB::table('patient_clinical_profiles')->where('id', $op['entity_id'])->first() : null;

        if ($op['action'] === 'update' && $stored === null) {
            return null;
        }

        $row = array_merge($stored === null ? [] : (array) $stored, $payload);
        foreach (['allergies', 'chronic_conditions', 'current_medications'] as $column) {
            if (is_string($row[$column] ?? null)) {
                $row[$column] = json_decode($row[$column], true);
            }
        }

        $noKnown = $row['no_known_allergies'] ?? false;
        $valid = $this->isTextList($row['allergies'] ?? [], SyncableTables::PROFILE_MAX_ALLERGIES)
            && $this->isTextList($row['chronic_conditions'] ?? [], SyncableTables::PROFILE_MAX_CONDITIONS)
            && $this->isMedicationList($row['current_medications'] ?? [])
            && is_bool($noKnown) && ! ($noKnown && ($row['allergies'] ?? []) !== []);
        $consent = $row['review_consent'] ?? null;
        // A recorded answer changes between yes and no, never back to none.
        $valid = $valid && ($consent !== null || ($stored->review_consent ?? null) === null)
            && ($consent === null || in_array($consent, SyncableTables::REVIEW_CONSENT_VALUES, true))
            && ($consent === null) === (($row['review_consent_by'] ?? null) === null)
            && ($consent === null) === (($row['review_consent_at'] ?? null) === null)
            && ($consent === null || $this->isTimestamp($row['review_consent_at']));
        if (! $valid) {
            return $this->rejected($op, 'clinical_profile_invalid');
        }

        if ($this->identity !== null
            && DB::table('memberships')->where('id', $this->identity['membership_id'])->value('practitioner_id') === null) {
            return $this->rejected($op, 'permission_denied');
        }

        $consentChanged = false;
        foreach (['review_consent', 'review_consent_by', 'review_consent_at'] as $column) {
            if (array_key_exists($column, $payload) && ($stored === null ? $payload[$column] !== null
                : ! $this->sameColumnValue($column, $payload[$column], $stored->{$column}))) {
                $consentChanged = true;
            }
        }
        if ($consentChanged && $consent !== null) {
            return $this->followUpActorRefusal($op, $row['review_consent_by'], $orgId, $membershipId);
        }

        return null;
    }

    private function isTextList(mixed $list, int $max): bool
    {
        if (! is_array($list) || ! array_is_list($list) || count($list) > $max) {
            return false;
        }
        foreach ($list as $entry) {
            if (! is_string($entry) || trim($entry) === '' || mb_strlen($entry) > SyncableTables::PROFILE_TEXT_MAX_LENGTH) {
                return false;
            }
        }

        return true;
    }

    private function isMedicationList(mixed $list): bool
    {
        if (! is_array($list) || ! array_is_list($list) || count($list) > SyncableTables::PROFILE_MAX_MEDICATIONS) {
            return false;
        }
        foreach ($list as $entry) {
            if (! is_array($entry) || array_is_list($entry) || array_diff(array_keys($entry), ['name', 'dose']) !== []) {
                return false;
            }
            $name = $entry['name'] ?? null;
            $dose = $entry['dose'] ?? null;
            if (! is_string($name) || trim($name) === '' || mb_strlen($name) > SyncableTables::PROFILE_TEXT_MAX_LENGTH
                || ($dose !== null && (! is_string($dose) || mb_strlen($dose) > SyncableTables::PROFILE_TEXT_MAX_LENGTH))) {
                return false;
            }
        }

        return true;
    }

    /**
     * The specialty form a visit_form_data op writes (docs/design-phase-2-4.md,
     * P6): its definition and template when the row's definition belongs to
     * any template but `general`, else null (the general form's own rules
     * apply). The definition is the stored row's for an update, the
     * payload's for a create.
     *
     * @return array{definition_id: string, template_id: string, schema: array<string, mixed>}|null
     */
    private function specialtyFormOf(array $op): ?array
    {
        $definitionId = $op['action'] === 'create'
            ? ($op['payload']['form_definition_id'] ?? null)
            : DB::table('visit_form_data')->where('id', $op['entity_id'])->value('form_definition_id');
        if (! is_string($definitionId) || ! Str::isUuid($definitionId)) {
            return null;
        }
        $form = DB::table('form_definitions as form')->join('specialty_templates as template', 'template.id', '=', 'form.template_id')
            ->where('form.id', $definitionId)->first(['form.schema', 'template.id as template_id', 'template.key']);
        if ($form === null || $form->key === 'general') {
            return null;
        }

        return ['definition_id' => strtolower($definitionId), 'template_id' => $form->template_id,
            'schema' => json_decode($form->schema, true, flags: JSON_THROW_ON_ERROR)];
    }

    /**
     * A specialty form row's rule: its data fits its definition
     * (App\Support\Forms\FormSchema, the same table of cases as the device:
     * `invalid_form_value`), and a new row is the visit's practitioner's own
     * form, the visit's only row of that template (`form_not_for_visit`).
     * A delete keeps the general rules.
     *
     * @param  array{definition_id: string, template_id: string, schema: array<string, mixed>}  $form
     */
    private function specialtyFormRefusal(array $op, array $form): ?array
    {
        if ($op['action'] === 'delete') {
            return null;
        }
        $data = $op['payload']['data'] ?? null;
        if (! is_array($data) || FormSchema::dataProblem($form['schema'], $data) !== null) {
            return $this->rejected($op, 'invalid_form_value');
        }
        if ($op['action'] !== 'create') {
            return null;
        }
        $visitId = $op['payload']['visit_id'] ?? null;
        $practitionerForm = is_string($visitId) && Str::isUuid($visitId)
            ? DB::table('visits')->join('practitioners', 'practitioners.id', '=', 'visits.practitioner_id')
                ->where('visits.id', $visitId)->value('practitioners.specialty_id')
            : null;
        $hasRowOfTemplate = is_string($visitId) && Str::isUuid($visitId) && DB::table('visit_form_data as row')
            ->join('form_definitions as form', 'form.id', '=', 'row.form_definition_id')
            ->where('row.visit_id', $visitId)->where('form.template_id', $form['template_id'])->exists();
        if ($practitionerForm !== $form['template_id'] || $hasRowOfTemplate) {
            return $this->rejected($op, 'form_not_for_visit');
        }

        return null;
    }

    private function validVitalValues(array $data): bool
    {
        $bounds = [
            'systolic' => [50, 260, false], 'diastolic' => [30, 160, false],
            'pulse' => [30, 220, false], 'temperature' => [34, 43, true],
            'weight' => [0.5, 300, true], 'height' => [30, 250, false],
        ];
        foreach ($bounds as $field => [$min, $max, $decimal]) {
            $value = $data[$field] ?? null;
            if ($value === null) continue;
            if (! is_int($value) && ! is_float($value)) return false;
            $scaled = $decimal ? $value * 10 : $value;
            if ($value < $min || $value > $max || abs($scaled - round($scaled)) > 1e-8) return false;
        }

        return true;
    }

    /** Both the existing and requested parents must belong to the proven practitioner's visits. */
    private function isClinicalPractitioner(string $table, array $payload, ?object $stored): bool
    {
        $practitioner = DB::table('memberships')->where('id', $this->identity['membership_id'])->value('practitioner_id');
        if ($practitioner === null) {
            return false;
        }
        [$field, $parentTable] = match ($table) {
            'visit_form_revisions' => ['visit_form_data_id', 'visit_form_data'],
            'prescription_items' => ['prescription_id', 'prescriptions'],
            default => ['visit_id', 'visits'],
        };
        $parents = $stored === null ? [] : [$stored->{$field}];
        if (array_key_exists($field, $payload)) {
            $parents[] = $payload[$field];
        }
        if ($parents === []) {
            return false;
        }
        foreach ($parents as $parent) {
            if (! is_string($parent) || ! Str::isUuid($parent)) {
                return false;
            }
            $visit = $parentTable === 'visits' ? $parent : DB::table($parentTable)->where('id', $parent)->value('visit_id');
            if ($visit === null || ! DB::table('visits')->where('id', $visit)->where('practitioner_id', $practitioner)->exists()) {
                return false;
            }
        }

        return true;
    }

    /** @param  array<string, mixed>  $payload */
    private function touchesOwnerMembership(string $table, array $payload, ?object $stored): bool
    {
        $membershipId = match ($table) {
            'memberships' => $stored?->id,
            'membership_locations', 'membership_practitioners' => $stored?->membership_id ?? ($payload['membership_id'] ?? null),
            default => null,
        };

        return is_string($membershipId) && Str::isUuid($membershipId)
            && DB::table('memberships')->where('id', $membershipId)->where('role', 'owner')->exists();
    }

    /**
     * The catalogue's server-enforced rows (section 4).
     *
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private function requiredPermissions(array $op, string $table, array $payload, ?object $stored): array
    {
        $changes = fn (string $column) => $op['action'] === 'update' && $stored !== null
            && array_key_exists($column, $payload) && ! $this->sameColumnValue($column, $payload[$column], $stored->{$column} ?? null);

        return match ($table) {
            'services', 'service_price_overrides' => ['services.manage'],
            'invoice_items' => $op['action'] === 'create' ? [] : ['invoices.edit_items'],
            'invoices' => array_values(array_filter([
                $changes('total') ? 'invoices.edit_items' : null,
                $changes('status') && $payload['status'] === 'void' ? 'invoices.void' : null,
            ])),
            'cash_close' => $op['action'] === 'create' ? ['cash.close'] : [],
            'memberships', 'membership_locations', 'membership_practitioners' => ['staff.manage'],
            'schedules', 'schedule_exceptions' => ['schedules.manage'],
            'patients' => $changes('archived_at') ? ['patients.archive'] : [],
            'messages' => $op['action'] === 'create' || $changes('marked_sent_at') ? ['messages.send'] : [],
            'message_templates' => ['messages.send'],
            default => [],
        };
    }

    /** An append-only row's actor column is its creator's: an update there (a message marked sent) leaves it alone. */
    private function keepsCreator(array $op, string $table): bool
    {
        return $op['action'] === 'update' && array_key_exists($table, SyncableTables::APPEND_ONLY_COLUMNS);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildAttributes(array $op, string $table, string $membershipId, string $deviceId): array
    {
        $attributes = array_merge($op['payload'] ?? [], ['id' => $op['entity_id']]);

        // A revision's device is the token's, whatever the payload says (as
        // for device audit rows).
        if ($table === 'visit_form_revisions') {
            $attributes['device_id'] = $deviceId;
        }

        // A jsonb column arrives decoded (a visit form's data, a revision's
        // previous_data and new_data); the query builder binds only scalars,
        // so it goes to Postgres as JSON text.
        foreach ($attributes as $column => $value) {
            if (is_array($value)) {
                $attributes[$column] = json_encode($value, JSON_THROW_ON_ERROR);
            }
        }

        // "Who did this" is the device's claim, already held to the token's
        // organization (claimsActorInOrg); without one, the token's
        // membership. sync_ledger and audit_log keep the token's membership
        // regardless (recordAcceptedWrite).
        $actorColumn = SyncableTables::actorColumn($table);

        if ($actorColumn !== null && ! $this->keepsCreator($op, $table)) {
            $attributes[$actorColumn] = $attributes[$actorColumn] ?? $membershipId;
        }

        // rev is never accepted from a client under any name — the
        // enforce_row_rev() trigger (2026_09_12_000012_add_row_versioning.php)
        // overwrites it unconditionally regardless, but it is also simply
        // never placed in the attributes list to begin with.
        unset($attributes['rev']);

        return $attributes;
    }

    private function recordAcceptedWrite(array $op, string $table, int $rev, string $membershipId, string $deviceId, string $orgId, ?object $before): void
    {
        $now = now()->toIso8601String();

        // A proven op's evidence stays beside what was accepted
        // (docs/design-identity-permissions.md, 3.6); an unproven op's ledger
        // row is exactly what it was before.
        $evidence = $this->identity === null ? [] : [
            'credential_id' => $this->identity['credential_id'],
            'proof' => $this->identity['proof'],
        ];

        DB::table('sync_ledger')->insert([
            'op_id' => $op['op_id'],
            'org_id' => $orgId,
            'entity' => $table,
            'entity_id' => $op['entity_id'],
            'rev' => $rev,
            'actor_membership_id' => $membershipId,
            'device_id' => $deviceId,
            'applied_at' => $now,
            'client_created_at' => $op['created_at'],
            ...$evidence,
        ]);

        DB::table('audit_log')->insert([
            'id' => (string) Str::uuid(),
            'org_id' => $orgId,
            'actor_membership_id' => $membershipId,
            'entity' => $table,
            'entity_id' => $op['entity_id'],
            'action' => $op['action'],
            'before' => $before === null ? null : json_encode((array) $before),
            'after' => $op['action'] === 'delete' ? null : json_encode($op['payload']),
            'at' => $now,
        ]);
    }

    /**
     * A resent op is a `duplicate` only when it is the op that was applied:
     * the same entity, entity_id, action, base_rev and payload. An op_id
     * already applied with any other content is `op_id_reused`, never
     * reported as done — the content in front of us was never written.
     *
     * Nothing new is stored for this: the ledger row names the entity, the
     * entity_id and the rev the op produced (so the base_rev it was applied
     * on: none for a create, rev - 1 for an update, rev for a delete), and
     * the audit row written in the same transaction (same entity, actor and
     * instant, and a before-image at that base_rev) holds the action and the
     * payload as stored. The incoming payload is compared as it would be
     * stored (storedPayload); a delete's payload is never stored, so only its
     * other fields are compared. Both rows are read through their own RLS
     * policies (this org only).
     */
    private function matchesAppliedOp(array $op, object $applied): bool
    {
        if ($op['entity'] !== $applied->entity || strtolower($op['entity_id']) !== strtolower($applied->entity_id)) {
            return false;
        }

        $appliedRev = (int) $applied->rev;
        $appliedOnRev = match ($op['action']) {
            'create' => null,
            'update' => $appliedRev - 1,
            'delete' => $appliedRev,
        };
        $baseRev = isset($op['base_rev']) ? (int) $op['base_rev'] : null;

        if ($baseRev !== $appliedOnRev) {
            return false;
        }

        $audit = DB::table('audit_log')
            ->where('entity', $applied->entity)
            ->where('entity_id', $applied->entity_id)
            ->where('actor_membership_id', $applied->actor_membership_id)
            ->where('at', $applied->applied_at)
            ->where('action', $op['action']);

        $audit = $appliedOnRev === null
            ? $audit->whereNull('before')
            : $audit->whereRaw("(before->>'rev')::integer = ?", [$appliedOnRev]);

        if ($op['action'] === 'delete') {
            return $audit->exists();
        }

        return $audit->whereRaw('after = ?::jsonb', [json_encode($this->storedPayload($op, $op['entity']))])->exists();
    }

    /**
     * The payload as an accepted op stores it in audit_log: a practitioner's
     * null title as "" (withStoredEmptyTitle), and an append-only row's
     * update narrowed to its editable columns (applyMessageRule).
     */
    private function storedPayload(array $op, string $table): mixed
    {
        $payload = $this->withStoredEmptyTitle($op, $table)['payload'] ?? null;
        $editable = SyncableTables::APPEND_ONLY_COLUMNS[$table] ?? null;

        if ($editable !== null && $op['action'] === 'update' && is_array($payload)) {
            return array_intersect_key($payload, array_flip($editable));
        }

        return $payload;
    }

    private function rejected(array $op, string $reason): array
    {
        return ['op_id' => $op['op_id'], 'status' => 'rejected', 'reason' => $reason];
    }

    private function failed(array $op, string $reason): array
    {
        return ['op_id' => $op['op_id'], 'status' => 'failed', 'reason' => $reason];
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        return $e->getCode() === '23505';
    }

    /**
     * SQLSTATE 55000 (object_not_in_prerequisite_state) is what the state
     * triggers raise — a real Postgres error class matching these cases: the
     * operation itself is otherwise valid, the object's current state just
     * doesn't allow it. Distinct from a generic `internal_error`, since each
     * is a genuine business conflict a client's own assumptions could
     * reasonably have avoided, not a bug. Each trigger's own message maps to
     * its own reason; a 55000 with any other message stays unexpected:
     *
     * - prevent_closed_day_state_mutation()
     *   (2026_09_12_000018_lock_closed_day_state.php): `conflict_day_closed`;
     * - visit_form_revision_check()
     *   (2026_09_12_000040_create_visit_form_revisions_table.php):
     *   `correction_invalid`, `correction_not_allowed`;
     * - visit_form_data_completed_guard()
     *   (2026_09_12_000041_add_visit_form_data_completed_guard.php):
     *   `correction_required`.
     */
    private function stateViolationReason(QueryException $e): ?string
    {
        if ($e->getCode() !== '55000') {
            return null;
        }

        $message = $e->getMessage();

        if (str_contains($message, 'day_state: a closed day cannot be modified or deleted')) {
            return 'conflict_day_closed';
        }

        foreach (['correction_not_allowed', 'correction_required', 'correction_invalid'] as $reason) {
            if (str_contains($message, $reason)) {
                return $reason;
            }
        }

        return null;
    }
}
