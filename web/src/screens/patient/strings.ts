// Arabic strings for the patient profile (reference screen 18, "ملف المريض")
// and the patients page that finds one (no reference screen).
export const patientProfileStrings = {
  appBarTitle: "المرضى",
  sheetTitle: "ملف المريض",
  loadingLabel: "جارٍ التحميل...",

  // The patients page: search and results.
  searchLabel: "دوّر على مريض",
  searchPlaceholder: "دوّر بالاسم أو رقم التليفون",
  searchPrompt: "اكتب اسم أو رقم",
  searchNoMatch: "مفيش مريض بالاسم ده",
  resultsLabel: "نتايج البحث",
  lastVisitPrefix: "آخر زيارة",
  noVisits: "مفيش زيارات",
  backToSearch: "رجوع للبحث",
  showArchivedLabel: "إظهار المؤرشفين",
  archivedBadge: "مؤرشف",

  // Archiving (db/patientArchive.ts), under the hero.
  archiveAction: "أرشفة المريض",
  restoreAction: "إرجاع من الأرشيف",
  archivedLine: "المريض ده في الأرشيف: مش بيظهر في البحث ولا في الحجز، وتاريخه وفواتيره زي ما هي",
  archiveBlockedUpcoming: "مينفعش تأرشف المريض وعنده حجز جاي. الغي الحجز الأول أو استنى لما يخلص.",
  archiveFailed: "معرفناش نأرشف المريض. جرّب تاني.",
  restoreFailed: "معرفناش نرجّع المريض. جرّب تاني.",

  // `.pt-hero`
  ageUnit: "سنة",
  genderMale: "ذكر",
  genderFemale: "أنثى",
  firstVisitLabel: "أول زيارة:",
  statVisits: "زيارات",
  statPlan: "خطة",
  statBalance: "متبقي",
  planOngoing: "جارية",
  planStopped: "متوقفة",
  planCompleted: "اكتملت",

  // `.pt-tabs`
  tabsLabel: "تصنيف الأحداث",
  tabAll: "الكل",
  tabVisits: "زيارات",
  tabRx: "وصفات",
  tabMessages: "رسائل",
  tabPayments: "مدفوعات",
  tabNotes: "ملاحظات",
  emptyAll: "لسه مفيش حاجة في ملف المريض",
  emptyVisits: "لسه مفيش زيارات",
  emptyRx: "لسه مفيش وصفات",
  emptyMessages: "لسه مفيش رسائل",
  emptyPayments: "لسه مفيش مدفوعات",
  emptyNotes: "لسه مفيش ملاحظات",

  // `.pt-timeline`
  timelineLabel: "سجل المريض",
  dayToday: "النهارده",
  planStartSuffix: "بداية خطة الرعاية",
  showOlder: "اعرض أقدم",
  months: ["يناير", "فبراير", "مارس", "أبريل", "مايو", "يونيو", "يوليو", "أغسطس", "سبتمبر", "أكتوبر", "نوفمبر", "ديسمبر"],

  // `.pt-event.visit`
  visitIcon: "ز",
  visitTitle: "زيارة",
  // The status word in the front desk's "زيارة — خلصت" (domain/clinicalAccess.ts).
  visitCompletedStatus: "خلصت",
  sessionPrefix: "جلسة",
  sessionOf: "من",
  doctorPrefix: "د.",
  complaintPrefix: "شكوى:",
  examPrefix: "الفحص:",
  investigationsPrefix: "تحاليل وأشعة:",
  prescribedPrefix: "وصف",

  // `.pt-event.rx`
  rxIcon: "Rx",
  rxTitle: "وصفة طبية",
  rxPrinted: "اتطبعت",
  rxNotPrinted: "لسه ما اتطبعتش",

  // `.pt-event.msg`
  msgIcon: "✉",
  channelWhatsApp: "واتساب",
  channelSms: "SMS",
  msgOpened: "اتفتحت",
  msgSent: "اتبعتت",

  // `.pt-event.pay`
  payIcon: "₤",
  payTitle: "دفعة",
  invoicePrefix: "فاتورة",
  currencyUnit: "ج.م",

  // note
  noteIcon: "✎",
  noteTitle: "ملاحظة الطبيب",

  // Entry points elsewhere.
  openProfile: "افتح الملف",
  historyQuick: "التاريخ المرضي",
  invoicesQuick: "الفواتير",
  menuLabel: "ملف المريض",
} as const;

/** The clinical profile's strip and editor (screen 23's `.clin`, docs/design-phase-2-4.md's P5). */
export const clinicalProfileStrings = {
  stripLabel: "البيانات الطبية",
  allergies: "حساسية",
  conditions: "أمراض مزمنة",
  medications: "أدوية حالية",
  unrecorded: "مش متسجّل حساسية",
  noneKnown: "مفيش حساسية معروفة",
  edit: "عدّل",
  sheetTitle: "البيانات الطبية",
  allergiesLabel: "الحساسية",
  allergyPlaceholder: "مثال: بنسلين",
  noneKnownToggle: "مفيش حساسية معروفة",
  conditionsLabel: "أمراض مزمنة",
  conditionPlaceholder: "مثال: ضغط",
  medicationsLabel: "أدوية حالية",
  medicationNamePlaceholder: "اسم الدوا",
  medicationDosePlaceholder: "الجرعة",
  add: "أضف",
  remove: "شيل",
  save: "احفظ",
  cancel: "إلغاء",
  errorConflict: "شيل الحساسية المكتوبة الأول، أو سيب «مفيش حساسية معروفة»",
  errorTooMany: "كتير: 20 حساسية، و20 مرض، و30 دوا بالكتير",
  errorTooLong: "سطر طويل، 200 حرف بالكتير",
  errorNotPractitioner: "البيانات الطبية بيكتبها الدكتور بس",
  errorStale: "البيانات اتغيّرت من جهاز تاني، اقفلها وافتحها تاني",
  errorFailed: "ما اتحفظش، جرّب تاني",
} as const;
