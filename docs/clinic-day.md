# The clinic's day

Many Egyptian clinics work in the evening, often past midnight (20:00 to
01:00). For Clintra, a clinic's day ends at **06:00 Cairo**, not at midnight:
from 00:00 to 05:59 the clinic is still on the evening before.

## One rule, three places

| Where | What |
|---|---|
| web | `clinicDay(instant)`, `clinicInstant(day, time)`, `sessionMinutes(start, end)`, `sessionsOverlap()` in `web/src/domain/time.ts`; `useClinicDay()` renders again at 06:00 |
| API | `App\Support\ClinicDay` (`of`, `today`, `instant`, `session`, `overlap`) |
| SQL | `clinic_day(timestamptz)` and `clinic_time(date, time)` (migration 000106) |

`contract/clinic-day-cases.json` holds them together (23:59, 00:00, 05:59,
06:00, both Cairo clock changes, sessions, overlaps, words), run by
`web/src/domain/clinicDay.test.ts`, `api/tests/Unit/ClinicDayTest.php` and
`api/tests/Feature/ClinicDayHoursTest.php`. The rule is on the wall clock:
on the night the clocks change, 06:00 still starts the day.

## What is a clinic day, and what stays calendar

Clinic day: `visits.visit_date`, `day_state.date`, `cash_close.date`, every
"today" of the clinic's own screens, the day close, an invoice's and a
payment's day, the owner's dashboard, the weekly and range reports (a payment
at 00:40 on the 1st is last month's, so days always add up to their month),
the live turn and its messages.

Calendar: birth years and ages, dates a person picks (a follow-up's due date,
an attachment's "taken on"), invoice and prescription numbering years, printed
dates and times (a receipt at 00:40 prints the real date and time), the
platform's own billing figures and monthly message caps, the 18:00 reminder.

A follow-up stores the picked date as entered. Its presets add 7, 14, or 30
days to the visit's clinic day. The follow-up lists, reminders, patient profile
and morning summary compare the stored date with the current clinic day.

`web/eslint.config.js` (a lint rule, with the calendar uses listed by file) and
`api/tests/Unit/ClinicDayGuardTest.php` fail when new code takes a day from the
clock any other way.

## Working hours past midnight

An end before the start means the next morning, up to 06:00; an end equal to
the start is refused, and so is a session past 06:00. This holds for weekly
hours, a day's exception, slot making, "outside hours", booking, the
all-sessions planner, the turn's session start and the worker's window. A
00:30 slot is on the evening's day and listed after 23:30; its `scheduled_at`
is the real instant. Two sessions of one doctor on one weekday may not
overlap, in any branch (the device refuses with `overlaps_other_session`, the
API with `schedule_overlap`; refused hours, weekly or a day's own, are
`schedule_invalid`). An update that leaves the stored hours as they are is not
checked again. With two sessions of a doctor on one weekday at a branch, the
turn's session start is the first of the clinic day. The turn's automatic
messages keep their quiet hours (01:00 to 08:00), except before 06:00 for a
visit whose session is still running.

## Booking links

The confirmation sends the booking link when it can go out at least three
hours before the visit. With automatic turn messages enabled for the clinic
and the branch turn on, a still-booked visit can get a `turn_link` on its
clinic day if its confirmation cannot go in time. A confirmation marked as
sent by the front desk counts for that booking. The link follows the turn's
quiet hours and can go out from two hours before the doctor's start.
A booking link waits for a fresh sync from the clinic while the visit is still
booked and the clinic day is open. A device can work across branches, so a sync
from any of the clinic's devices counts. For a slot, the wait also ends at its
time. Near-turn and delay messages skipped for stale data can be queued again
once a fresh sync confirms the patient is still near or the doctor is still
delayed. An uncertain send, such as a missing provider response, blocks a
second booking link because the first may have arrived.

## Words after midnight

For a visit at 00:30 on Friday, the patient reads "الجمعة 12:30 بعد نص الليل
(ليلة الخميس على الجمعة)". The phrase in parentheses names the clinic day's
weekday followed by the real date's weekday. The booking sheet, confirmation,
reminder, booking link message, patient page and message previews use these
words for times from 00:00 to 05:59 (`afterMidnightText` /
`CairoText::afterMidnight`, `CairoText::visitDayAndTime`).
