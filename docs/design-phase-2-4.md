# Phases 2 and 4, and the visit-review assistant

What this phase adds to Clintra, and why. The screens are 20 to 32 of
`docs/reference/clintra-screens-v2.html`; `docs/design-rule.md` says how a
screen is matched to its reference. Each section below names what is
stored, who may read and write it, and what stays derived.

## Rules shared by every part

**Offline first.** Everything here works with no connection and syncs
later, except four things that need the server at the moment they happen:
publishing a form (P6), the patient's page and automatic messages (P9), and
the assistant (P10). A control that needs a connection says so and keeps
the rest of the screen usable.

**New synced tables** follow `api/docs/rls.md`'s "How to add a new table":
a uuid made on the device, `org_id` with composite foreign keys, `rev`,
FORCE RLS with both `USING` and `WITH CHECK`, exact grants, the syncable
lists on both sides, pull and bootstrap (new stages after the last one),
`docs/schema.md`, a new Dexie version, a review line, an audit verb and
scope, `FakeTransport`, and the existing safety nets (`StructuralRlsTest`,
`RlsPolicyMatrixTest`, `SyncedFixedColumnsTest`, `AppendOnlyGrantsTest`,
`SupportRedactionCompletenessTest`, `ApiRouteInventoryTest`).

**Clinical content.** `web/src/domain/clinicalAccess.ts` stays the one
reading rule. In an identity-enforced organization the server refuses a
clinical write from anyone who is not a practitioner (the visit's, for a
visit's rows; any practitioner who can see the patient, for the clinical
profile); every new clinical table and column gets that check in
`SyncOpApplier` and a test. A support session never receives clinical rows, columns, files or assistant
output.

**Audit** names the patient and the action, never clinical text.

**Refusals** are per op, with a named reason and an Arabic line in
`web/src/sync/reviewSummary.ts`. The server never rewrites an op.

**Screens** reuse `web/src/components/ui` and the existing tokens; a new
colour token only when a pair fails AA. Buttons in a row or grid are at
least 44 px tall. Every page works at 360 px with no sideways scroll except
the tooth chart, which scrolls inside itself. Every icon-only or
colour-only state also has text for a screen reader. Every new page and
sheet is
in `web/e2e/layout-guard.spec.ts` and the contrast list of
`web/src/designTokens.test.ts`.

**Demo data** (`?demo=1`) has enough invented rows that every new screen
shows something believable on the day it is opened.

## Database roles

Five roles join the role model (`api/scripts/provision-feature-roles.sql`):

| Role | Kind | Owns |
|---|---|---|
| `clintra_jobs` | `NOLOGIN BYPASSRLS` | the job functions: claiming and finishing review and message jobs |
| `clintra_links` | `NOLOGIN BYPASSRLS` | the patient's link page: `link_page` and `link_respond`, the only functions reachable from the internet without a clinic's token |
| `clintra_forms` | `NOLOGIN BYPASSRLS` | the form publishing function |
| `clintra_admin_features` | `NOLOGIN BYPASSRLS` | the panel functions that set a clinic's assistant and automatic-message switches |
| `clintra_worker` | `LOGIN NOBYPASSRLS NOINHERIT` | nothing; the worker process logs in as it and holds `EXECUTE` on the job functions only |

Each function-owner role holds only the columns its function bodies use,
pinned by the grant tests. The worker's password is a deployment secret of
its own (`deploy/bootstrap.sh`'s `db-worker`); the worker is the only
process that reads the model provider's key and the messaging token.

## P1 Follow-ups (screen 20)

A synced table `follow_ups`, one row per visit that asked for one: the due
date, open or closed, and why it was closed (`not_needed`, `refused`,
`unreachable`). No free text. A separate table, because a visit on a
closed day must not change later.

The visit's practitioner sets it under the visit form ("متابعة بعد":
أسبوع، أسبوعين، شهر، تاريخ تاني، من غير متابعة) while the visit is in the
room or completed. Changing the choice moves the due date; "من غير متابعة"
closes it as `not_needed`. A row is never deleted.

