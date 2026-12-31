import { useEffect, useState } from "react";
import { formatAppBarDate } from "../../components/appBarDate";
import Ltr from "../../components/Ltr";
import Badge from "../../components/ui/Badge";
import Button from "../../components/ui/Button";
import { CardFooter } from "../../components/ui/Card";
import { SheetPanelCloseButton } from "../../components/ui/SheetPanel";
import { findAuditEntry } from "../../db/auditEntries";
import { db } from "../../db/database";
import { formatMoneyAmount } from "../money";
import { calendarDayInCairo, clinicDay, clockTimeInCairo, formatCairoDisplayDate } from "../../domain/time";
import { useLiveQuery } from "../../db/useLiveQuery";
import { voidInvoice } from "../../db/invoiceVoid";
import { isInvoiceDayClosed } from "../../db/invoiceItems";
import { invoiceItemEditRefusal, type InvoiceItemEditRefusal } from "../../domain/invoiceItemEdit";
import InvoiceItemsEditor from "./InvoiceItemsEditor";
import { saveRefusalMessage } from "./invoiceItemsForm";
import {
  AuditAction,
  InvoiceStatus,
  PaymentMethod,
  type Invoice,
  type InvoiceItem,
  type Patient,
  type Payment,
  type Practitioner,
  type Service,
  type ServicePriceOverride,
} from "../../db/types";
import { withDoctorPrefix } from "./doctorName";
import { formatBareInvoiceNumber, formatBareReceiptNumber, formatInvoiceNumber, formatReceiptNumber } from "./invoiceNumber";
import { STATUS_LABEL } from "./invoiceStatusLabel";
import { PrintClinicBlock, PrintHeaderNote, PrintPage, PrintTable, PrintTd } from "./PrintPage";
import Sheet from "./Sheet";
import { usePrintClinic } from "./usePrintClinic";
import { dayScreenStrings } from "./strings";
import { staffName } from "../../domain/staffName";

interface InvoiceSheetProps {
  invoiceId: string;
  /** More than one practitioner is visible today — the head names this one only then. */
  showPractitionerName: boolean;
  /**
   * A payment just recorded from the payment sheet ("أكّد الدفعة واطبع
   * إيصال"): its receipt prints once the sheet has it, through the same
   * print path as the payment row's own "طباعة" reprint.
   */
  printReceiptForPaymentId?: string;
  /** Called once that receipt's print dialog has closed. */
  onReceiptPrinted?: () => void;
  onDismiss: () => void;
  onRequestPayment: (invoiceId: string) => void;
  onVoided: () => void;
}

interface InvoiceData {
  invoice: Invoice;
  items: InvoiceItem[];
  payments: Payment[];
  patient: Patient | undefined;
  practitioner: Practitioner | undefined;
  /** Who created the invoice, from its audit row on any device — `.runrow .count`'s name; null when no row has reached this device. */
  createdByName: string | null;
  /** A cash_close exists for the invoice's location and Cairo day. */
  dayClosed: boolean;
  /** The services an item can be added from (the active ones), and their price overrides. */
  services: Service[];
  overrides: ServicePriceOverride[];
}

// `.inv-status` (unpaid/partial) / `.inv-status.paid` (paid) through the
// shared Badge's solid head-status look. Void has no reference class; danger (this
// app's own tone for a cancelled record) plus a line-through.
const STATUS_TONE: Record<string, "warning" | "eligible" | "danger"> = {
  [InvoiceStatus.Unpaid]: "warning",
  [InvoiceStatus.Partial]: "warning",
  [InvoiceStatus.Paid]: "eligible",
  [InvoiceStatus.Void]: "danger",
};

const METHOD_LABEL: Record<string, string> = {
  [PaymentMethod.Cash]: dayScreenStrings.paymentMethodCash,
  [PaymentMethod.Card]: dayScreenStrings.paymentMethodCard,
  [PaymentMethod.Wallet]: dayScreenStrings.paymentMethodWallet,
  [PaymentMethod.Transfer]: dayScreenStrings.paymentMethodTransfer,
};

type PrintTarget = { kind: "invoice" } | { kind: "receipt"; payment: Payment };

const CURRENCY_UNIT = dayScreenStrings.tileCurrencyUnit;

/**
 * A full-height sheet showing one invoice: its items, its totals, its
 * payments so far, and the three actions the specification calls for. Reads
 * everything itself via liveQuery rather than taking pre-fetched data as
 * props, matching how SyncStatusChip is self-contained — the caller only
 * needs to know which invoice to show.
 */
