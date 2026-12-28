import type { VisitResponse, VisitResponseKind } from "../db/types";

/** Each visit's latest answer to its confirmation link or WhatsApp button (P9): the latest one wins. */
export function latestResponses(rows: readonly Pick<VisitResponse, "visit_id" | "response" | "created_at" | "id">[]): Map<string, VisitResponseKind> {
  const latest = new Map<string, Pick<VisitResponse, "response" | "created_at" | "id">>();
  for (const row of rows) {
    const held = latest.get(row.visit_id);
    if (!held || row.created_at > held.created_at || (row.created_at === held.created_at && row.id > held.id)) {
      latest.set(row.visit_id, row);
    }
  }
  return new Map([...latest].map(([visitId, row]) => [visitId, row.response]));
}
