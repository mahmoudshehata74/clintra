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
function TimeChart({ buckets, field, bars = false }: { buckets: readonly DashboardBucket[]; field: "collected" | "invoiced"; bars?: boolean }) {
  const values = buckets.map((bucket) => bucket[field]);
  const other = bars ? buckets.map((bucket) => bucket.collected) : [];
  if (!hasValues([...values, ...other])) return <EmptyChart />;
  const max = ceiling(Math.max(...values, ...other));
  const step = buckets.length > 1 ? 500 / (buckets.length - 1) : 0;
  const x = (index: number) => 65 + index * step;
  const y = (value: number) => 160 - value / max * 120;
  const every = Math.max(1, Math.ceil(buckets.length / 6));
  return <div className="overflow-x-auto">
    <svg viewBox="0 0 610 205" className="min-w-[560px] w-full" role="img" aria-label={bars ? "الفواتير والتحصيل" : "التحصيل"}>
      {[0, 0.5, 1].map((fraction) => <g key={fraction}>
        <line x1="65" x2="585" y1={y(max * fraction)} y2={y(max * fraction)} stroke="var(--color-rule)" strokeDasharray="4 4" />
        <text x="58" y={y(max * fraction) + 4} textAnchor="end" direction="ltr" fill="var(--color-muted)" fontSize="11">{compactAmount(max * fraction)}</text>
      </g>)}
      {bars ? buckets.map((bucket, index) => {
        const width = Math.min(16, 210 / buckets.length);
        return <g key={index}>
          <rect x={x(index) - width - 1} y={y(bucket.invoiced)} width={width} height={160 - y(bucket.invoiced)} fill="var(--color-copper)" rx="2"><title>{`${bucket.label}: ${amount(bucket.invoiced)} ج.م`}</title></rect>
          <rect x={x(index) + 1} y={y(bucket.collected)} width={width} height={160 - y(bucket.collected)} fill="var(--color-green)" rx="2"><title>{`${bucket.label}: ${amount(bucket.collected)} ج.م`}</title></rect>
        </g>;
      }) : <path d={buckets.map((bucket, index) => `${index ? "L" : "M"}${x(index)} ${y(bucket.collected)}`).join(" ")} fill="none" stroke="var(--color-green)" strokeWidth="3" strokeLinecap="round" strokeLinejoin="round" />}
      {buckets.map((bucket, index) => index % every === 0 || index === buckets.length - 1
        ? <text key={index} x={x(index)} y="190" textAnchor="middle" direction="ltr" fill="var(--color-muted)" fontSize="11">{bucket.label}</text> : null)}
    </svg>
  </div>;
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
function ChartCard({ title, children }: { title: string; children: React.ReactNode }) {
  return <Card><CardHead title={title} /><div className="px-2 py-3">{children}</div></Card>;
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
      <ChartCard title="التحصيل"><TimeChart buckets={summary.buckets} field="collected" /></ChartCard>
      <ChartCard title="الفواتير والتحصيل"><div className="flex gap-4 px-3 text-xs text-muted"><span><i className="me-1 inline-block size-2 rounded-sm bg-copper" />الفواتير</span><span><i className="me-1 inline-block size-2 rounded-sm bg-green" />التحصيل</span></div><TimeChart buckets={summary.buckets} field="invoiced" bars /></ChartCard>
      <ChartCard title="أكتر الخدمات دخلاً"><HorizontalBars points={summary.services} money /></ChartCard>
      <ChartCard title="التحصيل حسب طريقة الدفع"><HorizontalBars points={summary.methods} money /></ChartCard>
      <ChartCard title="مرضى جداد ومتابعة"><div className="flex gap-4 px-3 text-xs text-muted"><span><i className="me-1 inline-block size-2 rounded-sm bg-copper" />متابعة</span><span><i className="me-1 inline-block size-2 rounded-sm bg-green" />جداد</span></div><TimeChart buckets={summary.buckets.map((bucket) => ({ ...bucket, collected: bucket.newPatients, invoiced: bucket.returningPatients }))} field="invoiced" bars /></ChartCard>
      {practitionerId === null && <ChartCard title="زيارات مكتملة حسب الطبيب"><HorizontalBars points={summary.doctorVisits} /></ChartCard>}
    </div>
  </section>;
}
