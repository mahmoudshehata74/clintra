<?php

use App\Support\Sync\SupportAccess;
use App\Support\Sync\SyncableTables;

/**
 * Every text and JSON column of a synced table is classified for support
 * sessions: redacted as clinical (SupportAccess::CLINICAL_COLUMNS), withheld
 * as a credential, part of an entity support never receives, or listed here
 * as not clinical. A new free-text column fails this test until someone
 * decides which it is.
 */
const SUPPORT_NOT_CLINICAL = [
    // Fixed vocabularies the database checks.
    'care_plan_items.status', 'care_plans.status', 'follow_ups.closed_reason', 'follow_ups.status', 'invoices.status', 'memberships.location_scope',
    'memberships.practitioner_scope', 'memberships.role', 'message_templates.key', 'messages.channel',
    'messages.template_key', 'payments.method', 'schedule_exceptions.type', 'schedules.mode',
    'schedules.next_mode', 'visits.source', 'visits.status', 'attachments.kind', 'attachments.mime',
    // Fixed vocabularies the applications hold: permission keys and the patient's gender.
    'memberships.permissions', 'patients.gender',
    // Who and what: support identifies people, services and documents by them.
    'memberships.display_name', 'memberships.username', 'patients.full_name', 'patients.phone', 'messages.phone',
    'practitioners.full_name', 'practitioners.title', 'practitioners.syndicate_number', 'services.name',
    'payments.receipt_number',
    // A file's fingerprint: says nothing of its content.
    'attachments.sha256',
    // A confirmation link's token hash (P9): not clinical, and never the token itself.
    'visit_links.token_hash',
];

test('every text or JSON column of a synced table is classified for support sessions', function () {
    $columns = collect($this->asOwner()->select(
        "SELECT table_name || '.' || column_name AS name FROM information_schema.columns
         WHERE table_schema = 'public' AND table_name = ANY (?::text[])
           AND (data_type IN ('text', 'character varying', 'character', 'json', 'jsonb', 'ARRAY', 'USER-DEFINED')
                OR udt_name IN ('citext', 'xml')) ORDER BY 1",
        ['{'.implode(',', SyncableTables::NAMES).'}'],
    ))->pluck('name');

    $classified = collect([
        ...collect(SupportAccess::CLINICAL_COLUMNS)->flatMap(fn (array $cols, string $table) => array_map(fn ($c) => "{$table}.{$c}", $cols)),
        ...collect(SupportAccess::CREDENTIAL_COLUMNS)->flatMap(fn (array $cols, string $table) => array_map(fn ($c) => "{$table}.{$c}", $cols)),
        ...SUPPORT_NOT_CLINICAL,
    ]);
    $unclassified = $columns->reject(fn (string $column) => $classified->contains($column)
        || SupportAccess::omitsEntity(explode('.', $column)[0]));

    expect($unclassified->values()->all())->toBe([]);
    // And nothing is listed that no longer exists.
    expect($classified->reject(fn (string $column) => $columns->contains($column))->values()->all())->toBe([]);
});
