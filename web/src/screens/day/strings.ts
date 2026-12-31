// All user-facing Arabic strings for the day screen live in this module so
// they can be reviewed in one place.
export const dayScreenStrings = {
  // The app bar's title (AppShell.tsx) — the one piece of that bar's content
  // this screen supplies. Queue mode gets its own suffix, slots mode none.
  appBarTitle: "يوم العيادة",
  appBarTitleQueue: "يوم العيادة — طابور",

  // SheetHeader.tsx's explicit close button — an additional, discoverable
  // dismissal alongside the sheet's existing backdrop-tap/Escape/drag-down,
  // shared by every sheet built with that header.
  sheetCloseAriaLabel: "إغلاق",

  // Case A: the practitioner has schedule rows, but none for today's weekday.
  // A normal day off — counters are hidden entirely, not shown as zero.
  noScheduleToday: "مفيش مواعيد النهاردة",
  // Case B: the practitioner has no schedule rows at all, for any weekday.
  // Missing configuration, not a day off.
  scheduleNotConfigured: "مواعيد العمل لسه مش متسجلة",
  scheduleNotConfiguredHint: "تتسجل من الإعدادات",
  emptySlot: "الموعد فاضي",
  // Short status words shown on every booked row, so status is never
  // communicated by colour alone — the prototype's own words (`.slot .state`),
  // read through statusStyle.ts's visitStatusLabel. Arrived follows the
  // patient's recorded gender ("وصلت" for female, "وصل" otherwise).
  statusBooked: "محجوز",
  statusConfirmed: "اتأكد",
  statusArrived: "وصل",
  statusArrivedFemale: "وصلت",
  statusInRoom: "في الكشف",
  statusCompleted: "اكتمل",
  statusCancelled: "ملغي",
  statusNoShow: "لم يحضر",
  // Shown under the patient name on a cancelled or no_show row: the slot is
  // free again, but the screen stays read-only so this is text only.
  slotAvailableAgain: "الميعاد ده فاضي تاني",
  // Prefixes the "recorded by" byline under every occupied slot row, e.g.
  // "سجّله سارة حسن (المساعد)" — see screens/day/actorLabel.ts. Code points:
  // U+0633 U+062C U+0651 U+0644 U+0647 (س ج ّ ل ه).
  recordedByPrefix: "سجّله",
  // Shown in the light toast after a one-tap attendance mark, with an undo
  // action available for five minutes.
  attendanceMarked: "اتسجل حضور المريض",
  undoAction: "تراجع",
  // Shown instead of the undo option when the undo is refused: the window
  // passed, or the visit changed since the mark, so nothing was written.
  undoRefused: "التراجع مش متاح دلوقتي",
  // The summary slab (prototype `.slab`) — shared cell words, reused by both
  // slots and queue mode.
  countersArrived: "حضروا",
  countersCompleted: "خلصوا",
  allLocations: "كل الفروع",
  // Accessible group names for the practitioner/location ToggleGroups under
  // the slab (shown only when there is more than one of either).
  practitionerFilterAriaLabel: "اختار الطبيب",
  locationSwitcherAriaLabel: "اختار الفرع",

  // Slots mode's slab (#s2): hero, cells, split legend, tiles.
  slabRemainingLabel: "متبقي في اليوم",
  slabRemainingUnit: "مريض",
  slabTotalCaptionPrefix: "من إجمالي",
  slabTotalCaptionSuffix: "حجوزات",
  slabNoShowCellLabel: "لم يحضر",
  slabSplitCompletedPrefix: "اكتمل",
  slabSplitOfWord: "من",
  slabSplitRemainingPrefix: "باقي",
  // The copper "next up" action and the cash-close kbd hint.
  slabNextActionPrefix: "التالي:",
  slabCloseKbdPrefix: "إقفال",
  // Money/consult-length tiles.
  // `.tile .v i` — the small unit after the number, separate from the
  // value itself (screens/money.ts's formatMoneyAmount formats the bare number).
  tileCurrencyUnit: "ج.م",
  tileCollectedLabel: "محصّل اليوم",
  tileInvoiceCountSuffix: "فواتير",
  tileDueLabel: "مستحق",
  tileLongestConsultPrefix: "أطول",
  // Short minute suffix ("27د"), distinct from delayMinutesSuffix's full
  // word ("27 دقيقة") — both appear in the prototype, in different spots.
  minutesShortUnit: "د",
  // Short hour suffix for elapsedLabel.ts's bounded elapsed labels ("1س 15د").
  hoursShortUnit: "س",

  // Queue mode's slab (#s3): hero caption and its own cell/action words
  // (مستنيين/خلصوا reuse the two shared cell words above).
  queueHeroOfTotalWord: "من",
  queueExpectedFinishPrefix: "يتوقع خلاص",
  queueInRoomCellLabel: "في الكشف",
  // `.qwho .meta`'s in_room phrase ("دخل من 7د") — gender-neutral, unlike
  // the prototype's own per-row sample text.
  queueInRoomMetaPrefix: "دخل من",
  // The same phrase under a minute, as the doctor's day says it ("دخل دلوقتي").
  queueInRoomMetaNow: "دخل دلوقتي",
  // `.qwho .meta`'s completed phrase ("خلصت 12:04"), following the patient's gender.
  queueFinishedMeta: "خلص",
  queueFinishedMetaFemale: "خلصت",
  // Marks the single waiting row that is next in line. The redesigned row
  // (QueueRow.tsx) carries this as visually-hidden text for assistive
  // technology, not a visible badge — the prototype's own `.qrow.next`
  // only recolours the qnum.
  queueNextBadge: "التالي",
  queueNextActionNumberPrefix: "نمرة",
  // Before a practitioner's name wherever the prototype names the doctor
  // ("د. أحمد المصري") — see doctorName.ts.
  doctorPrefix: "د.",
  // The booking sheet's title prefix ("حجز · 11:30 · د. أحمد المصري").
  bookingButtonLabel: "حجز",
  // The slots card's `.run` that opens the booking sheet.
  bookingRunButtonLabel: "احجز مريض جديد",
  // `.field label` above the search box — distinct from the placeholder
  // below, which stays its own (shorter) wording.
  bookingSearchLabel: "ابحث بالاسم أو التليفون",
  bookingSearchPlaceholder: "دور بالاسم أو الرقم",
  // `.field label` above the confirm step's service picker.
  bookingServiceFieldLabel: "الخدمة",
  // `.svc-row .svc`'s own price suffix, e.g. "400ج" — short, unlike
  // tileCurrencyUnit's full "ج.م" on the day tiles.
  shortCurrencySuffix: "ج",
  // Shown only once the search query is non-empty and matches nothing. An
  // empty query renders no results and no message at all.
  bookingNoResults: "مفيش نتائج",
  // `.rr .m`: "آخر زيارة {relative}" (the doctor's day's relative helper),
  // or bookingFirstVisit for a patient with no completed visit on record.
  bookingLastVisitPrefix: "آخر زيارة",
  bookingFirstVisit: "أول زيارة",
  bookingBackAction: "رجوع",
  // Shown on the slots step when the practitioner's schedule has no empty
  // slot left today.
  bookingNoEmptySlots: "مفيش مواعيد فاضية النهاردة",
  // Booking a care plan's session (screen 17's "احجز الجلسة التالية"): the
  // day the sheet books, which moves a day at a time from the suggested one,
  // and what it says when that day has nothing to book.
  bookingPrefillPrevDay: "اليوم اللي قبله",
  bookingPrefillNextDay: "اليوم اللي بعده",
  bookingPrefillNoEmptySlots: "مفيش مواعيد فاضية في اليوم ده",
  bookingPrefillDayOff: "مفيش مواعيد في اليوم ده",
  bookingConfirmButton: "احجز",
  // Shown in the toast after a successful booking, with the same undo action
  // and five-minute window as the attendance toast.
  visitBooked: "اتحجز الميعاد",
  // Shown in the toast when the tapped slot was taken by another booking a
  // moment earlier; nothing is written and there is no undo to offer.
  bookingSlotTakenError: "الميعاد ده اتحجز لسه من ثانية",
  // Shown (the day screen's toast, the payment sheet's field error, the
  // doctor screen's alert line) when this device does not know its own
  // invoice/receipt number series yet (db/deviceRegistration.ts's
  // getMintingSeries); nothing is written.
  deviceSeriesUnknownError: "الجهاز ده محتاج يتصل بالإنترنت مرة واحدة قبل ما يطلّع فواتير أو إيصالات",
  // Prefixes the typed search text on the always-present "create new
  // patient" row (`.rr.new`), e.g. "＋ إضافة مريض جديد باسم «أحم»" — shown as
  // the list's last row whether or not any real match was found.
  newPatientButtonPrefix: "＋ إضافة مريض جديد باسم",
  newPatientNamePlaceholder: "اسم المريض",
  newPatientPhonePlaceholder: "رقم التليفون (اختياري)",
  // Toggle that disables and clears the phone field.
  newPatientNoPhoneToggle: "من غير رقم",
  newPatientOnlyNameRequiredHint: "الاسم هو المطلوب الوحيد",
  newPatientNameRequiredError: "لازم تكتب اسم المريض",
  newPatientPhoneInvalidError: "الرقم ده مش صحيح",
  // The new-patient form's optional sex and birth year (REPORT-2: not in the design).
  newPatientGenderLabel: "النوع (اختياري)",
  newPatientGenderMale: "ذكر",
  newPatientGenderFemale: "أنثى",
  newPatientBirthYearLabel: "سنة الميلاد (اختياري)",
  newPatientBirthYearInvalidError: "اكتب سنة الميلاد بأربع أرقام، زي 1987",
  newPatientSubmitButton: "إضافة",
  // Shown when undoing a new-patient booking reverses the visit but then the
  // patient reversal itself fails: the assistant must know the patient
  // record is still there, not assume the whole booking was cleanly undone.
  newPatientUndoPartialFailure: "اتلغى الحجز، لكن بيانات المريض لسه محفوظة",

  // The overflow (ellipsis) menu on an occupied row.
  menuOpenAriaLabel: "خيارات تانية",
  moveMenuLabel: "نقل لميعاد تاني",
  cancelMenuLabel: "إلغاء",
  noShowMenuLabel: "تسجيل غياب",

  // The cancel-reason prompt: two buttons, no free-text.
  cancelPromptTitle: "سبب الإلغاء",
  cancelReasonPatient: "المريض",
  cancelReasonClinic: "العيادة",
  cancelToastMessage: "اتلغى الميعاد",
  noShowToastMessage: "اتسجل غياب المريض",

  // The move sheet: empty slots for today and the next 7 days.
  moveSheetHeading: "اختار الميعاد الجديد",
  moveToastMessage: "اتنقل الميعاد",
  // Shown when undoing a move reverses the new slot but then reversing the
  // original visit's row fails: the assistant must know the old appointment
  // is still marked as moved, not assume the whole move was cleanly undone.
  moveUndoPartialFailure: "اترجع الميعاد الجديد، لكن الميعاد القديم لسه متسجل إنه اتنقل",

  // Doctor delay: the slab's trigger action and its picker.
  // The trigger's own visible/accessible label (prototype's `.sb` text) —
  // static; the amount appends to this same label when a delay is set.
  delayControlTriggerLabel: "تسجيل تأخير الطبيب",
  delayMinutesSuffix: "دقيقة",
  delayPickerTitle: "تأخير الطبيب",
  delayClearOption: "شيل التأخير",
  // The picker's own minutes field, under the presets: whole minutes, 1-240.
  delayCustomLabel: "عدد الدقايق",
  delayCustomApply: "سجّل",
  delayCustomError: "اكتب عدد دقايق صحيح من 1 لحد 240",
  delayLinePrefix: "فيه تأخير",
  delayLineActualStart: "البدء الفعلي",
  delayChangedToastMessage: "اتسجل تأخير الطبيب",

  // The remaining two one-tap advances (booked/confirmed -> arrived already
  // reuses attendanceMarked above).
  inRoomToastMessage: "دخل المريض الكشف",
  completedToastMessage: "خلصت الزيارة",

  // Walk-in: a patient who arrived without an appointment.
  walkInButtonLabel: "مريض جه دلوقتي",

  // Overbook: writing a visit outside the normal slot grid.
  overbookButtonLabel: "احجز فوق السعة",
  overbookPickerHeading: "اختار ميعاد فوق السعة",
  // Shown on every row after the first at a clock time two or more visits
  // share — only reachable through the overbook flow.
  overbookedRowBadge: "فوق السعة",
  // A visit left outside the doctor's hours by a schedule exception (a
  // closed date, or new hours for the date): kept, never cancelled.
  outsideHoursRowBadge: "خارج مواعيد العمل",
  /** The visit's latest answer to its confirmation link (P9). */
  responseComingBadge: "أكّد من اللينك",
  // The live turn's "أنا في الطريق" (screen 34's tag).
  responseOnWayBadge: "في الطريق",
  responsePostponeBadge: "عايزين يأجّلوا",
  dayClosedByException: "اليوم ده إجازة للطبيب",
  // A closure's optional reason, after the closed-day line on the day
  // screen and tomorrow's sheet and under the closure in settings, e.g.
  // "السبب: سفر".
  closureReasonPrefix: "السبب:",

  // The slots-list card (prototype `.c-card`/`.c-head`, #s2) and its rows.
  slotsCardBadge: "اليوم",
  slotsCardTitle: "مواعيد اليوم",
  slotsCardSubtitleBookedSuffix: "حجوزات",
  slotsCardSubtitleFreeSuffix: "فاضية",
  // `.slot .time .until` — shown under the time, state-dependent.
  untilSincePrefix: "من",
  // The same line under a minute, the queue's and doctor's day's rule (and the audit log's).
  untilNow: "دلوقتي",
  // The empty slot's own free-text line and its dashed quick-book button —
  // distinct from emptySlot above, which stays the button's accessible name.
  emptySlotFreeLabel: "موعد فاضي",
  emptySlotQuickActionLabel: "＋ احجز هنا",
  // Appended to the actor byline when the visit was recorded on an earlier
  // day — "أمس" for yesterday, otherwise a short d/m date (no string needed
  // for that — see actorRecency.ts).
  actorYesterdaySuffix: "أمس",
  // `.runrow .count` on the slots card's footer.
  slotsFooterCountTotalSuffix: "ميعاد",
  slotsFooterCountBookedSuffix: "محجوز",
  slotsFooterCountFreeSuffix: "فاضي",

  // The sync status chip in the day header, and its needs-review list.
  syncOnline: "متصل",
  syncLocal: "شغّال محلي",
  // The network interface is up but the server itself keeps failing to
  // respond — distinct from syncLocal (docs/sync-plan.md's Q10;
  // sync/engine.ts's consecutive-transport-failure counter).
  syncServerUnreachable: "السيرفر مش راد",
  syncNeedsReview: "فيه حاجة محتاجة مراجعة",
  syncReviewListTitle: "حاجات محتاجة مراجعة",
  // The two review actions now genuinely differ — sync/reviewActions.ts's
  // keepMine/discardMine.
  syncReviewKeepAction: "خليها كده",
  syncReviewRemoveAction: "شيلها",
  // Shown instead of the two actions until getReviewComparison reports
  // ready — offering a choice before the data to choose from exists would
  // be a blind choice (docs/sync-plan.md's Q6).
  syncReviewWaitingForServer: "في انتظار تحديث من السيرفر…",
  syncReviewMineLabel: "نسختي",
  syncReviewServerLabel: "نسخة السيرفر",
  // A create-conflict's "server" side, shown in place of syncReviewServerLabel's row — there is no server row under this id at all (Q7).
  syncReviewNoServerRow: "مفيش نسخة على السيرفر — الميعاد ده اتحجز لمريض تاني",
  // The one action on a row the server's version already replaced (sync/pullCollisions.ts's displaced_by_server).
  syncReviewAcknowledgeAction: "تمام",
  syncReviewOpenFile: "افتح الملف",
  // A create conflict whose local row is already gone (sync/reviewActions.ts's rowGone): neither action is offered, only syncReviewAcknowledgeAction.
  syncReviewRowGone: "النسخة دي مبقتش موجودة على الجهاز",
  // A refused correction, or a refused late write of a completed visit's
  // form: what was not kept (to whoever reads clinical text), and the visit.
  syncReviewLostTextLabel: "اللي ماتحفظش",
  syncReviewOpenVisit: "افتح الزيارة",

  // The overflow menu's invoice entry, only shown once a visit has one.
  invoiceMenuLabel: "الفاتورة",
  // The overflow menu's message entry (screens/messages/SendMessageSheet.tsx).
  sendMessageMenuLabel: "ابعت رسالة",

  // The invoice sheet.
  invoiceNumberLabel: "رقم الفاتورة",
  invoicePatientLabel: "المريض",
  invoicePractitionerLabel: "الطبيب",
  invoiceDateLabel: "التاريخ",
  // The items table's leading column header.
  invoiceItemLabel: "البند",
  invoiceItemQtyLabel: "الكمية",
  invoiceItemUnitPriceLabel: "السعر",
  invoiceItemTotalLabel: "الإجمالي",
  invoiceTotalLabel: "الإجمالي",
  invoicePaidLabel: "المدفوع",
  invoiceRemainingLabel: "المتبقي",
  invoiceStatusUnpaid: "غير مدفوعة",
  invoiceStatusPartial: "مدفوعة جزئيًا",
  invoiceStatusPaid: "مدفوعة بالكامل",
  invoiceStatusVoid: "ملغاة",
  recordPaymentAction: "تسجيل دفعة",
  printInvoiceAction: "طباعة",
  // `.runrow .count`: "إنشاء 10:00 · سارة حسن".
  invoiceCreatedPrefix: "إنشاء",
  voidInvoiceAction: "إلغاء الفاتورة",
  // Shown instead of an enabled voidInvoiceAction once any payment exists.
  voidInvoiceDisabledReason: "مفيش إلغاء بعد تسجيل دفعة",
  // Invoice item editing (InvoiceItemsEditor.tsx): only while the invoice
  // has no payment, is not void and its day is not closed; otherwise the
  // action is hidden and one of the three reasons shows instead.
  editItemsAction: "تعديل بنود",
  editItemsPaidReason: "مفيش تعديل بنود بعد تسجيل دفعة",
  editItemsVoidReason: "الفاتورة ملغاة، مفيش تعديل بنود",
  editItemsDayClosedReason: "اليوم اتقفل، مفيش تعديل بنود",
  editItemsAddServiceLabel: "إضافة خدمة",
  editItemsAddAction: "إضافة بند",
  editItemsRemoveAction: "شيل",
  editItemsSaveAction: "حفظ البنود",
  editItemsCancelAction: "إلغاء",
  editItemsNewTotalLabel: "الإجمالي الجديد",
  editItemsNoItemsError: "لازم يفضل بند واحد على الأقل",
  editItemsQtyError: "الكمية لازم تكون رقم صحيح من 1 وطالع",
  editItemsPriceError: "السعر لازم يكون رقم بالجنيه، زي 150 أو 150.50",
  editItemsNotFoundError: "الفاتورة دي مش موجودة على الجهاز ده",
  voidInvoiceToastMessage: "اتلغت الفاتورة",
  paymentsListHeading: "الدفعات",
  // Prefixes a payment row's receipt number, e.g. "إيصال رقم 3".
  paymentReceiptNumberPrefix: "إيصال رقم",
  printReceiptAction: "طباعة",

  // The payment sheet (`.book-head h3`: "دفعة · فاتورة INV-2026-0142").
  paymentSheetTitle: "دفعة",
  // `.book-head h3`'s own connector word, e.g. "دفعة · فاتورة INV-2026-0142".
  paymentSheetInvoiceConnector: "فاتورة",
  paymentAmountPlaceholder: "المبلغ",
  // `.field .hint` under the amount field.
  paymentAmountHint: "اكتب رقم أقل عشان دفعة جزئية تانية",
  paymentAmountInvalidError: "المبلغ ده مش صحيح",
  paymentAmountNotPositiveError: "لازم يكون المبلغ أكبر من صفر",
  paymentAmountExceedsRemainingError: "المبلغ أكبر من المتبقي",
  // The .lb label above the method pill row — the pills themselves are
  // still labelled by each method's own name below.
  paymentMethodLabel: "طريقة الدفع",
  paymentMethodCash: "كاش",
  paymentMethodCard: "فيزا",
  paymentMethodWallet: "محفظة",
  paymentMethodTransfer: "تحويل",
  paymentNotePlaceholder: "ملاحظة (اختياري)",
  // The note field's own example placeholder text (`.field .in` placeholder),
  // distinct from paymentNotePlaceholder above, which is the field's label.
  paymentNoteExamplePlaceholder: "مثلًا: باقي المبلغ الأسبوع الجاي",
  // Records the payment, then prints its receipt (the reprint's own path).
  paymentConfirmButton: "أكّد الدفعة واطبع إيصال",
  paymentToastMessage: "اتسجلت الدفعة",
  // Shown when undoing a payment reverses the invoice's paid/status but then
  // deleting the payment row itself fails — the assistant must know the
  // invoice no longer reflects this payment, even though its row survives.
  paymentUndoPartialFailure: "اترجعت الفاتورة، لكن الدفعة لسه متسجلة",

  // Completing a visit now also creates its invoice in the same write; this
  // is the partial-failure message for when undoing that reverses the
  // invoice but the visit's status can no longer be reverted with it (e.g. a
  // payment was recorded against the invoice since, or the undo window on
  // the visit itself expired independently).
  visitCompletionUndoPartialFailure: "اتلغت الفاتورة، لكن حالة الزيارة لسه \"خلصت\"",

  // The day header's cash-close action and its sheet (prototype #s7: `.c-head`,
  // `.close-summary`, `.close-grid`, `.close-cell`, `.match`, `.diff`, `.field`,
  // `.runrow`).
  cashCloseButtonLabel: "إقفال الصندوق",
  // `.c-head .badge` and `.sub` ("6:12 م · قبل ما تسيبي الاستقبال").
  cashCloseHeadBadge: "آخر اليوم",
  cashCloseHeadSubtitleSuffix: "قبل ما تسيبي الاستقبال",
  cashCloseSheetTitle: "إقفال الصندوق",
  // `.c-head h3`'s own prefix, combined with displayDate.ts's
  // formatWeekdayDayMonth(date) — e.g. "إقفال يوم الاثنين 7 سبتمبر".
  cashCloseHeadTitlePrefix: "إقفال يوم",
  cashCloseLoading: "بيحمّل…",
  cashCloseSummaryHeading: "ملخّص اليوم",
  // `.close-grid`'s four cells.
  cashCloseExpectedLabel: "إجمالي المتوقع",
  cashCloseGridCollectedLabel: "المحصّل كاش",
  cashCloseGridInvoicesLabel: "فاتورة",
  cashCloseGridInvoicesUnit: "مدفوعة",
  cashCloseActualCashFieldLabel: "الكاش الفعلي في الدرج",
  // The drawer's opening float (docs/schema.md's v24 additions): the sheet's
  // field and closed cell, the printed summary's row and the CSV column.
  cashCloseOpeningLabel: "رصيد أول اليوم",
  cashCloseOpeningInvalidError: "رصيد أول اليوم لازم يكون رقم بالجنيه، زي 500 أو 500.50",
  cashCloseCollectedPlaceholder: "المبلغ المحصل (جنيه)",
  cashCloseCollectedInvalidError: "المبلغ ده مش صحيح",
  cashCloseDifferenceLabel: "الفرق",
  cashCloseNotePlaceholder: "سبب الفرق",
  // Shown only once the difference is non-zero and the note is still empty.
  cashCloseNoteRequiredError: "لازم تكتب سبب الفرق",
  // The eligible/warning result banner once an amount has been typed.
  cashCloseMatchedTitle: "مطابق تمامًا",
  cashCloseMatchedSubtitle: "مفيش فرق بين المتوقع والمحصّل",
  // `.runrow .run`: closes the day, then prints its summary (DayCloseSummaryPrint.tsx).
  cashCloseConfirmButton: "اقفل اليوم واطبع الملخص",
  // The closed state's reprint of that summary.
  cashClosePrintSummaryAction: "اطبع الملخص",
  cashCloseExportCsvAction: "تصدير CSV",
  // `.runrow .count`'s own prefix, e.g. "هيقفله سارة حسن".
  cashCloseClosesCountPrefix: "هيقفله",
  cashCloseAlreadyClosedError: "الصندوق مقفول بالفعل عن اليوم ده",
  cashCloseToastMessage: "اتقفل الصندوق",

  // The read-only summary shown instead of the form once this location/day
  // already has a cash_close row.
  cashCloseClosedAtLabel: "اتقفل الساعة",
  cashCloseClosedByLabel: "بواسطة",
  cashCloseNoDifferenceNoteLabel: "مفيش ملاحظة",

  // The printed day summary (DayCloseSummaryPrint.tsx); its other lines
  // reuse the cash close's own labels.
  daySummarySeenLabel: "مرضى اتكشفوا",
  daySummaryCancelledLabel: "ملغي",
  daySummaryCollectedByPrefix: "المحصّل",
  daySummaryTotalCollectedLabel: "إجمالي المحصّل",
  daySummaryExpectedCashLabel: "الكاش المتوقع",
  daySummaryClosedByLabel: "قفله",

  // The past-due gate (screen 7): visits still booked/confirmed whose time
  // has already passed — see pastDueVisits.ts. Shown as its own list above
  // the totals, with a per-row no-show/move pair, a bulk no-show action, and
  // a checkbox that lets the close proceed without touching any of them.
  cashClosePastDueSectionTitle: "تحتاج تعليم",
  cashClosePastDueNoShowAction: "لم يحضر",
  cashClosePastDueMoveAction: "نقل",
  // A past-due queue visit's leading label, where a slot visit shows its time.
  cashClosePastDueQueueNumberPrefix: "نمرة",
  cashClosePastDueBulkAction: "علّم الكل لم يحضر",
  cashClosePastDueBulkToastMessage: "اتسجل غياب الزيارات المتأخرة",
  // Shown instead of the undo option when reversing the bulk mark fails
  // partway through — some visits went back to how they were, some didn't.
  noShowBulkUndoPartialFailure: "جزء من التراجع مكنش ممكن، راجع القايمة",
  cashClosePastDueAcknowledgeLabel: "عارف إنهم ما حضروش — اقفل من غير تعليم",
  // Shown instead of the amount/note errors while the past-due list is
  // non-empty and the checkbox above is unchecked — closing is refused
  // outright until one of the two is true.
  cashClosePastDueBlockedError: "لسه فيه زيارات متأخرة محتاجة تعليم أو تأكيد",

  // Print output: a plainly-labeled placeholder header shown in the app in
  // place of clinic branding, since settings screens don't exist yet — the
  // specification is explicit that this placeholder must never itself
  // appear on a printed page (see printHeaderWarning, which replaces it
  // there instead).
  printHeaderPlaceholder: "ترويسة العيادة — تتضبط من الإعدادات",
  printHeaderWarning: "برجاء ضبط ترويسة الطباعة قبل الطبع",
  printInvoiceTitle: "فاتورة",
  printReceiptTitle: "إيصال",

  // Queue mode: the numbered-list rendering, its summary line, and the
  // waiting-row expected-time hint. Position numbers and the summary's
  // counts use Eastern Arabic-Indic digits (see domain/arabicNumerals.ts) —
  // unlike clock times or money, these read as plain counting numbers
  // inside natural Arabic text, not foreign Latin-script data, so they are
  // never wrapped in components/Ltr.tsx.
  queueSummaryCurrentTurnLabel: "الدور دلوقتي",
  queueSummaryWaitingLabel: "مستنيين",
  queueSummaryAverageLabel: "متوسط الكشف",
  // `.qwait` on a waiting row: "متوقع" over the expected call time ("13:15").
  queueExpectedCallPrefix: "متوقع",
  // Shown instead, on every waiting row, until at least two visits have
  // completed today — never extrapolated from a single data point.
  queueExpectedWaitUnknown: "لسه بدري نحسب المتوقع",
  // The floating action, replacing "حجز" while the current schedule is in queue mode.
  addToQueueButtonLabel: "إضافة للدور",
  // Prefixes the assigned queue position in the booking sheet's confirm step, e.g. "هيتحط في الدور برقم ٣".
  addToQueueConfirmPrefix: "هيتحط في الدور برقم",
  addToQueueConfirmButton: "تأكيد",
  // The overflow menu's send-to-end-of-queue entry, and its toast.
  sendToEndOfQueueMenuLabel: "أجّله لآخر الدور",
  sendToEndOfQueueToastMessage: "اتنقل لآخر الدور",
  // Queue reordering (domain/queueReorder.ts): a waiting row's two icon buttons, named for its patient.
  queueMoveUpLabel: (name: string) => `قدّم ${name} في الدور`,
  queueMoveDownLabel: (name: string) => `أخّر ${name} في الدور`,
  queueMoveFailed: "معرفناش نغيّر الترتيب. جرّب تاني.",

  // The queue-list card (prototype `.q-list`/`.qrow`, #s3) and its rows.
  queueCardBadge: "الطابور",
  queueCardTitle: "الدور",
  queueCardSubtitle: "النمرة تلقائية للأقدم انتظار",
  // `.qwait` — completed shows a duration, in_room a plain dash (the
  // prototype's own rendering: no elapsed time there), waiting reuses
  // queueExpectedCallPrefix/queueExpectedWaitUnknown above.
  queueWaitCompletedPrefix: "استغرق",
  queueWaitInRoomDash: "—",
  // `.runrow .count` on the queue card's footer.
  queueFooterCountInQueueSuffix: "في الطابور",
  queueFooterCountCompletedSuffix: "اكتملوا",

  // The day header's day-sheet action ("ورقة الغد"): a printable list of
  // tomorrow's booked visits for the current practitioner+location, prepared
  // before staff leave for the day — never today's own list.
  daySheetButtonLabel: "ورقة الغد",
  daySheetTitle: "جدول زيارات الغد",
  daySheetEmpty: "مفيش حجوزات للغد",
  // Above the list when tomorrow is closed for the doctor (a schedule
  // exception), followed by its reason when it has one.
  daySheetClosedLine: "بكرة إجازة للطبيب",
  daySheetNoPhone: "بدون رقم",
  printDaySheetAction: "طباعة ورقة الغد",
  // `.print-day`'s own trailing count, e.g. "— 7 مرضى".
  daySheetPatientCountUnit: "مرضى",
  // `.print-tbl` column headers (#s8).
  daySheetColumnTime: "الوقت",
  daySheetColumnPatient: "المريض",
  daySheetColumnService: "الخدمة",
  daySheetColumnPhone: "التليفون",
  // `.print-foot`'s own prefix, e.g. "طُبعت 7 سبتمبر 18:15".
  printedAtPrefix: "طُبعت",

  // The audit-log sheet (opened from AppShell's rail, "السجل"): today's
  // audit_log rows for the current practitioner+location, newest first, read
  // as a timeline of what happened rather than staff surveillance — see
  // domain/auditVerb.ts for how a row's verb is built from its before/after
  // diff, not just its entity name.
  auditSheetTitle: "سجل اليوم",
  // `.c-head .sub` — "{n} حدث", the count of events the list is showing.
  auditEventCountUnit: "حدث",
  // The filter group's accessible name (role="group" has none of its own).
  auditFilterGroupLabel: "تصفية السجل",
  // `.aud-time`'s elapsed part, today only: "12:18 · من 3د" ("12:18 · دلوقتي",
  // untilNow, under a minute).
  auditElapsedPrefix: "من",
  auditSheetEmpty: "مفيش حركة النهاردة",
  // `.filts`: the prototype's four (auditLogFilters.ts's groups).
  auditFilterAll: "الكل",
  auditFilterVisits: "زيارات",
  auditFilterInvoices: "فواتير",
  auditFilterSettings: "إعدادات",
  // `.c-head`: "اليوم" badge and "سجل اليوم" title.
  auditSheetBadge: "اليوم",
  // `.aud-txt .who`'s context after the actor: a slot visit's time, a
  // queue visit's number, an invoice's number.
  auditContextSlotPrefix: "موعد",
  auditContextQueuePrefix: "نمرة",
  auditContextInvoicePrefix: "فاتورة",
  // The actor label's role suffix, e.g. "سارة حسن (المساعد)" — see domain/role.ts's Role enum.
  roleOwner: "المالك",
  rolePractitioner: "الطبيب",
  roleAssistant: "المساعد",
  roleManager: "المدير",
  auditUnknownActor: "غير معروف",

  // Settings (owner only): the three-panel sheet, prototype #s12-14. The
  // label doubles as its `.c-head .badge`.
  settingsButtonLabel: "الإعدادات",
  // The tabs' group name, and each tab's `.c-head` wording (the hours tab's
  // title is the practitioner's own name).
  settingsTabsGroupLabel: "أقسام الإعدادات",
  settingsHoursHeadSubtitle: "مواعيد العمل الأسبوعية",
  settingsServicesHeadTitle: "خدمات العيادة",
  // `.c-head .sub` on the services and staff tabs.
  settingsServicesHeadActiveUnit: "خدمات نشطة",
  settingsStaffHeadActiveUnit: "موظفين نشطين",
  settingsHoursTab: "مواعيد العمل",
  settingsServicesTab: "الخدمات",
  settingsStaffTab: "الموظفون",
  settingsPractitionersTab: "الأطباء",
  // Indexed by weekdayOf() (0 = Sunday .. 6 = Saturday).
  weekdayNames: ["الأحد", "الإثنين", "الثلاثاء", "الأربعاء", "الخميس", "الجمعة", "السبت"],

  // Panel A — working hours.
  hoursStartLabel: "من",
  hoursEndLabel: "لحد",
  hoursSlotMinutesLabel: "مدة الكشف (دقيقة)",
  hoursCapacityLabel: "السعة",
  hoursEditAction: "تعديل",
  // `.set-row .mode`: "مواعيد 30د", "طابور · 20 مريض", "إجازة".
  hoursModeSlots: "مواعيد",
  hoursModeQueue: "طابور",
  hoursModePatientsUnit: "مريض",
  hoursModeDayOff: "إجازة",
  hoursEndBeforeStartError: "آخر المواعيد 6 الصبح، والنهاية مينفعش تبقى هي البداية",
  hoursOverlapError: "المواعيد دي داخلة في مواعيد تانية للدكتور",
  hoursInvalidSlotError: "مدة الكشف لازم تكون أكبر من صفر",
  hoursInvalidCapacityError: "السعة لازم تكون أكبر من صفر",
  hoursVisitsOnOldGridError: "فيه مواعيد محجوزة على المدة القديمة، امسحها أو انقلها الأول",
  // A day off's editor turns it into a working day; a working day's editor
  // can turn it into a day off.
  hoursAddWorkingDayAction: "خليه يوم شغل",
  hoursMakeDayOffAction: "خليه إجازة",

  // Settings → working hours, under the week: a doctor's closed dates and
  // one-day hours (ScheduleExceptionsSection.tsx).
  exceptionsHeading: "إجازات ومواعيد استثنائية",
  exceptionsEmpty: "مفيش إجازات أو مواعيد استثنائية جاية",
  exceptionDateLabel: "التاريخ",
  exceptionDatePlaceholder: "2026-12-31",
  exceptionKindLabel: "النوع",
  exceptionKindClosed: "إجازة",
  exceptionKindHours: "مواعيد مختلفة",
  exceptionReasonLabel: "سبب الإجازة",
  exceptionReasonHint: "اختياري",
  exceptionReasonTooLongError: "السبب طويل، خليه 200 حرف أو أقل",
  exceptionClosedLabel: "الطبيب مش شغال اليوم ده",
  exceptionHoursLabel: "مواعيد اليوم ده",
  exceptionHoursBadge: "استثنائي",
  exceptionAddAction: "إضافة",
  exceptionDeleteAction: "حذف",
  exceptionInvalidDateError: "اكتب التاريخ كده: سنة-شهر-يوم",
  exceptionPastDateError: "التاريخ ده عدّى",
  exceptionExistsError: "اليوم ده عليه إجازة أو مواعيد استثنائية بالفعل",
  exceptionSaveFailedError: "ماتحفظش، جرّب تاني",
  exceptionClosureHasVisits: (count: number) => `اليوم ده فيه ${count} حجز:`,
  exceptionClosureKeepsVisits: "الحجوزات دي هتفضل زي ما هي، ويظهر عليها «خارج مواعيد العمل» — مفيش حاجة هتتلغي.",
  exceptionConfirmClosure: "أكّد الإجازة",
  hoursUpcomingVisitsError: "فيه حجوزات جاية في اليوم ده، انقلها أو الغيها الأول",
  // The doctor's slots/queue switch above the week (A-03): it takes effect
  // from tomorrow, and the line under it says so.
  hoursModeSwitchLabel: "طريقة الحجز",
  hoursModeSwitchNote: "التغيير يبدأ من بكرة، والنهارده يفضل زي ما هو",

  // Panel B — services.
  serviceDurationSuffix: "دقيقة",
  serviceActiveLabel: "مفعّلة",
  // `.svc-name`'s muted tag on a stopped service.
  serviceInactiveTag: "موقوفة",
  // A row's "تعديل" — opens that service's form (name, duration, base
  // price, applied on save) and its price overrides.
  serviceEditAction: "تعديل",
  serviceNewAction: "＋ خدمة جديدة",
  // `.runrow .count`: "{a} نشطة · {i} موقوفة".
  serviceCountActiveUnit: "نشطة",
  serviceCountInactiveUnit: "موقوفة",
  // The service form, shared by "تعديل" and "خدمة جديدة".
  serviceNameLabel: "اسم الخدمة",
  serviceDurationLabel: "المدة بالدقايق",
  serviceBasePriceLabel: "السعر الأساسي",
  // A price override's own price.
  servicePriceLabel: "السعر (جنيه)",
  serviceOverridesLink: "أسعار خاصة",
  serviceOverrideAddAction: "أضف سعر خاص",
  serviceOverrideTargetPractitioner: "طبيب",
  serviceOverrideTargetLocation: "فرع",
  serviceOverrideTargetGroupLabel: "السعر الخاص لـ",
  serviceOverrideTargetError: "اختار طبيب أو فرع (واحد بس)",
  serviceOverrideDeleteAction: "حذف",
  servicePriceInvalidError: "السعر ده مش صحيح",
  serviceNameRequiredError: "لازم تكتب اسم الخدمة",
  serviceNameTakenError: "فيه خدمة تانية بالاسم ده",
  serviceDurationInvalidError: "المدة من 5 لـ 480 دقيقة، كل 5 دقايق",

  // Panel C — staff and permissions.
  staffNewAction: "＋ إضافة موظف",
  staffNameLabel: "الاسم",
  staffPhoneLabel: "رقم الموبايل",
  staffRoleLabel: "الصلاحية",
  staffLocationScopeLabel: "نطاق الفروع",
  staffPractitionerScopeLabel: "نطاق الأطباء",
  staffPinLabel: "الرقم السري (4 أرقام)",
  staffNewPinLabel: "رقم سري جديد",
  scopeAll: "الكل",
  scopeListed: "محدد",
  scopeSelf: "نفسه",
  staffActiveLabel: "مفعّل",
  staffInactiveBadge: "موقوف",
  staffLastOwnerError: "لازم يفضل مالك واحد نشط على الأقل",
  // The note box under the staff list when the last active owner's switch is locked.
  staffNoteLabel: "ملاحظة:",
  staffLastOwnerNote: "مش قادر تخفّي المالك — العيادة لازم عندها مالك واحد شغّال على الأقل.",
  // `.staff-name .role` after a membership tied to a practitioner ("المالك · طبيب").
  staffPractitionerRoleSuffix: "طبيب",
  // `.runrow .count`: "حد أدنى: 1 مالك".
  staffMinimumPrefix: "حد أدنى:",
  staffMinimumOwner: "1 مالك",
  // The PIN status badge (settled deviation: never any digit of the PIN).
  staffPinSetBadge: "مُعيّن ✓",
  staffPinUnsetBadge: "غير مُعيّن",
  staffNameRequiredError: "لازم تكتب اسم الموظف",
  staffNameTooLongError: "الاسم 120 حرف بالكتير",
  // Adding staff happens on the server (db/staffSettings.ts's addStaffMember).
  staffAddNeedsConnection: "إضافة موظف محتاجة اتصال بالإنترنت",
  staffAddNotAllowedError: "مش مسموح تضيف موظف من الجهاز ده",
  staffDoctorTakenError: "الدكتور ده مربوط بحساب تاني بالفعل",
  staffAddFailedError: "الموظف ماتضافش، جرّب تاني",
  staffPinLengthError: "الرقم السري لازم يكون 4 أرقام",
  staffPhoneInvalidError: "الرقم ده مش صحيح",
  staffPhoneTakenError: "الرقم ده مستخدم قبل كده",
  staffPractitionerRequiredError: "لازم تختار طبيب واحد",
  // Confirmation after a PIN change: prefix + name + suffix.
  staffPinChangedPrefix: "اتغيّر الرقم السري لـ",
  staffPinChangedSuffix: "— لازم تدخل بيه المرة الجاية",

  // Panel D — practitioners (name, title, syndicate number).
  practitionerSyndicatePrefix: "رقم النقابة",
  practitionerNoSyndicate: "من غير رقم نقابة",
  practitionerNameLabel: "الاسم",
  practitionerTitleLabel: "اللقب أو التخصص",
  practitionerTitlePlaceholder: "مثلاً: استشاري العلاج الطبيعي",
  practitionerSyndicateLabel: "رقم النقابة",
  practitionerNameRequiredError: "لازم تكتب اسم الطبيب",
  practitionerSyndicateTooLongError: "رقم النقابة 50 حرف بالكتير",
  practitionerSaveFailedError: "ما اتحفظش، جرّب تاني",

  // Shared settings actions.
  settingsSaveAction: "حفظ",
  settingsCancelAction: "إلغاء",

  // The in-room general visit form (reference screen 10): a small pill on an
  // in_room or completed row, next to the ellipsis, opening a sheet with the
  // two v1 fields. The doctor opens it deliberately — it never opens itself
  // when a visit becomes in_room (see screens/day/VisitFormSheet.tsx).
  visitFormPillLabel: "التسجيل",
  visitFormLoadingLabel: "جارٍ التحميل...",
  visitFormComplaintLabel: "الشكوى الرئيسية",
  visitFormComplaintPlaceholder: "مثال: ألم في الركبة اليمنى من أسبوعين",
  visitFormDiagnosisLabel: "التشخيص",
  visitFormDiagnosisPlaceholder: "مثال: التهاب أوتار",
  // Shown next to a field for two seconds right after its autosave commits,
  // then fades — never a permanent "saved" state occupying layout space.
  visitFormSavedIndicator: "اتحفظ",
  // Shown on a completed row with no visit_form_data row at all — a passive
  // note, not a warning: completing a visit never requires the form to be
  // filled (see db/visitForm.ts and db/visitCompletion.ts's deliberate
  // decoupling).
  visitFormEmptyHint: "الزيارة اتقفلت من غير تسجيل",
} as const;