Derived, never stored: a follow-up is *booked* while the same patient has a
later visit with the same practitioner that still holds its slot, and
*done* once that visit is completed. A cancelled or missed booking opens it
again.

The page "المتابعات" (after "المرضى", every role) lists four groups with
counts: overdue, due this week, stalled care plans (with tiles; the value
tile needs `reports.view`), and patients not archived whose last completed
visit is more than 180 days ago, with nothing booked, no open follow-up and
no plan under way. Rows send a reminder (the new editable
template `followup_due`, "متابعة متأخرة"), book, or close the follow-up
with a reason. "مقترح النهارده" suggests the reminder for follow-ups due
within 2 days or up to 14 days late, not booked and not already reminded
for that due date.

Decisions taken while building it:
- A due date is after the visit's day and at most 730 days after it; the
  server holds the same bounds. "من غير متابعة" made first stores the visit's
  day plus a week as its due date (the column is never empty).
- "Not already reminded for that due date": a `followup_due` message for the
  visit opened on or after the day that date's reminder window opened (two
  days before it). A reminder for a date the doctor has since moved does not
  count.
- "Later visit" means a later day than the visit that asked for the
  follow-up, with the same practitioner. "No open follow-up" (lapsed) means
  none still waiting: one the patient came back for stays `open` but no
  longer counts.
- A follow-up stands while its visit still names its patient and holds its
  slot. A visit row freed and reused for another booking keeps its id, so the
  visit's chips, the page and the suggestions ignore a follow-up that no
  longer stands; the server checks patient, doctor and branch on create
  only, so the earlier follow-up stays closable.
- A follow-up the front desk closed shows its reason in the visit
  ("اتقفلت: المريض رفض"), with no chip pressed. The doctor's name on a row
  appears only when the clinic has more than one doctor.
- The page's "احجز" opens the day screen's booking sheet with the patient
  chosen and the service chosen as usual (`BookingPrefill` without a session);
  a stalled plan's "احجز الجلسة" books its next session as the plan sheet does.
- A stalled plan's "ابعت تذكير" sends `followup_due` on the plan's last booked
  visit, its date the next session's, and is not offered while the next
  session has no day; a lapsed patient's row offers
  "ابعت رسالة" (a custom message on the last visit) and "احجز", since there is
  no follow-up to close.
- Row buttons and the visit's chips are 44 px tall (`.sm.plain` is the new
  `plain` button variant, `.chip` the new `chip` toggle variant). The demo's
  follow-up dates sit outside "مقترح النهارده"'s window, so the demo day's
  suggestions read as before.

## P2 Weekly report and morning summary (screens 21, 22)

The weekly report is the first tab of "التقارير". A week runs Saturday to
Friday in Cairo, and the page opens on the last finished one. Its rows: the
no-show rate (`dashboardModel.noShowRate`, with the counts beside it, and
only the counts when fewer than 5 visits were completed or missed),
completed visits,
cancellations, new patients (first completed visit ever in that week), the
amount collected (counted as the dashboard counts it), the median wait
(`started_at − arrived_at`) and the median consultation. The difference
column says in words which way is better: fewer absences and less waiting
are good. Percentages differ in points, never in percent of percent. Bars
show each day against the week before; a day with no work keeps its place.
"اطبع التقرير" prints one A4 page; "انسخ الملخص" copies plain Arabic text
with no patient names. A doctor sees their own rows only.

The morning summary is the first card of the doctor's screen, and sits
above the owner's dashboard for an owner who is not a practitioner. It
greets, gives the date and the first appointment, shows tiles, and lists
only the "محتاج منك" lines that have something: postponement requests,
completed visits with no diagnosis in the last 7 days, overdue follow-ups,
stalled plans, invoices owed for more than 7 days, and items waiting in the
sync review. Money lines need `reports.view`. "اقفله لحد بكرة" is a device
preference for that member and that day.

Decisions taken while building it:
- "مرضى جداد" reads "new of patients seen": patients whose first completed
  visit ever falls in the week, out of the distinct patients with a
  completed visit that week.
