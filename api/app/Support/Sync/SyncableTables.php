<?php

namespace App\Support\Sync;

/**
 * The syncable-table list is exactly the entity strings
 * web/src/db/mutate.ts callers pass to mutate()/applyEntityWrite() today
 * — not the full docs/schema.md v1 table list (see
 * 2026_09_12_000012_add_row_versioning.php's own report for how this was
 * derived and why `users` is deliberately excluded). Every table here
 * carries a server-assigned `rev` column — from that migration, or, for
 * prescriptions and prescription_items, from the migration that created
 * them (2026_09_12_000026_create_prescriptions_tables.php), and, for
 * practitioners, from 2026_09_12_000027_add_profile_and_rev_to_practitioners.php,
 * and, for messages and message_templates, from
 * 2026_09_12_000029_create_messages_tables.php, and, for care_plans and
 * care_plan_items, from 2026_09_12_000030_make_care_plans_syncable.php, and,
 * for visit_form_revisions, from
 * 2026_09_12_000040_create_visit_form_revisions_table.php.
 */
class SyncableTables
{
    public const NAMES = [
        'attachments', 'care_plan_items', 'care_plans', 'cash_close', 'day_state', 'follow_ups', 'invoice_items', 'invoices',
        'membership_locations', 'membership_practitioners', 'memberships',
        'message_templates', 'messages', 'patient_clinical_profiles', 'patients', 'payments',
        'practitioner_locations', 'practitioners', 'prescription_items', 'prescription_templates', 'prescriptions',
        'schedule_exceptions', 'schedules',
        'service_price_overrides', 'services', 'turn_settings', 'visit_form_data', 'visit_form_revisions', 'visit_links', 'visits',
    ];

    /**
     * Tables a device pulls but never pushes (docs/design-phase-2-4.md, P6):
     * a clinic's own specialty forms, written only by publish_form() and
     * archive_form() (FormsController) with null-device ledger rows; and the
     * answers to a confirmation link (P9), written only by link_respond() and
     * the WhatsApp webhook. A push naming one is refused like any table not
     * in NAMES.
     */
    public const PULL_ONLY = ['auto_messages', 'form_definitions', 'specialty_templates', 'visit_responses'];

    /**
     * Tables whose payload carries a direct `org_id` column — checked
     * explicitly against current_org() before any write is attempted
     * (docs/sync-plan.md's Q12: "reject an op whose payload names a
     * different org rather than silently substituting"). Tables not
     * listed here have no direct org_id in their payload at all; a
     * cross-org attempt against one of those is instead caught by RLS's
     * own WITH CHECK policy (transitively, via location_id/practitioner_id/
     * etc.) and surfaces as a generic `failed` — see
     * SyncPushController::isRlsRefusal().
     */
    public const DIRECT_ORG_ID_TABLES = ['attachments', 'care_plans', 'follow_ups', 'invoices', 'memberships', 'message_templates', 'messages', 'patient_clinical_profiles', 'patients', 'practitioners', 'prescription_templates', 'prescriptions', 'services', 'turn_settings', 'visit_form_revisions', 'visit_links', 'visits'];

    /**
     * table => the payload column naming the acting membership: the person
     * signed in on the device. Kept from the payload when it names a
     * membership of the token's organization, refused as `actor_not_in_org`
     * when it names anything else, and the token's membership when absent
     * (SyncOpApplier::claimsActorInOrg). Attribution only — no permission
     * check reads it; audit_log.actor_membership_id and
     * sync_ledger.actor_membership_id stay the token's (api/docs/rls.md's
     * "Actor attribution").
     */
    public const ACTOR_COLUMNS = [
        'cash_close' => 'closed_by',
        'message_templates' => 'updated_by',
        'turn_settings' => 'updated_by',
        'messages' => 'created_by',
        'patient_clinical_profiles' => 'updated_by',
        'payments' => 'created_by',
        'prescription_templates' => 'created_by',
        'prescriptions' => 'created_by',
        'visit_form_revisions' => 'corrected_by',
        'visit_links' => 'created_by',
        'visits' => 'created_by',
    ];