export default function InvoiceSheet({
  invoiceId,
  showPractitionerName,
  printReceiptForPaymentId,
  onReceiptPrinted,
  onDismiss,
  onRequestPayment,
  onVoided,
}: InvoiceSheetProps) {
  const access = useIdentityAccess();
  const [printTarget, setPrintTarget] = useState<PrintTarget | null>(null);
  const [isVoiding, setIsVoiding] = useState(false);
  const [isEditingItems, setIsEditingItems] = useState(false);

  const data = useLiveQuery<InvoiceData | null>(async () => {
    const invoice = await db.invoices.get(invoiceId);
    if (!invoice) {
      return null;
    }
    const [items, payments, patient, practitioner, createdRow, dayClosed, services, overrides] = await Promise.all([
      db.invoice_items.where("invoice_id").equals(invoiceId).toArray(),
      db.payments.where("invoice_id").equals(invoiceId).toArray(),
      db.patients.get(invoice.patient_id),
      db.practitioners.get(invoice.practitioner_id),
      // Whichever device created it (db/auditEntries.ts).
      findAuditEntry(db, "invoices", invoiceId, AuditAction.Create),
      isInvoiceDayClosed(db, invoice),
      db.services.toArray(),
      db.service_price_overrides.toArray(),
    ]);
    const creator = createdRow ? await db.memberships.get(createdRow.actor_membership_id) : undefined;
    const creatorUser = creator ? await db.users.get(creator.user_id) : undefined;
    return {
      invoice,
      items,
      payments: payments.sort((a, b) => a.created_at.localeCompare(b.created_at)),
      patient,
      practitioner,
      createdByName: creator ? staffName(creator, creatorUser) : null,
      dayClosed,
      services: services.filter((service) => service.is_active && service.org_id === invoice.org_id),
      overrides,
    };
  }, [invoiceId]);
  // Called before the loading return below so the hook order never changes;
  // "" just resolves to no location (and so an empty block) until it loads.
  const clinic = usePrintClinic(data?.invoice.location_id ?? "");

  // The receipt of a payment just recorded prints as soon as the sheet has
  // it, through the reprint's own target below.
  const receiptToPrint = printReceiptForPaymentId
    ? data?.payments.find((payment) => payment.id === printReceiptForPaymentId)
    : undefined;
  const activeTarget: PrintTarget | null = printTarget ?? (receiptToPrint ? { kind: "receipt", payment: receiptToPrint } : null);
  const activeTargetKey = activeTarget ? (activeTarget.kind === "receipt" ? `receipt:${activeTarget.payment.id}` : "invoice") : null;
  const isAutoReceipt = printTarget === null && receiptToPrint !== undefined;

  useEffect(() => {
    if (!activeTargetKey) {
      return;
    }
    window.print();
    function handleAfterPrint() {
      setPrintTarget(null);
      if (isAutoReceipt) {
        onReceiptPrinted?.();
      }
    }
    window.addEventListener("afterprint", handleAfterPrint);
    return () => window.removeEventListener("afterprint", handleAfterPrint);
    // eslint-disable-next-line react-hooks/exhaustive-deps -- one print per target; the callback's identity must not reprint.
  }, [activeTargetKey]);

  if (!data) {
    return (
      <Sheet onDismiss={onDismiss} size="lg">
        <p className="p-[18px] text-muted">جارٍ التحميل...</p>
      </Sheet>
    );
  }

  const { invoice, items, payments, patient, practitioner, createdByName, dayClosed, services, overrides } = data;
  const remaining = (invoice.total - invoice.paid) as typeof invoice.total;
  const hasRemaining = remaining > 0;
  const canRecordPayment = invoice.status === InvoiceStatus.Unpaid || invoice.status === InvoiceStatus.Partial;
  const hasPayments = payments.length > 0;
  const editRefusal: InvoiceItemEditRefusal | null = invoiceItemEditRefusal({ invoice, paymentCount: payments.length, dayClosed });
  // A payment recorded (here or on another device) while editing ends the edit.
  const canEditItems = access.allows("invoices.edit_items");
  const showEditor = canEditItems && isEditingItems && editRefusal === null;

  async function handleVoid() {
    setIsVoiding(true);
    try {
      const result = await voidInvoice(db, invoiceId);
      if (result.ok) {
        onVoided();
      }
    } finally {
      setIsVoiding(false);
    }
  }

  return (
    <>
      <div className="print:hidden">
        <Sheet onDismiss={onDismiss} size="lg">
          {/* `.inv-head`. The data-invoice-* attributes are plain, non-visual
              hooks (as SlotRow's data-slot-time): the head's "طباعة" and a
              payment's "طباعة" share their wording, as do the items' and the
              totals' "الإجمالي". */}
          <div data-invoice-head className="sticky top-0 z-10 flex flex-wrap items-center gap-3 bg-[linear-gradient(135deg,var(--color-ink)_0%,var(--color-ink-2)_100%)] px-[18px] py-[14px] text-on-dark">
            <span className="font-mono text-sm font-bold tracking-[0.02em] text-on-dark tabular-nums">
              <Ltr>{formatInvoiceNumber(invoice)}</Ltr>
            </span>
            <Badge
              appearance="headStatus"
              tone={STATUS_TONE[invoice.status]}
              className={invoice.status === InvoiceStatus.Void ? "line-through" : undefined}
            >
              {STATUS_LABEL[invoice.status]}
            </Badge>
            <div className="me-auto border-s border-glass/[0.14] ps-[14px]">
              <p className="text-[13px] font-semibold text-on-dark">{patient?.full_name ?? ""}</p>
              <p className="-mt-px text-[11px] text-on-dark-dim">
                {showPractitionerName && practitioner ? `${withDoctorPrefix(practitioner.full_name)} · ` : ""}
                {formatAppBarDate(clinicDay(new Date(invoice.issued_at))).dateLine}
              </p>
            </div>
            <Button variant="onDark" size="sm" onClick={() => setPrintTarget({ kind: "invoice" })}>
              {dayScreenStrings.printInvoiceAction}
            </Button>
            <SheetPanelCloseButton onClose={onDismiss} closeLabel={dayScreenStrings.sheetCloseAriaLabel} />
          </div>

          {/* `.inv-body` */}
          <div className="flex flex-col gap-[14px] p-[18px]">
            <p className="text-xs text-muted">{dayScreenStrings.printHeaderPlaceholder}</p>

            {canEditItems && <div data-invoice-items-action className="flex flex-wrap items-center justify-end gap-2">
              {editRefusal === null ? (
                !showEditor && (
                  <Button variant="secondary" size="sm" onClick={() => setIsEditingItems(true)}>
                    {dayScreenStrings.editItemsAction}
                  </Button>
                )
              ) : (
                <p className="text-sm text-muted">{saveRefusalMessage(editRefusal)}</p>
              )}
            </div>}

            {showEditor ? (
              <InvoiceItemsEditor
                invoice={invoice}
                items={items}
                services={services}
                overrides={overrides}
                onDone={() => setIsEditingItems(false)}
              />
            ) : (
              <table className="w-full border-separate border-spacing-0 tabular-nums">
                <thead>
                  <tr>
                    <th className="border-b-[1.5px] border-rule bg-field px-3 py-[9px] text-start text-[11px] font-bold uppercase tracking-[0.05em] text-muted">
                      {dayScreenStrings.invoiceItemLabel}
                    </th>
                    <th className="border-b-[1.5px] border-rule bg-field px-3 py-[9px] text-start text-[11px] font-bold uppercase tracking-[0.05em] text-muted">
                      {dayScreenStrings.invoiceItemQtyLabel}
                    </th>
                    <th className="border-b-[1.5px] border-rule bg-field px-3 py-[9px] text-end text-[11px] font-bold uppercase tracking-[0.05em] text-muted">
                      {dayScreenStrings.invoiceItemUnitPriceLabel}
                    </th>
                    <th className="border-b-[1.5px] border-rule bg-field px-3 py-[9px] text-end text-[11px] font-bold uppercase tracking-[0.05em] text-muted">
                      {dayScreenStrings.invoiceItemTotalLabel}
                    </th>
                  </tr>
                </thead>
                <tbody className="[&>tr:last-child>td]:border-b-0">
                  {items.map((item) => (
                    <tr key={item.id}>
                      <td className="border-b border-hair px-3 py-[9px] text-[13px] font-semibold text-text">{item.description}</td>
                      <td className="border-b border-hair px-3 py-[9px] text-[13px] font-semibold text-text">
                        <Ltr>{item.qty}</Ltr>
                      </td>
                      <td className="border-b border-hair px-3 py-[9px] text-end text-[13px] font-bold text-text">
                        <Ltr>{formatMoneyAmount(item.unit_price)}</Ltr>
                      </td>
                      <td className="border-b border-hair px-3 py-[9px] text-end text-[13px] font-bold text-text">
                        <Ltr>{formatMoneyAmount(item.total)}</Ltr>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            )}

            {/* `.totals` */}
            <div data-invoice-totals className="flex flex-col gap-2 rounded-card border border-rule bg-field px-4 py-[14px]">
              <div className="flex items-center justify-between text-[13.5px]">
                <span className="font-semibold text-muted">{dayScreenStrings.invoiceTotalLabel}</span>
                <span className="font-bold tabular-nums tracking-[-0.01em] text-text">
                  <Ltr>{formatMoneyAmount(invoice.total)}</Ltr> {CURRENCY_UNIT}
                </span>
              </div>
              <div className="flex items-center justify-between text-[13.5px]">
                <span className="font-semibold text-muted">{dayScreenStrings.invoicePaidLabel}</span>
                <span className="font-bold tabular-nums tracking-[-0.01em] text-text">
                  <Ltr>{formatMoneyAmount(invoice.paid)}</Ltr> {CURRENCY_UNIT}
                </span>
              </div>
              {/* .row.remain.grand: the grand row's own 15px/20px/pt-2-border-top
                  emphasis, but remain's warning color wins over grand's copper
                  for the value itself (same specificity, remain declared
                  later) — reproduced as rendered, not as each class reads
                  alone. Shown only while something is actually owed — the
                  existing behaviour this replaces (amber only when
                  remaining > 0) kept exactly, just restyled. */}
              <div className={`flex items-center justify-between text-[13.5px] ${hasRemaining ? "border-t border-rule pt-2 text-[15px]" : ""}`}>
                <span className="font-semibold text-muted">{dayScreenStrings.invoiceRemainingLabel}</span>
                {hasRemaining ? (
                  <span className="text-xl font-bold tabular-nums tracking-[-0.01em] text-warning">
                    <Ltr>{formatMoneyAmount(remaining)}</Ltr>
                    <i className="ms-1 text-xs font-normal not-italic text-copper-ink">{CURRENCY_UNIT}</i>
                  </span>
                ) : (
                  <span className="font-bold tabular-nums tracking-[-0.01em] text-text">
                    <Ltr>{formatMoneyAmount(remaining)}</Ltr> {CURRENCY_UNIT}
                  </span>
                )}
              </div>
            </div>

            {hasPayments && (
              <div data-invoice-payments>
                <p className="mb-2 text-[11px] font-bold uppercase tracking-[0.05em] text-muted">{dayScreenStrings.paymentsListHeading}</p>
                <div className="flex flex-col gap-[6px]">
                  {payments.map((payment) => (
                    <div key={payment.id} className="flex flex-wrap items-center gap-3 rounded-card border border-rule bg-card px-[13px] py-[10px]">
                      <span className="me-auto text-[14.5px] font-bold tabular-nums text-eligible">
                        <Ltr>{formatMoneyAmount(payment.amount)}</Ltr> {CURRENCY_UNIT}
                      </span>
                      <span className="rounded-chip border border-rule bg-field px-[9px] py-[3px] text-[11.5px] font-semibold text-muted">
                        {METHOD_LABEL[payment.method]}
                      </span>
                      <span className="font-mono text-[11px] tabular-nums text-muted">
                        <Ltr>{formatReceiptNumber(payment)}</Ltr> · <Ltr>{clockTimeInCairo(payment.created_at)}</Ltr>
                      </span>
                      <button
                        type="button"
                        onClick={() => setPrintTarget({ kind: "receipt", payment })}
                        className="text-[11.5px] font-semibold text-green"
                      >
                        {dayScreenStrings.printReceiptAction}
                      </button>
                    </div>
                  ))}
                </div>
              </div>
            )}
          </div>

          {/* `.runrow`: record a payment while one is owed; `.count` "إنشاء {time} · {staff}". */}
          <CardFooter
            count={
              <>
                {dayScreenStrings.invoiceCreatedPrefix}{" "}
                <b>
                  <Ltr>{clockTimeInCairo(invoice.issued_at)}</Ltr>
                </b>
                {createdByName && (
                  <>
                    {" · "}
                    <b>{createdByName}</b>
                  </>
                )}
              </>
            }
          >
            {canRecordPayment && (
              <Button variant="primary" onClick={() => onRequestPayment(invoiceId)}>
                {dayScreenStrings.recordPaymentAction} ({formatMoneyAmount(remaining)} {CURRENCY_UNIT})
              </Button>
            )}
          </CardFooter>

          {/* Voiding stays visually separate from the daily actions above. */}
          {access.allows("invoices.void") && <div className="border-t border-hair px-[18px] py-[14px]">
            <Button
              variant="danger"
              disabled={hasPayments || isVoiding || invoice.status === InvoiceStatus.Void}
              onClick={handleVoid}
            >
              {dayScreenStrings.voidInvoiceAction}
            </Button>
            {hasPayments && <p className="mt-1 text-sm text-muted">{dayScreenStrings.voidInvoiceDisabledReason}</p>}
          </div>}
        </Sheet>
      </div>

      {activeTarget?.kind === "invoice" && (
        <div className="hidden print:block">
          <PrintPage>
            <PrintHeaderNote>{dayScreenStrings.printHeaderWarning}</PrintHeaderNote>
            <PrintClinicBlock {...clinic} />
            <h2 className="mb-4 text-center text-lg font-semibold text-print-ink">{dayScreenStrings.printInvoiceTitle}</h2>
            <p className="text-print-ink">
              {dayScreenStrings.invoiceNumberLabel}: {formatBareInvoiceNumber(invoice)}
            </p>
            <p className="text-print-ink">
              {dayScreenStrings.invoicePatientLabel}: {patient?.full_name ?? ""}
            </p>
            <p className="text-print-ink">
              {dayScreenStrings.invoicePractitionerLabel}: {practitioner?.full_name ?? ""}
            </p>
            <p className="text-print-ink">
              {dayScreenStrings.invoiceDateLabel}: {formatCairoDisplayDate(calendarDayInCairo(invoice.issued_at))}
            </p>
            <div className="mt-4">
              <PrintTable>
                <tbody>
                  {items.map((item) => (
                    <tr key={item.id}>
                      <PrintTd>{item.description}</PrintTd>
                      <PrintTd>{item.qty}</PrintTd>
                      <PrintTd>{formatMoneyAmount(item.unit_price)}</PrintTd>
                      <PrintTd>{formatMoneyAmount(item.total)}</PrintTd>
                    </tr>
                  ))}
                </tbody>
              </PrintTable>
            </div>
            <p className="mt-4 text-print-ink">
              {dayScreenStrings.invoiceTotalLabel}: {formatMoneyAmount(invoice.total)}
            </p>
            <p className="text-print-ink">
              {dayScreenStrings.invoicePaidLabel}: {formatMoneyAmount(invoice.paid)}
            </p>
            <p className="text-print-ink">
              {dayScreenStrings.invoiceRemainingLabel}: {formatMoneyAmount(remaining)}
            </p>
          </PrintPage>
        </div>
      )}

      {activeTarget?.kind === "receipt" && (
        <div className="hidden print:block">
          <PrintPage>
            <PrintHeaderNote>{dayScreenStrings.printHeaderWarning}</PrintHeaderNote>
            <PrintClinicBlock {...clinic} />
            <p className="mt-4 text-center text-sm text-print-ink/60">{dayScreenStrings.paymentReceiptNumberPrefix}</p>
            <h2 className="text-center text-2xl font-semibold text-print-ink">{formatBareReceiptNumber(activeTarget.payment)}</h2>
            <p className="mt-6 text-center text-4xl font-semibold text-print-ink">
              {formatMoneyAmount(activeTarget.payment.amount)}
            </p>
            <div className="mt-6 flex flex-col gap-1 text-sm">
              <p className="flex justify-between text-print-ink">
                <span className="text-print-ink/60">{dayScreenStrings.invoiceNumberLabel}</span>
                <span>{formatBareInvoiceNumber(invoice)}</span>
              </p>
              <p className="flex justify-between text-print-ink">
                <span className="text-print-ink/60">{dayScreenStrings.invoicePatientLabel}</span>
                <span>{patient?.full_name ?? ""}</span>
              </p>
              <p className="flex justify-between text-print-ink">
                <span className="text-print-ink/60">{dayScreenStrings.paymentMethodLabel}</span>
                <span>{METHOD_LABEL[activeTarget.payment.method]}</span>
              </p>
              <p className="flex justify-between text-print-ink">
                <span className="text-print-ink/60">{dayScreenStrings.invoiceDateLabel}</span>
                <span>{formatCairoDisplayDate(calendarDayInCairo(activeTarget.payment.created_at))}</span>
              </p>
              {activeTarget.payment.note && (
                <p className="flex justify-between text-print-ink">
                  <span className="text-print-ink/60">{dayScreenStrings.paymentNotePlaceholder}</span>
                  <span>{activeTarget.payment.note}</span>
                </p>
              )}
            </div>
          </PrintPage>
        </div>
      )}
    </>
  );
}
import { useIdentityAccess } from "../../auth/permissions";
