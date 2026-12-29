<?php

// Every public table with row level security and its foreign keys:
// table => [column => [referenced table, NOT NULL, key (column, org_id) -> (id, org_id)]].
// Generated from the catalog; RlsPolicyMatrixTest checks it against the live catalog,
// so a new table or key fails there until this list is regenerated.

return [
    'activation_codes' => [
        'created_by_membership_id' => ['memberships', false, true],
        'location_id' => ['locations', true, true],
        'org_id' => ['organizations', true, false],
        'used_by_device_id' => ['device', false, true],
    ],
    'admin_code_notices' => [
        'org_id' => ['organizations', true, false],
    ],
    'attachment_files' => [
        'attachment_id' => ['attachments', true, true],
        'org_id' => ['organizations', true, false],
    ],
    'attachments' => [
        'created_by' => ['memberships', true, true],
        'location_id' => ['locations', true, true],
        'org_id' => ['organizations', true, false],
        'patient_id' => ['patients', true, true],
        'removed_by' => ['memberships', false, true],
        'visit_id' => ['visits', false, true],
    ],
    'audit_log' => [
        'actor_membership_id' => ['memberships', true, true],
        'org_id' => ['organizations', true, false],
    ],
    'auto_messages' => [
        'location_id' => ['locations', true, true],
        'org_id' => ['organizations', true, false],
        'patient_id' => ['patients', true, true],
        'visit_id' => ['visits', true, true],
    ],
    'care_plan_items' => [
        'care_plan_id' => ['care_plans', true, false],
        'depends_on_item_id' => ['care_plan_items', false, false],
        'service_id' => ['services', true, false],
        'visit_id' => ['visits', false, false],
    ],
    'care_plans' => [
        'location_id' => ['locations', true, true],
        'org_id' => ['organizations', true, false],
        'patient_id' => ['patients', true, true],
        'practitioner_id' => ['practitioners', true, true],
        'template_id' => ['specialty_templates', true, false],
    ],
    'cash_close' => [
        'closed_by' => ['memberships', true, false],
        'location_id' => ['locations', true, false],
    ],
    'clinic_message_settings' => [
        'org_id' => ['organizations', true, false],
    ],
    'clinic_review_settings' => [
        'org_id' => ['organizations', true, false],
    ],
    'day_state' => [
        'location_id' => ['locations', true, false],
        'practitioner_id' => ['practitioners', true, false],
    ],
    'device' => [
        'location_id' => ['locations', true, true],
        'membership_id' => ['memberships', true, true],
        'org_id' => ['organizations', true, false],
        'support_code_id' => ['activation_codes', false, true],
    ],
    'device_audit_log' => [
        'actor_membership_id' => ['memberships', true, true],
        'credential_id' => ['member_credentials', false, true],
        'device_id' => ['device', true, true],
        'location_id' => ['locations', false, true],
        'org_id' => ['organizations', true, false],
        'practitioner_id' => ['practitioners', false, true],
        'pushed_by_membership_id' => ['memberships', true, true],
    ],
    'device_syncs' => [
        'device_id' => ['device', true, true],
        'location_id' => ['locations', true, true],
        'org_id' => ['organizations', true, false],
    ],
    'follow_ups' => [
        'closed_by' => ['memberships', false, true],
        'created_by' => ['memberships', true, true],
        'location_id' => ['locations', true, true],
        'org_id' => ['organizations', true, false],
        'patient_id' => ['patients', true, true],
        'practitioner_id' => ['practitioners', true, true],
        'visit_id' => ['visits', true, true],
    ],
    'form_definitions' => [
        'template_id' => ['specialty_templates', true, false],
    ],
    'invoice_items' => [
        'invoice_id' => ['invoices', true, false],
        'service_id' => ['services', true, false],
    ],
    'invoices' => [
        'location_id' => ['locations', true, true],
        'org_id' => ['organizations', true, false],
        'patient_id' => ['patients', true, true],
        'practitioner_id' => ['practitioners', true, true],
        'visit_id' => ['visits', false, true],
    ],
    'locations' => [
        'org_id' => ['organizations', true, false],
    ],
    'login_attempts' => [
        'device_id' => ['device', true, true],
        'membership_id' => ['memberships', false, true],
        'org_id' => ['organizations', true, false],
    ],
    'member_credentials' => [
        'device_id' => ['device', true, true],
        'membership_id' => ['memberships', true, true],
        'org_id' => ['organizations', true, false],
        'revoked_by_membership_id' => ['memberships', false, true],
    ],
    'member_passwords' => [
        'membership_id' => ['memberships', true, true],
        'org_id' => ['organizations', true, false],
        'set_by_membership_id' => ['memberships', false, true],
    ],
    'membership_locations' => [
        'location_id' => ['locations', true, false],
        'membership_id' => ['memberships', true, false],
    ],
    'membership_practitioners' => [
        'membership_id' => ['memberships', true, false],
        'practitioner_id' => ['practitioners', true, false],
    ],
    'memberships' => [
        'org_id' => ['organizations', true, false],
        'practitioner_id' => ['practitioners', false, true],
        'user_id' => ['users', true, true],
    ],
    'message_templates' => [
        'org_id' => ['organizations', true, false],
        'updated_by' => ['memberships', true, true],
    ],
    'messages' => [
        'created_by' => ['memberships', true, true],
        'location_id' => ['locations', true, true],
        'org_id' => ['organizations', true, false],
        'patient_id' => ['patients', true, true],
        'visit_id' => ['visits', false, true],
    ],
    'organizations' => [],
    'patient_clinical_profiles' => [
        'org_id' => ['organizations', true, false],
        'patient_id' => ['patients', true, true],
        'review_consent_by' => ['memberships', false, true],
        'updated_by' => ['memberships', true, true],
    ],
    'patients' => [
        'org_id' => ['organizations', true, false],
    ],
    'payments' => [
        'created_by' => ['memberships', true, false],
        // Bound to the invoice's branch (2026_09_12_000084).
        'invoice_id' => ['invoices', true, true],
        'location_id' => ['locations', true, false],
    ],
    'practitioner_locations' => [
        'location_id' => ['locations', true, false],
        'practitioner_id' => ['practitioners', true, false],
    ],
    'practitioners' => [
        'org_id' => ['organizations', true, false],
        'specialty_id' => ['specialty_templates', true, false],
        'user_id' => ['users', false, true],
    ],
    'prescription_items' => [
        'prescription_id' => ['prescriptions', true, false],
    ],
    'prescription_templates' => [
        'created_by' => ['memberships', true, true],
        'org_id' => ['organizations', true, false],
        'practitioner_id' => ['practitioners', true, true],
    ],
    'prescriptions' => [
        'created_by' => ['memberships', true, true],
        'location_id' => ['locations', true, true],
        'org_id' => ['organizations', true, false],
        'patient_id' => ['patients', true, true],
        'practitioner_id' => ['practitioners', true, true],
        'visit_id' => ['visits', true, true],
    ],
    'schedule_exceptions' => [
        'practitioner_id' => ['practitioners', true, false],
    ],
    'schedules' => [
        'location_id' => ['locations', true, false],
        'practitioner_id' => ['practitioners', true, false],
    ],
    'service_price_overrides' => [
        'location_id' => ['locations', false, false],
        'practitioner_id' => ['practitioners', false, false],
        'service_id' => ['services', true, false],
    ],
    'services' => [
        'org_id' => ['organizations', true, false],
    ],
    'specialty_templates' => [
        'org_id' => ['organizations', false, false],
    ],
    'sync_ledger' => [
        'actor_membership_id' => ['memberships', true, true],
        'credential_id' => ['member_credentials', false, true],
        'device_id' => ['device', false, true],
        'org_id' => ['organizations', true, false],
    ],
    'sync_ops' => [
        'device_id' => ['device', true, false],
    ],
    'sync_review' => [
        'op_id' => ['sync_ops', true, false],
    ],
    'turn_settings' => [
        'location_id' => ['locations', true, true],
        'org_id' => ['organizations', true, false],
        'updated_by' => ['memberships', true, true],
    ],
    'users' => [
        'org_id' => ['organizations', true, false],
    ],
    'visit_form_data' => [
        'form_definition_id' => ['form_definitions', true, false],
        'visit_id' => ['visits', true, false],
    ],
    'visit_form_revisions' => [
        'corrected_by' => ['memberships', true, true],
        'device_id' => ['device', true, true],
        'org_id' => ['organizations', true, false],
        'visit_form_data_id' => ['visit_form_data', true, false],
        'visit_id' => ['visits', true, true],
    ],
    'visit_links' => [
        'created_by' => ['memberships', true, true],
        'org_id' => ['organizations', true, false],
        'visit_id' => ['visits', true, true],
    ],
    'visit_responses' => [
        'link_id' => ['visit_links', false, true],
        'org_id' => ['organizations', true, false],
        'visit_id' => ['visits', true, true],
    ],
    'visit_review_marks' => [
        'marked_by' => ['memberships', true, true],
        'org_id' => ['organizations', true, false],
        'review_id' => ['visit_reviews', true, true],
    ],
    'visit_reviews' => [
        'location_id' => ['locations', true, true],
        'org_id' => ['organizations', true, false],
        'patient_id' => ['patients', true, true],
        'practitioner_id' => ['practitioners', true, true],
        'requested_by' => ['memberships', true, true],
        'visit_id' => ['visits', true, true],
    ],
    'visits' => [
        'care_plan_item_id' => ['care_plan_items', false, false],
        'created_by' => ['memberships', true, true],
        'location_id' => ['locations', true, true],
        'org_id' => ['organizations', true, false],
        'patient_id' => ['patients', true, true],
        'practitioner_id' => ['practitioners', true, true],
        'rescheduled_from' => ['visits', false, true],
        'service_id' => ['services', false, true],
    ],
];