    /**
     * table => one or more alternative column sets backing a slot-style
     * unique constraint — "two different rows compete for the same key"
     * (docs/sync-plan.md's Q4). `visits` has two, mirroring its two real
     * booking modes (slots vs. queue). Every other table's edits are
     * detected by `rev` alone; invoices', payments' and prescriptions' own
     * natural key (their number within a device's series) is not a slot two
     * devices compete for — see NUMBER_CONSTRAINTS below.
     *
     * @var array<string, list<list<string>>>
     */
    public const SLOT_CONSTRAINTS = [
        'day_state' => [
            ['practitioner_id', 'location_id', 'date'],
        ],
        'visits' => [
            ['practitioner_id', 'visit_date', 'position'],
            ['practitioner_id', 'visit_date', 'unique_scheduled_at'],
        ],
    ];

    /**
     * table => the columns that make up a row's printed number. These are
     * minted on the device inside its own number series (device.series —
     * docs/schema.md's v16 additions) and never change once written: an
     * update touching any of them is rejected as `number_immutable`.
     *
     * @var array<string, list<string>>
     */
    public const NUMBER_COLUMNS = [
        'invoices' => ['series', 'number', 'issued_year'],
        'payments' => ['series', 'receipt_number'],
        'prescriptions' => ['series', 'number', 'issued_year'],
    ];

    /**
     * table => the unique constraint backing that number
     * (2026_09_12_000024_add_device_number_series.php,
     * 2026_09_12_000026_create_prescriptions_tables.php). A violation of it
     * is `conflict_number_taken`, never `conflict_already_exists` — the
     * row it collided with is a different entity.
     *
     * @var array<string, string>
     */
    public const NUMBER_CONSTRAINTS = [
        'invoices' => 'invoices_location_id_issued_year_series_number_unique',
        'payments' => 'payments_location_id_series_receipt_number_unique',
        'prescriptions' => 'prescriptions_location_id_issued_year_series_number_unique',
    ];

    /**
     * table => [unique constraint => rejection reason] for a table's other
     * one-row-per-parent rules. A create that violates one collided with a
     * *different* entity holding the same parent, so it gets its own
     * reason, never conflict_already_exists (which means "this entity_id
     * already has a row").
     *
     * @var array<string, array<string, string>>
     */
    public const PARENT_UNIQUE_CONSTRAINTS = [
        'prescriptions' => ['prescriptions_visit_id_unique' => 'conflict_visit_has_prescription'],
        'follow_ups' => ['follow_ups_visit_id_unique' => 'conflict_visit_has_follow_up'],
        // Not a parent: one active saved list per name for a practitioner. The rule checks it first; this
        // names the reason when two pushes race past that check.
        'prescription_templates' => ['prescription_templates_active_name_unique' => 'conflict_template_name_taken'],
        'patient_clinical_profiles' => ['patient_clinical_profiles_patient_id_unique' => 'conflict_patient_has_profile'],
    ];

    /**
     * child table => [its parent table, the child's column naming the
     * parent]: a child row may not be created, updated or deleted once its
     * parent is printed (SyncOpApplier's printed lock, docs/schema.md's
     * v17 additions).
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const PRINTED_LOCK_CHILDREN = [
        'prescription_items' => ['prescriptions', 'prescription_id'],
    ];

    /** Tables whose rows are locked once their own printed_at is set. */
    public const PRINTED_LOCK_TABLES = ['prescriptions'];

    /**
     * table => the only columns a pushed update may change. Rows of these
     * tables are created only by provisioning, never pushed: a create or a
     * delete is refused, and so is an update whose payload names any other
     * column with a value different from the stored one
     * (`practitioner_not_editable` — SyncOpApplier's profile rule,
     * docs/schema.md's v18 additions).
     *
     * @var array<string, list<string>>
     */
    public const PROFILE_ONLY_COLUMNS = [
        'practitioners' => ['full_name', 'title', 'syndicate_number', 'specialty_id'],
    ];

    /**
     * table => the only columns a pushed update may change, for tables whose
     * rows are otherwise written once and never deleted: an update naming
     * any other column with a value different from the stored one, and
     * every delete, is refused (`message_immutable` — SyncOpApplier's
     * message rule, docs/schema.md's v19 additions). The actor column is
     * the creator's and is not overwritten by a later update.
     *
     * @var array<string, list<string>>
     */
    public const APPEND_ONLY_COLUMNS = [
        'messages' => ['marked_sent_at'],
    ];

    /**
     * table => the statuses a pushed row may store (`care_plan_invalid`
     * otherwise — SyncOpApplier's care plan rule, docs/schema.md's v20
     * additions). Every other state a plan or a session shows (completed,
     * stalled, done, booked, suggested) is derived on the device, never
     * stored.
     *
     * @var array<string, list<string>>
     */
    public const CARE_PLAN_STATUSES = [
        'care_plans' => ['active', 'stopped'],
        'care_plan_items' => ['planned', 'skipped'],
    ];