- The owner's doctor chips, the week steps (not past the last finished
  week), and every figure are computed on the device from what it holds, as
  the dashboard is. Below 600px the table stacks into one entry per row, so
  a phone never scrolls sideways; the bars keep all seven days.
- The morning summary's lines open: overdue follow-ups and stalled plans,
  the follow-ups page on that tab; a visit without a diagnosis, its visit
  form (only where the doctor's screen can open it, so not above the owner's
  dashboard); owed invoices, the unpaid-invoices report on the range of
  invoices issued more than a week ago and within a year (the longest
  report range), the same invoices the line counts; the sync review, its
  sheet. The postponement line arrives with P9. Each line counts what the
  place it opens lists: the follow-up lines the page's rows for this member,
  the owed line the doctor the report opens on (every doctor for an owner).
- The card reappears on the next Cairo day. It is read when it shows, and
  again when the day or the branch changes or a visit form closes, not on
  every write. Today's tiles count the doctor's screen's branch.
- The demo (`?demo=1`) also holds both doctors' last two finished weeks
  (`web/src/db/demoWeeklyHistory.ts`): paid invoices in another device's
  number series, so this device's own numbers are untouched, and every
  completed visit with a diagnosis but one.

## P3 Prescriptions (screen 24)

A drug's duration gains a number of days (`duration_days`, 1 to 730) and an
ongoing flag. Chips fill both; typed text is parsed by a pure function for
the common Arabic and English forms, and anything else leaves the number
empty. The printed text stays what was written.

"كرّر آخر وصفة" copies the drugs of the patient's latest prescription that
has any (any doctor of the clinic, not this visit's) into this visit's, in
one transaction, skipping a drug already there by normalised name.

Saved prescriptions (`prescription_templates`, synced) belong to one
practitioner, hold at most 20 drugs, and are validated on the server, which
lets only that practitioner create or edit them. A drug has *run out* when its printed day plus its days is
before today, it is not ongoing, and no later prescription of the patient
names it again (used by P8).

Recorded allergies stay visible above the drug form. There is no automatic
allergy or interaction check: a silent check would read as "safe", and it
needs a drug database the product does not have.

## P4 Book all sessions (screen 25)

From a care plan, "احجز كل الجلسات" books every suggested session at once.
A pure planner proposes one day per session from the chosen weekdays, a
time (slots mode) and a start day, honouring each session's minimum gap,
working hours and exceptions, the practitioner's other bookings in every
branch, and its own earlier proposals. A taken slot moves to the nearest
free one that day and says so; a closed day gets no proposal, says why,
and the next chosen weekday takes the following session. The horizon is
180 days and at most 40 sessions. Queue mode adds to that day's queue.

All chosen sessions are written in one transaction on the device, through
the existing booking writers, each as its own sync group, so a slot lost to
another device goes to the review alone.

Decisions taken while building it:
- The sessions offered are the plan's suggested ones (planned, not booked,
  not skipped), in sequence; the first one's gap counts from the last
  booked or done session's day. The start day defaults to the first
  suggested session's date, or today when that has passed; the weekdays to
  the start day's; the time to the branch's first slot.
- A slot is taken by a visit of the doctor that holds its place, at any
  branch, within the slot's length, or by an earlier proposal. A tie between
  two nearest free slots goes to the later one. A wanted time off the grid
  moves the same way and says "برا المواعيد". A day with no free slot (or a
  full queue) reads "اليوم مليان" and is treated like a closed one.
- "غيّر" sets one row's day (and time on a slots day), placed against every
  other row's slot; "سيبها" leaves it out. Rows are not re-planned after a
  change.
- A sync group per session holds its visit, the session's link and the
  plan's own refresh (`db/carePlans.ts`), so a refused slot puts back only
  that session.

## P5 Clinical profile and visit fields (screen 23)

