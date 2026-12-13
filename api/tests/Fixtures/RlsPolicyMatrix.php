<?php

// Every public table with row level security and its foreign keys:
// table => [column => [referenced table, NOT NULL, key (column, org_id) -> (id, org_id)]].
// Generated from the catalog; RlsPolicyMatrixTest checks it against the live catalog,
// so a new table or key fails there until this list is regenerated.

return [
    'activation_codes' => [
        'created_by_membership_id' => ['memberships', false, false],
        'location_id' => ['locations', true, false],
        'org_id' => ['organizations', true, false],
        'used_by_device_id' => ['device', false, false],
    ],
    'admin_code_notices' => [
        'org_id' => ['organizations', true, false],
    ],
    'audit_log' => [
        'actor_membership_id' => ['memberships', true, false],
        'org_id' => ['organizations', true, false],
    ],
    'care_plan_items' => [
        'care_plan_id' => ['care_plans', true, false],
        'depends_on_item_id' => ['care_plan_items', false, false],
        'service_id' => ['services', true, false],
        'visit_id' => ['visits', false, false],
    ],
    'care_plans' => [
        'location_id' => ['locations', true, false],
        'org_id' => ['organizations', true, false],
        'patient_id' => ['patients', true, false],
        'practitioner_id' => ['practitioners', true, false],
        'template_id' => ['specialty_templates', true, false],
    ],
    'cash_close' => [
        'closed_by' => ['memberships', true, false],
        'location_id' => ['locations', true, false],
    ],
    'day_state' => [
        'location_id' => ['locations', true, false],
        'practitioner_id' => ['practitioners', true, false],
    ],
    'device' => [
        'location_id' => ['locations', true, false],
        'membership_id' => ['memberships', true, false],
        'org_id' => ['organizations', true, false],
        'support_code_id' => ['activation_codes', false, false],
    ],
    'device_audit_log' => [
        'actor_membership_id' => ['memberships', true, false],
        'credential_id' => ['member_credentials', false, false],
        'device_id' => ['device', true, false],
        'location_id' => ['locations', false, false],
        'org_id' => ['organizations', true, false],
        'practitioner_id' => ['practitioners', false, false],
        'pushed_by_membership_id' => ['memberships', true, false],
    ],
    'form_definitions' => [
        'template_id' => ['specialty_templates', true, false],
    ],
    'invoice_items' => [
        'invoice_id' => ['invoices', true, false],
        'service_id' => ['services', true, false],
    ],
    'invoices' => [
        'location_id' => ['locations', true, false],
        'org_id' => ['organizations', true, false],
        'patient_id' => ['patients', true, false],
        'practitioner_id' => ['practitioners', true, false],
        'visit_id' => ['visits', false, false],
    ],
    'locations' => [
        'org_id' => ['organizations', true, false],
    ],
    'login_attempts' => [
        'device_id' => ['device', true, false],
        'membership_id' => ['memberships', false, false],
        'org_id' => ['organizations', true, false],
    ],
    'member_credentials' => [
        'device_id' => ['device', true, false],
        'membership_id' => ['memberships', true, false],
        'org_id' => ['organizations', true, false],
        'revoked_by_membership_id' => ['memberships', false, false],
    ],
    'member_passwords' => [
        'membership_id' => ['memberships', true, false],
        'org_id' => ['organizations', true, false],
        'set_by_membership_id' => ['memberships', false, false],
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
        'practitioner_id' => ['practitioners', false, false],
        'user_id' => ['users', true, false],
    ],
    'message_templates' => [
        'org_id' => ['organizations', true, false],
        'updated_by' => ['memberships', true, false],
    ],
    'messages' => [
        'created_by' => ['memberships', true, false],
        'location_id' => ['locations', true, false],
        'org_id' => ['organizations', true, false],
        'patient_id' => ['patients', true, false],
        'visit_id' => ['visits', false, false],
    ],
    'organizations' => [],
    'patients' => [
        'org_id' => ['organizations', true, false],
    ],
    'payments' => [
        'created_by' => ['memberships', true, false],
        'invoice_id' => ['invoices', true, false],
        'location_id' => ['locations', true, false],
    ],
    'practitioner_locations' => [
        'location_id' => ['locations', true, false],
        'practitioner_id' => ['practitioners', true, false],
    ],
    'practitioners' => [
        'org_id' => ['organizations', true, false],
        'specialty_id' => ['specialty_templates', true, false],
        'user_id' => ['users', false, false],
    ],
    'prescription_items' => [
        'prescription_id' => ['prescriptions', true, false],
    ],
    'prescriptions' => [
        'created_by' => ['memberships', true, false],
        'location_id' => ['locations', true, false],
        'org_id' => ['organizations', true, false],
        'patient_id' => ['patients', true, false],
        'practitioner_id' => ['practitioners', true, false],
        'visit_id' => ['visits', true, false],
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
        'actor_membership_id' => ['memberships', true, false],
        'credential_id' => ['member_credentials', false, false],
        'device_id' => ['device', false, false],
        'org_id' => ['organizations', true, false],
    ],
    'sync_ops' => [
        'device_id' => ['device', true, false],
    ],
    'sync_review' => [
        'op_id' => ['sync_ops', true, false],
    ],
    'users' => [],
    'visit_form_data' => [
        'form_definition_id' => ['form_definitions', true, false],
        'visit_id' => ['visits', true, false],
    ],
    'visit_form_revisions' => [
        'corrected_by' => ['memberships', true, false],
        'device_id' => ['device', true, false],
        'org_id' => ['organizations', true, false],
        'visit_form_data_id' => ['visit_form_data', true, false],
        'visit_id' => ['visits', true, false],
    ],
    'visits' => [
        'created_by' => ['memberships', true, false],
        'location_id' => ['locations', true, false],
        'org_id' => ['organizations', true, false],
        'patient_id' => ['patients', true, false],
        'practitioner_id' => ['practitioners', true, false],
        'rescheduled_from' => ['visits', false, false],
        'service_id' => ['services', false, false],
    ],
];
