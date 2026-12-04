import Ltr from "../../components/Ltr";
import Card, { CardHead } from "../../components/ui/Card";
import type { Piastres } from "../../domain/money";
import { formatMoneyAmount } from "../money";
import type { DashboardBucket, DashboardPoint, DashboardSummary as Summary } from "./dashboardModel";

const amount = (value: number) => formatMoneyAmount(value as Piastres);
function compactAmount(value: number): string {
  const pounds = value / 100;
  if (Math.abs(pounds) >= 1_000_000) return `${Number((pounds / 1_000_000).toFixed(1))} مليون`;
  if (Math.abs(pounds) >= 1_000) return `${Number((pounds / 1_000).toFixed(1))} ألف`;
  return amount(value);
}
const hasValues = (points: readonly number[]) => points.some((value) => value > 0);
function ceiling(max: number) {
  if (max <= 0) return 1;
  const base = 10 ** Math.floor(Math.log10(max));
  return [1, 2, 5, 10].map((step) => step * base).find((step) => step >= max) ?? base * 10;
}
function Metric({ label, value, money, caption }: { label: string; value: string; money?: boolean; caption?: string }) {
  return <Card><div className="px-4 py-3"><dt className="text-xs font-semibold text-muted">{label}</dt><dd className="mt-2 text-2xl font-bold text-text"><Ltr>{value}</Ltr>{money && <span className="ms-1 text-sm">ج.م</span>}</dd>{caption && <p className="mt-1 text-xs text-muted">{caption}</p>}</div></Card>;
}
function EmptyChart() {
  return <p className="flex min-h-32 items-center justify-center text-sm text-muted">مفيش بيانات في الفترة دي</p>;
}
function TimeChart({ buckets, field = "collected", mode, label, money = true }: { buckets: readonly DashboardBucket[]; field?: "collected" | "invoiced"; mode: "line" | "bars" | "grouped"; label: string; money?: boolean }) {
  const values = buckets.map((bucket) => bucket[field]);
  const other = mode === "grouped" ? buckets.map((bucket) => bucket.collected) : [];
  if (!hasValues([...values, ...other])) return <EmptyChart />;
  const max = ceiling(Math.max(...values, ...other));
  const y = (value: number) => 160 - value / max * 120;
  const plot = (compact: boolean) => {
    const left = 94;
    const right = compact ? 340 : 575;
    const barWidth = mode === "line" ? 0 : Math.min(16, Math.max(2, (right - left) / buckets.length / (mode === "grouped" ? 2 : 1) - 2));
    const groupMargin = mode === "grouped" ? barWidth + 1 : barWidth / 2;
    const x = (index: number) => buckets.length === 1 ? (left + right) / 2
      : left + groupMargin + index * (right - left - groupMargin * 2) / (buckets.length - 1);
    const every = Math.max(1, Math.ceil(buckets.length / 6));
    const labels = compact
      ? new Set([0, Math.floor((buckets.length - 1) / 2), buckets.length - 1])
      : new Set(buckets.map((_, index) => index).filter((index) => index % every === 0 || index === buckets.length - 1));
    return <svg viewBox={`0 0 ${compact ? 375 : 610} 205`} className={compact ? "block w-full sm:hidden" : "hidden w-full sm:block"} role="img" aria-label={label}>
      {[0, 0.5, 1].map((fraction) => <g key={fraction}>
        <line x1={left} x2={right} y1={y(max * fraction)} y2={y(max * fraction)} stroke="var(--color-rule)" strokeDasharray="4 4" />
        <text x={left - 18} y={y(max * fraction) + 4} textAnchor="end" direction="ltr" fill="var(--color-muted)" fontSize="11">{money ? compactAmount(max * fraction) : max * fraction}</text>
      </g>)}
      {mode === "grouped" ? buckets.map((bucket, index) => <g key={index}>
          <rect x={x(index) - barWidth - 1} y={y(bucket.invoiced)} width={barWidth} height={160 - y(bucket.invoiced)} fill="var(--color-copper)" rx="2"><title>{`${bucket.label}: ${money ? `${amount(bucket.invoiced)} ج.م` : bucket.invoiced}`}</title></rect>
          <rect x={x(index) + 1} y={y(bucket.collected)} width={barWidth} height={160 - y(bucket.collected)} fill="var(--color-green)" rx="2"><title>{`${bucket.label}: ${money ? `${amount(bucket.collected)} ج.م` : bucket.collected}`}</title></rect>
        </g>
      ) : mode === "bars" ? buckets.map((bucket, index) => <rect key={index} x={x(index) - barWidth / 2} y={y(bucket[field])} width={barWidth} height={160 - y(bucket[field])} fill="var(--color-green)" rx="2"><title>{`${bucket.label}: ${amount(bucket[field])} ج.م`}</title></rect>)
        : <path d={buckets.map((bucket, index) => `${index ? "L" : "M"}${x(index)} ${y(bucket.collected)}`).join(" ")} fill="none" stroke="var(--color-green)" strokeWidth="3" strokeLinecap="round" strokeLinejoin="round" />}
      {buckets.map((bucket, index) => labels.has(index)
        ? <text key={index} x={x(index)} y="190" textAnchor="middle" direction="ltr" fill="var(--color-muted)" fontSize="11">{bucket.label}</text> : null)}
    </svg>;
  };
  return <div>{plot(true)}{plot(false)}</div>;
}
function HorizontalBars({ points, money = false }: { points: readonly DashboardPoint[]; money?: boolean }) {
  if (!hasValues(points.map((point) => point.value))) return <EmptyChart />;
  const max = Math.max(...points.map((point) => point.value));
  return <div className="space-y-3 px-4 py-4">
    {points.filter((point) => point.value > 0).map((point) => <div key={point.label}>
      <div className="mb-1 flex justify-between gap-2 text-xs text-muted"><span className="min-w-0 truncate" title={point.label}>{point.label}</span><span><Ltr>{money ? compactAmount(point.value) : point.value}</Ltr>{money && " ج.م"}</span></div>
      <div className="h-2 rounded-full bg-field"><div className="h-full rounded-full bg-green" style={{ width: `${point.value / max * 100}%` }} /></div>
    </div>)}
  </div>;
}
function ChartCard({ title, children, className }: { title: string; children: React.ReactNode; className?: string }) {
  return <Card className={className}><CardHead title={title} /><div className="px-2 py-3">{children}</div></Card>;
}
export default function DashboardSummary({ summary, practitionerId, incomplete }: { summary: Summary; practitionerId: string | null; incomplete: boolean }) {
  return <section aria-label="لوحة المعلومات" className="space-y-4">
    <p className="text-xs text-muted">{incomplete ? "لسه بيتم تحميل البيانات القديمة، الأرقام ممكن تكون ناقصة" : "الأرقام من السجلات الموجودة على الجهاز"}</p>
    <dl className="grid grid-cols-2 gap-2 md:grid-cols-3 xl:grid-cols-5">
      <Metric label="زيارات اكتملت" value={String(summary.completedVisits)} />
      <Metric label="مرضى جداد" value={String(summary.newPatients)} />
      <Metric label="التحصيل" value={amount(summary.collected)} money />
      <Metric label="مستحقات الفواتير" value={amount(summary.outstanding)} money caption="على مدار الوقت كله" />
      <Metric label="نسبة عدم الحضور" value={summary.noShowRate === null ? "—" : `${summary.noShowRate}%`} />
    </dl>
    <div className="grid gap-3.5 lg:grid-cols-2">
      <ChartCard title="التحصيل"><TimeChart buckets={summary.buckets} mode={summary.granularity === "day" ? "bars" : "line"} label="التحصيل" /></ChartCard>
      <ChartCard title="الفواتير والتحصيل"><div className="flex gap-4 px-3 text-xs text-muted"><span><i className="me-1 inline-block size-2 rounded-sm bg-copper" />الفواتير</span><span><i className="me-1 inline-block size-2 rounded-sm bg-green" />التحصيل</span></div><TimeChart buckets={summary.buckets} field="invoiced" mode="grouped" label="الفواتير والتحصيل" /></ChartCard>
      <ChartCard title="أكتر الخدمات دخلاً"><HorizontalBars points={summary.services} money /></ChartCard>
      <ChartCard title="التحصيل حسب طريقة الدفع"><HorizontalBars points={summary.methods} money /></ChartCard>
      <ChartCard title="مرضى جداد ومتابعة" className={practitionerId !== null ? "lg:col-span-2" : undefined}><div className="flex gap-4 px-3 text-xs text-muted"><span><i className="me-1 inline-block size-2 rounded-sm bg-copper" />متابعة</span><span><i className="me-1 inline-block size-2 rounded-sm bg-green" />جداد</span></div><TimeChart buckets={summary.buckets.map((bucket) => ({ ...bucket, collected: bucket.newPatients, invoiced: bucket.returningPatients }))} field="invoiced" mode="grouped" label="مرضى جداد ومتابعة" money={false} /></ChartCard>
      {practitionerId === null && <ChartCard title="زيارات مكتملة حسب الطبيب"><HorizontalBars points={summary.doctorVisits} /></ChartCard>}
    </div>
  </section>;
}