`patient_clinical_profiles`, synced and clinical, one per patient:
allergies, "no known allergies", chronic conditions and current medicines.
"No known allergies" and a non-empty allergy list exclude each other. Any
practitioner of the clinic who can see the patient writes it; the front
desk neither reads nor writes it.

The strip under the patient's header is red with allergies and neutral
without; "مش متسجّل حساسية" (nothing ever recorded) is not
"مفيش حساسية معروفة".

The general visit form gains `exam`, `investigations` and `pregnancy`
(`yes`, `no`, `unknown`) as optional keys of the same current definition.
Pregnancy is asked only for a patient recorded female, aged 12 to 55 or of
unknown age. These keys go through everything that treats the form as two
fields: autosave, corrections and their history, the vitals-only rule
(a front-desk write that touches them is refused), the profile, history
and print rules, and support redaction. Nothing new prints.

Decisions taken while building it:
- The strip sits under the patient's header in the visit, inside the prescription section while a drug form is open,
  and under the profile's hero, for whoever reads clinical text; "عدّل" for a practitioner opens one editor for the
  three lists.
- A new form row still starts with the two original keys; the new ones are written when first saved, so a row looks
  the same from any device. A correction that names only the old two keeps the new ones as stored.
- The front desk's device holds profiles (as it holds prescriptions); no screen shows them to it.

## P6 Specialty forms and builder (screens 26, 27, 28)

A visit keeps its general form row and may have one more, for its
practitioner's specialty form (`practitioners.specialty_id`; `general`
means none). The row keeps the definition version it was written with.

A definition (`schema.version: 2`) is a list of fields: text, textarea,
number, scale, choice, multi, yes/no, measures, heading, and the tooth
chart (system dental form only). One renderer draws any definition and one
validator, shared with the server through a table of cases in `contract/`,
checks data against it.

The system forms are dental (FDI numbering, the patient's right on the
left, findings per tooth and surface, a new visit starting from the
patient's latest chart) and physiotherapy (pain, range of motion and muscle
power, compared with earlier sessions). Neither has been checked by a doctor
of its specialty yet; the hand-off says so.

The owner chooses which form a doctor uses, and builds a clinic's own forms
online (settings → forms): publishing writes the template and a new
definition version through a definer function owned by `clintra_forms`,
with ledger rows so every device pulls them. Removing a form archives it;
visits already written keep theirs.

Decisions taken while building it:

- The clinic's forms reach the other devices by pull: `specialty_templates`
  and `form_definitions` gain `rev` and are pull-only; pushes to them stay
  refused. The system forms still come with the app (`contract/`).
- A form is archived only once no doctor fills it; the owner picks another
  form in settings → doctors first. An archived form is never picked again.
- A field's key is generated once (`f_` and eight random characters, unlike
  every key any version had) and keeps its type in every later version, so
  an answer written with an old version is read by the same field.
- "Shown for" in the builder gives the form to the picked doctors after a
  successful publish, as ordinary queued writes.
- Drafts stay in the device's browser storage, never synced.
- The server holds a visit's specialty row to its definition
  (`invalid_form_value`), and a new one to the visit's practitioner's form
  and one row per template (`form_not_for_visit`).
- The dental chart draws each tooth as five surfaces with mesial toward the
  midline in every quadrant, a ring for a root canal, a frame for a crown,
  a screw for an implant, a dashed red ring for "to extract" and a cross for
  missing; a caries or filling with no surface named colours the whole
  tooth. The tooth picked shows its name ("ضرس أول سفلي شمال").

## P7 Attachments (screen 29)

`attachments` (synced, metadata only) and `attachment_files` (the bytes,
never synced, never in a bootstrap), both in Postgres so the existing
backups, restore drill and tenant isolation cover them. The server checks
ownership, size, hash and the type from the bytes themselves; downloads are
`nosniff`, `private, no-store` and attachments. Reading needs
`clinical.view` or being the uploader; support sessions never read them. A
per-clinic quota refuses with a plain message.

On the device, images are redrawn before saving (which drops EXIF and
location), and a local store holds the bytes: a file waiting to upload is
never evicted and survives reloads. Uploads run one at a time after the
metadata is accepted and resume after a reload. The front desk may add an
attachment and sees its title, kind and date, not its content.