    /**
     * The care_plan_items columns that never change once the session is
     * written: which plan it belongs to, its service and its place in the
     * plan. An update changing any of them is `care_plan_immutable`.
     */
    public const CARE_PLAN_ITEM_FIXED_COLUMNS = ['care_plan_id', 'service_id', 'sequence'];

    /** Every template key a message may be written from (web/src/domain/messageTemplates.ts). */
    public const MESSAGE_TEMPLATE_KEYS = [
        'booking_confirmation', 'appointment_reminder', 'post_visit_followup',
        'care_plan_session_reminder', 'balance_reminder', 'followup_due', 'turn_near', 'doctor_late', 'custom',
    ];

    /** The template keys an organization may override (message_templates.key): every key but "custom". */
    public const EDITABLE_TEMPLATE_KEYS = [
        'booking_confirmation', 'appointment_reminder', 'post_visit_followup',
        'care_plan_session_reminder', 'balance_reminder', 'followup_due', 'turn_near', 'doctor_late',
    ];

    /** Why a follow-up was closed (follow_ups.closed_reason, docs/design-phase-2-4.md's P1). */
    public const FOLLOW_UP_CLOSE_REASONS = ['not_needed', 'refused', 'unreachable'];

    /** The visit states in which its practitioner sets or changes the follow-up. */
    public const FOLLOW_UP_VISIT_STATUSES = ['in_room', 'completed'];

    /** A saved prescription list's limits (prescription_templates, docs/design-phase-2-4.md's P3). */
    public const PRESCRIPTION_TEMPLATE_MAX_ITEMS = 20;

    public const PRESCRIPTION_TEMPLATE_NAME_MAX_LENGTH = 80;

    /** The keys a saved list's item may hold: the prescription_items columns a doctor types. */
    public const PRESCRIPTION_TEMPLATE_ITEM_KEYS = ['name', 'form', 'instructions', 'duration', 'duration_days', 'is_ongoing', 'note'];

    /** The longest number of days a prescribed drug runs (prescription_items.duration_days). */
    public const PRESCRIPTION_MAX_DURATION_DAYS = 730;

    /** An attachment's kinds, types and limits (attachments, docs/design-phase-2-4.md's P7). */
    public const ATTACHMENT_KINDS = ['photo', 'xray', 'lab', 'report', 'other'];

    public const ATTACHMENT_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];

    public const ATTACHMENT_TITLE_MAX = 120;

    public const ATTACHMENT_MAX_BYTES = 8 * 1024 * 1024;

    public const ATTACHMENT_THUMB_MAX_BYTES = 60 * 1024;

    /** A clinical profile's limits (patient_clinical_profiles, docs/design-phase-2-4.md's P5). */
    public const PROFILE_MAX_ALLERGIES = 20;

    public const PROFILE_MAX_CONDITIONS = 20;

    public const PROFILE_MAX_MEDICATIONS = 30;

    public const PROFILE_TEXT_MAX_LENGTH = 200;

    /** A patient's answer to the visit review (patient_clinical_profiles.review_consent, AI.md). */
    public const REVIEW_CONSENT_VALUES = ['yes', 'no'];

    /** The general form's answers to "حمل" (visit_form_data.data.pregnancy). */
    public const PREGNANCY_VALUES = ['yes', 'no', 'unknown'];

    /** The general form's text keys besides the vitals: what the front desk may never write. */
    public const GENERAL_FORM_TEXT_KEYS = ['complaint', 'exam', 'investigations', 'pregnancy', 'diagnosis'];

    /** The longest template body the push endpoint accepts, in characters. */
    public const TEMPLATE_BODY_MAX_LENGTH = 4000;

    public static function isCarePlanTable(string $table): bool
    {
        return array_key_exists($table, self::CARE_PLAN_STATUSES);
    }

    public static function hasNumberSeries(string $table): bool
    {
        return array_key_exists($table, self::NUMBER_COLUMNS);
    }

    public static function isSlotTable(string $table): bool
    {
        return array_key_exists($table, self::SLOT_CONSTRAINTS);
    }

    public static function hasDirectOrgId(string $table): bool
    {
        return in_array($table, self::DIRECT_ORG_ID_TABLES, true);
    }

    public static function actorColumn(string $table): ?string
    {
        return self::ACTOR_COLUMNS[$table] ?? null;
    }
}
