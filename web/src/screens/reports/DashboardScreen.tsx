import { useMemo, useState, type ReactNode } from "react";
import PageMain from "../../components/PageMain";
import ToggleGroup from "../../components/ui/ToggleGroup";
import { db } from "../../db/database";
import { useLiveQuery } from "../../db/useLiveQuery";
import type { ClinicDay } from "../../domain/time";
import DashboardSummary from "./DashboardSummary";
import { buildDashboard, type DashboardData, type DashboardPeriod } from "./dashboardModel";
import { reportsStrings } from "./strings";

const periods: { value: DashboardPeriod; label: string }[] = [
  { value: "this_month", label: "الشهر ده" },
  { value: "last_month", label: "الشهر اللي فات" },
  { value: "last_30_days", label: "آخر 30 يوم" },
  { value: "last_6_months", label: "آخر 6 شهور" },
];

export default function DashboardScreen({ orgId, today, top }: { orgId: string; today: ClinicDay; top?: ReactNode }) {
  const [period, setPeriod] = useState<DashboardPeriod>("this_month");
  const [practitionerId, setPractitionerId] = useState("");
  const source = useLiveQuery(async () => {
    const [visits, patients, invoices, invoiceItems, payments, practitioners, services, devices] = await Promise.all([
      db.visits.toArray(), db.patients.toArray(), db.invoices.toArray(), db.invoice_items.toArray(),
      db.payments.toArray(), db.practitioners.toArray(), db.services.toArray(), db.device.toArray(),
    ]);
    const device = devices.find((row) => row.org_id === orgId);
    return { data: { visits, patients, invoices, invoiceItems, payments, practitioners, services }, incomplete: Boolean(device?.token && (device.pull_cursor === null || device.pull_has_more)) };
  }, [orgId]);
  const data: DashboardData | undefined = source?.data;
  const summary = useMemo(() => data ? buildDashboard(data, orgId, today, period, practitionerId || null) : null,
    [data, orgId, today, period, practitionerId]);
  return <PageMain className="space-y-4 pt-6 pb-16">
    {top}
    <div className="space-y-3">
      <ToggleGroup variant="filter" label="الفترة" value={period} onChange={setPeriod} options={periods} />
      <ToggleGroup variant="filter" label={reportsStrings.doctorLabel} value={practitionerId} onChange={setPractitionerId}
        options={[{ value: "", label: reportsStrings.allDoctors }, ...(summary?.doctors ?? []).map((doctor) => ({ value: doctor.id, label: doctor.label }))]} />
    </div>
    {summary ? <DashboardSummary summary={summary} practitionerId={practitionerId || null} incomplete={source?.incomplete ?? false} /> : <p className="text-sm text-muted">{reportsStrings.loadingLabel}</p>}
  </PageMain>;
}