Decisions taken while building it:

- Attachments are organization-wide like the patient (RLS on the clinic
  only); `location_id` records the branch that added one.
- A file waits on the device until its row's create is accepted; then
  files go up one at a time, a thumbnail after its file. A refusal keeps
  the bytes, marked refused and openable from the sync review, and is
  never retried; an unreachable server leaves it waiting.
- Images are redrawn as JPEG (EXIF orientation applied, then dropped). The
  quota counts the recorded sizes of stored files; thumbnails are left out.
- A member changes or removes only an attachment they added (an owner any);
  the server holds it in an enforced clinic.
- `title` is withheld from a support session; the bytes are never sent to
  one.

## P8 Pre-visit summary and timeline (screens 23, 18)

`web/src/domain/previsitSummary.ts` gathers facts from the record since the
last completed visit, each line only when it has something: a weight or
pressure change, new attachments, medicines that ran out, the follow-up
that was due, the plan's progress, and what is owed. It never suggests.
The profile timeline gains attachments, specialty form lines and
follow-ups.

Decisions taken while building it:

- The summary compares this visit's vitals so far (recorded on arrival)
  with the last completed visit that has each one; nothing is compared
  when today's are not recorded yet.
- A new attachment is one added after the last completed visit ended
  (its day when it has no end time); a drug that ran out is
  `domain/rxRunOut.ts`'s; the follow-up is the patient's latest open one
  due on or before today; the plan line names this session's number;
  what is owed sums every unvoided invoice of the patient's visits.
- The card shows only when it has a line, and only to who reads clinical
  content; in the doctor's day it sits in the next patient's brief.
- In the timeline an attachment groups under the day it records
  (`taken_on`), an open follow-up under its due day and a closed one under
  the day it closed; the specialty line is the form's name and its first
  written answer.

## P9 Patient link and automatic messages (screens 31, 32)

A confirmation or reminder may carry a link (`{{confirm_link}}`). The device
makes a random token when the message is opened and stores only its hash;
the stored message keeps the placeholder. The link opens a small
server-rendered page with the clinic, the branch phone, the day and the
time, never the patient's name or the reason for the visit, where the
patient answers "هاجي" or "عايز أأجّل". Opening the page changes nothing.
The server never moves, cancels or confirms a visit: the clinic sees the
answer on the day row and in the morning summary.

Automatic sending through WhatsApp's Cloud API exists behind a per-clinic
switch, off by default and set only from the panel. Confirmations go two
minutes after booking, reminders at 18:00 Cairo the day before, nothing
between 21:00 and 10:00, and the visit is read again right before sending.
A worker process does the sending and stores only the status.

## The live turn (screens 33, 34, 35)

A patient waits at home, not in the clinic. On the visit's day the link of
the confirmation message shows how many are ahead and about when, and the
front desk sees who is close and not here yet. One wrong number loses the
patient's trust, so every rule prefers saying less to saying something
false. One pure rule in two places, `web/src/domain/turn.ts` and
`api/app/Support/Turn/TurnCalculator.php`, held together by
`contract/turn-cases.json`; the day screen's expected time uses it too.

- **In:** the mode, now, the day's delay, the session's start, the doctor's
  recent median, and the day's visits of that doctor at that branch as
  anonymous rows `{status, position, scheduled_at, arrived_at, started_at,
  ended_at}` (times only: no id, no name).
- **Order:** position in queue mode, `scheduled_at` in slots mode, as the
  clinic's own screens call.
- **Passed:** a visit not yet arrived is passed when someone after it was
  called and, at the moment of that call, nobody before it sat in the
  clinic waiting (arrived by then and not called by then, whatever their
  status is now: a patient who waited and left, marked cancelled or missed
  since, was still sitting at that call). If somebody did, the call was a
  jump (an urgent case) and says nothing about the rest. In slots mode only a
  call at or after the visit's own time counts. It is decided at the time of
  the call, so a late patient walking in afterwards changes nothing. An
  arrival with no time counts as there since the start, while its status says
  it came. A visit moved to another time (rescheduled) never sat. Nothing
  records when a patient left, so one who waited and left sits at every later
  call of the day: nobody after them is marked passed again that day.
