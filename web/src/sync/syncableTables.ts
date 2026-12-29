/**
 * Every table the sync endpoints carry: exactly
 * api/app/Support/Sync/SyncableTables.php's NAMES, and every entity string a
 * mutate()/runAtomicMutations() caller writes. There is no way to derive one
 * list from the other across the language boundary, so this one is kept in
 * step by hand — reviewSummary.test.ts holds every name here to an Arabic
 * label, and database.test.ts to a real local store.
 */
export const SYNCABLE_TABLES = [
  "attachments",
  "care_plan_items",
  "care_plans",
  "cash_close",
  "day_state",
  "follow_ups",
  "invoice_items",
  "invoices",
  "membership_locations",
  "membership_practitioners",
  "memberships",
  "message_templates",
  "messages",
  "patient_clinical_profiles",
  "patients",
  "payments",
  "practitioner_locations",
  "practitioners",
  "prescription_items",
  "prescription_templates",
  "prescriptions",
  "schedule_exceptions",
  "schedules",
  "service_price_overrides",
  "services",
  "turn_settings",
  "visit_form_data",
  "visit_form_revisions",
  "visit_links",
  "visits",
] as const;

export type SyncableTable = (typeof SYNCABLE_TABLES)[number];