- **Ahead** = whoever is in the room, plus everyone before them who still
  holds a place (booked, confirmed or arrived) and is not passed. Someone
  passed is not ahead of anybody until they arrive. In slots mode someone
  not arrived 15 minutes after their time is not ahead either. Visits are
  counted, never positions subtracted.
- **About when** is a range: the early end counts only those ahead who have
  arrived, the late end all of them, each at the median (the one in the room
  at what is left of it, never under a quarter). Before the doctor starts it
  counts from the session's start plus the delay; in slots mode never
  before the patient's own time. Rounded out to 5 minutes; 10 minutes or
  less is one time ("حوالي"). The median is today's after 2 consultations,
  else the doctor's at that branch over 30 days if it holds 10, else no time.
- **Freshness:** the newest pull of any device of the clinic. Under 2
  minutes "اتحدّثت دلوقتي"; up to 5 "آخر تحديث من N دقايق"; 5 to 10 the
  count without a time; over 10 "مفيش تحديث من العيادة" with the phone.
- **Before the session:** before the start plus the delay with nobody called,
  staleness does not matter. Fresh, the page says when the doctor starts
  with the count. Stale, it shows the number (or the visit's time), "الدكتور
  بيبدأ حوالي …" and the buttons, with no count and no freshness line; with
  no known start, the page of the days before. After the start, stale is
  stale.
- **No movement:** once the session has started, if the day's newest
  arrival, call or end (or the start itself) is older than 30 minutes and
  than 3 medians, the page shows the count without a time and "آخر حركة في
  الدور من N دقيقة. لو قلقان اتصل" with the phone: the device that runs the
  queue may be the one offline while another keeps the clinic fresh. The
  worker sends no "دورك قرّب" then (`skipped`, `no_movement`).
- **States:** not started, waiting, near (ahead at most the branch's setting,
  1 to 4, default 4), next, your turn, passed ("تعالى دلوقتي وبلّغ الاستقبال
  أول ما توصل، أو اتصل"), done, stale, gone.
- **The page** is `GET /r/{token}`, the same link, alive through arrived, in
  the room and completed until 06:00 the next morning. `link_page()` (owned
  by `clintra_links`) is the only way in: one indexed read, no write. It
  reloads itself by a meta refresh; no script, no name.
- **The front desk:** "قرّب دورهم ولسه ماوصلوش" (not arrived, near, nearest
  first, up to 5) with a WhatsApp message or "أخّره في الدور"; from a delay
  of 15 minutes, the late doctor's card. The owner turns the turn on or off
  per branch and sets when the patient is told. "شوف اللي المريض بيشوفه"
  draws the patient's page on the device.
- **Automatic:** `turn_link`, `turn_near` and `doctor_late` through the
  worker, off per clinic by default, read again right before sending, from 2
  hours before the doctor's start and never between 01:00 and 08:00, except,
  before 06:00, for a visit whose session is still running (an evening clinic
  open past 01:00; docs/clinic-day.md).

## P10 Visit-review assistant (screens 23, 30, 32)

After writing the complaint and a first impression, the doctor may ask for
a second look: what could be dangerous, what else could explain the
findings with the evidence for and against, what is missing, and which
tests to consider. The doctor decides. It never writes into the visit by
itself, never gives a dose, a treatment, a percentage or a reference, never
sends the patient's identity, images or files, and never blocks the visit.
It is off for every clinic until the Clintra team turns it on, with a
monthly cap, and a kill switch covers every clinic. In code it is called
`review` ("assistant" is the front-desk role).

## P11 Wrap-up

Hand-off documents, dry-run scenarios, performance budgets with 5,000
patients and 200 attachments, code splitting of the new pages, and the
bundle size before and after.
