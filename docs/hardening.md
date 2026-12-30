# Phase 10 — hardening: acceptance criteria measurement

This document measures v1 against every acceptance criterion in the
specification's section 11 (معايير القبول), one section per criterion, and
records the result. **This is a measurement pass, not a fix pass** — a
failing or unmeasurable criterion is recorded here, not corrected in this
task.

## Summary

Of 9 criteria: **6 pass** by automated measurement, **1 fails** by automated
measurement (app-open latency, environment-sensitive — see below), and **2
cannot be fully automated** (the 8-hour offline drill and the 30-scenario
simulated day), for which this document specifies the exact manual drill
instead. No correctness bug was found in the application while writing the
measurement specs — two apparent failures during authoring both turned out
to be flawed test assumptions, not application defects: an offline/sync test
that assumed a booking always inserts a new row (see section 8 — the
booking flow correctly reuses a freed cancelled/no-show visit's row instead)
caught locally, and a search test with an ambiguous locator (the exact
search query also appeared, as a substring, in the unrelated "+ new
patient" prompt row) that only surfaced on CI, since the race between the
two matching elements happened to resolve the same way on every local run.
Both were fixed before this document's numbers were finalized.

| # | Criterion | Method | Result | Verdict |
|---|---|---|---|---|
| 1 | Existing patient booking: 3 taps, ≤3s | Auto | 3 taps, ~0.4–0.7s | ✅ Pass |
| 2 | New patient booking: ≤6s | Auto | ~0.5–0.7s | ✅ Pass |
| 3 | App opens on today: ≤1s | Auto | 0.75s–2.3s (host-dependent) | ❌ Fail (see caveat) |
| 4 | Search by name, 5000 patients: <0.5s | Auto | ~0.16–0.43s | ✅ Pass |
| 5 | Marking arrival: 1 tap | Auto (regression) | 1 tap | ✅ Pass |
| 6 | Moving to tomorrow: ≤3 taps | Auto | 3 taps | ✅ Pass |
| 7 | Offline: 8 hours, zero data loss | Manual drill (documented below) | Not yet run | ⏳ Pending manual run |
| 8 | Sync after disconnect: no duplication, no loss | Auto: fake transport (e2e) + real API, two devices (`test:live`, local) | Converges on both since #37; before #37 only the fake transport had been measured | ✅ Pass (live run local only, not CI) |
| 9 | Simulated clinic day: 30 scenarios, zero errors | Manual drill (checklist below) | Not yet run | ⏳ Pending manual run |

All automated criteria live in `web/e2e/hardening.spec.ts`, kept separate
from the interaction-correctness specs so a slow or loaded CI run degrades a
number here rather than corrupting an unrelated test's timeout budget. It
runs once, on the `desktop` Playwright project only (see
`playwright.config.ts`'s `testIgnore` on `mobile`) — timing numbers measured
twice on the same engine at a different viewport would not be a second data
point, only doubled CPU contention.

---

## 1. Existing patient booking: 3 taps, 3 seconds or fewer

**Measurement**: automated, `web/e2e/hardening.spec.ts` → `"existing patient
booking: 3 taps, under 3 seconds"`. Reuses the exact 3-tap flow already
proven in `web/e2e/booking-sheet.spec.ts` (tap an empty slot → tap the
patient result → tap confirm) and additionally times the whole sequence
with a wall clock.

**Result**: 3 taps, measured wall-clock time **~435–621ms** across several
runs — roughly 5–7× under budget.

**Verdict**: ✅ Pass.

**بالعربي**: حجز مريض قديم بيتم بثلاث لمسات بالظبط، وبيستغرق أقل من نصف ثانية
في المتوسط — بعيد جدًا عن حد الثلاث ثوانٍ المطلوب في المواصفة.

---

## 2. New patient booking: 6 seconds or fewer

**Measurement**: automated, same file, `"new patient booking completes in
under 6 seconds"`. Flow: tap an empty slot → type a new name → tap "+ مريض
جديد" → tap "إضافة" (submit, phone left empty — the specification's
"name is the only required field" rule) → tap "احجز" (confirm). 4 taps
total, though the specification only sets a time budget for this one, not a
tap count.

**Result**: **~508–686ms** — about 9–12× under the 6-second budget.

**Verdict**: ✅ Pass.

**بالعربي**: حجز مريض جديد (باسم بس، من غير رقم) بياخد أقل من ثانية، بعيد جدًا
عن حد الست ثواني.

---

## 3. Opening the app on today: 1 second or fewer

**Measurement**: automated, same file, `"opening the app renders today's
view within 1 second on a cold cache"`. `App.tsx` mounts `DayScreen`
unconditionally — `LockScreen` is a sibling overlay on top of it, never a
gate in front of it — so the practitioner switcher becomes visible purely
once the seed and static-data load finish, independent of whether a PIN
session exists. The test navigates fresh (Playwright gives every test its
own browser context, i.e. a genuinely cache-cold profile) and times from
navigation start to that switcher becoming visible.

**Result**: this is the one criterion that did **not** measure cleanly.
Across repeated runs on the machine this suite was authored on:
- In true isolation (this test alone, one worker, nothing else competing
  for the CPU): a stable **~750–800ms** — comfortably under budget.
- Run alongside the rest of the suite, or repeated back-to-back: **1.1s to
  2.3s** — over budget, sometimes by more than 2×.

That swing is far wider than ordinary Playwright worker parallelism would
explain on its own. The honest reading is that this number is **sensitive
to host CPU load** in a way the actual booking/search/move criteria above
are not (those have 5–12× headroom; this one has none). Because of that
sensitivity, `hardening.spec.ts`'s automated check for this one criterion
only asserts a loose 5-second regression guard (catching a genuine 5×
regression) — the strict 1-second number is judged here, by a human reading
real measurements, not by an assertion that would otherwise flip between
green and red based on host noise unrelated to the app.

**Verdict**: ❌ **Fails as currently measured** on this development machine.
Whether it fails on the actual target hardware (a tablet, running the built
PWA, not a shared dev sandbox) is unknown and is exactly the gap a
stopwatch-on-real-hardware measurement (per the specification's own
"measured with a stopwatch, not a feeling" principle) would close. See the
failing-criteria section at the end for what would need to happen next.

**بالعربي**: فتح التطبيق على شاشة اليوم بياخد من ٠.٧٥ لـ ٢.٣ ثانية حسب حمل
الجهاز وقت القياس — الرقم مش مستقر، وده نفسه المشكلة: المعيار محتاج يتقاس على
تابلت حقيقي بساعة توقيت زي ما المواصفة بتقول، مش على جهاز تطوير مشغول بحاجات
تانية في نفس الوقت.

---

## 4. Search by name: under 0.5 second with 5000 patients

**Measurement**: automated, same file, `"search by name returns a result
under 0.5 second with 5000 patients"`. `searchPatients()`
(`web/src/db/patientSearch.ts`) does a full `db.patients.toArray()` scan on
every query — there is no name index used for substring search — so this is
a genuine worst-case: the test seeds 4,994 filler patients plus one
distinctively-named target directly through IndexedDB (bypassing the app's
own create flow, which would make fixture setup itself the slow part),
bringing the total to exactly 5,000, then types the target's full name into
the booking sheet's search field and times from that keystroke to the
result row appearing — which includes the UI's own 120ms input debounce
(`SEARCH_DEBOUNCE_MS` in `BookingSheet.tsx`), not just the raw query
function. Nothing is cleaned up afterward: the browser context (and its
IndexedDB) is torn down by Playwright the moment the test ends, the same as
every other spec's isolation.

**Result**: **~160–430ms** across runs (higher under parallel-worker CPU
contention, same as the app-open number in section 3, but always comfortably
inside budget here), including the 120ms debounce — at least 15% headroom
even in the slowest observed run, in this worst case (a match effectively at
the end of an unindexed linear scan).

**Verdict**: ✅ Pass. Comfortable now, but worth flagging: this scales
linearly with patient count and is not indexed. It is not a problem at 5,000
patients; whether it stays comfortable at 20,000+ (a plausible multi-year
count for a busy general clinic) has not been measured and would be worth
another data point before assuming it stays fine forever.

**بالعربي**: البحث بالاسم وسط ٥٠٠٠ مريض بياخد أقل من ربع ثانية، حتى في أسوأ
حالة (المريض المطلوب آخر واحد في القايمة) — بعيد عن حد نص الثانية، لكن الطريقة
بتفحص كل المرضى في كل مرة من غير فهرس، فلو العدد كبر أوي (عشرين ألف مريض مثلاً)
محتاج يتقاس تاني.

**Update (2026-12-23, Chromium 161)**: Chromium 161 (Playwright 1.66) reads
IndexedDB about five times slower than Chromium 153, and a cold search (the
first after any write or sync pull empties Dexie's cache) read every patient
and *every visit*. Now `searchPatients()` keeps a snapshot of the patients
with their normalised names (dropped on any patients write, in any tab, or a
changed row count; read as soon as the booking sheet or patients screen
opens) and reads only the matches' completed visits through a Dexie v31
`[patient_id+status]` index. The manual benchmark
`web/e2e/patient-search-benchmark.spec.ts` (`SEARCH_BENCHMARK=1`,
`BENCH_CHROMIUM` for another build) gives these medians of 15 cold searches
(a reload before each), typing to result, debounce included, with the old
and new code built and run back to back:

| 5,000 patients | Chromium 153 before → after | Chromium 161 before → after |
|---|---|---|
| few visits | 256 → 174 ms | 879 → 269 ms |
| 20,000 completed visits | 919 → 174 ms | 1405 → 267 ms |

Since 2026-12-23 the hardening test times the search in the page, from the
input event to the first frame showing the result: timing around an
`expect().toBeVisible()` poll (re-checks at ~100, 350, 850 ms) reported a
~400 ms search as ~920 ms whenever it missed one check, which made the test
flaky at the 500 ms limit. Measured that way it reads 254–344 ms (10 runs, two
workers, Chromium 161).

Under the gate's two-worker load the hardening test above measured 887 ms on
Chromium 161 with the visits index alone, and 389 ms with the snapshot.

**بالعربي**: Chrome الجديد (161) أبطأ في قراية IndexedDB، والبحث كان بيقرا كل
الزيارات. دلوقتي بيقرا زيارات المرضى اللي طلعوا في البحث بس، فالبحث وسط ٥٠٠٠
مريض و٢٠ ألف زيارة نزل من ١٫٤ ثانية لحوالي ربع ثانية، والبحث بيحتفظ بنسخة من
أسماء المرضى في الذاكرة بتتجدد مع أي تعديل.

---

## 5. Marking arrival: one tap

**Measurement**: automated regression, same file, `"marking arrival is
exactly one tap"`. Already exercised at the interaction-correctness level
in `web/e2e/day-slots.spec.ts`; this is a deliberately minimal, standalone
lock in the hardening file itself, so the acceptance-criteria suite does not
depend on an unrelated correctness spec to prove this one number. A single
`.click()` on the booked row advances it straight to arrived.

**Result**: 1 tap, by construction (the test contains exactly one `.click()`
between the "booked" and "arrived" assertions).

**Verdict**: ✅ Pass.

**بالعربي**: تسجيل وصول المريض بيتم بدوسة واحدة بس، زي ما المواصفة طالبة.

---

## 6. Moving an appointment to tomorrow: 3 taps or fewer

**Measurement**: automated, same file, `"moving an appointment to tomorrow
takes 3 taps or fewer"`. Flow: tap the row's ellipsis (⋯) → tap "نقل لميعاد
تاني" → tap a slot in tomorrow's group in the move sheet (`moveVisit()`
runs immediately on that tap, no separate confirm step). `MoveVisitSheet`
renders one group per day from today through today+7, in order, skipping
any day with zero empty slots (`moveTargets.ts`); the seeded day always has
some remaining slots (so it renders at index 0) and tomorrow has no
bookings on it at all (so it always has slots and always renders right
after, at index 1) — the test picks that group specifically rather than
assuming a fixed slot count.

**Result**: 3 taps, by construction.

**Verdict**: ✅ Pass.

**بالعربي**: نقل ميعاد لبكرة بياخد ثلاث لمسات بالظبط: القائمة، اختيار "نقل"،
ثم اختيار الميعاد الجديد — تحت الحد المسموح.

---

## 7. Offline operation: 8 hours, zero data loss

**Measurement**: **cannot be fully automated** — this app's write path
(`db/mutate.ts`) is IndexedDB-only and never awaits a network call, so there
is nothing an automated test can meaningfully "fail" here beyond what
section 8 already exercises over a much shorter window. An 8-hour clock is
also impractical to hold open in CI. What automation *can't* substitute for
is real device behavior over real elapsed time: OS-level power management,
browser tab eviction/suspension, IndexedDB storage-quota pressure, and a
human actually forgetting to reopen the tab — none of which a Playwright
run reproduces.

**Manual drill** (run this on the actual deployed URL, on the target
tablet, not a desktop browser):

1. Open the app, log in, confirm today's grid is visible and populated.
2. Turn off Wi-Fi at the OS level (not devtools) — a genuine radio-off
   disconnect, matching how a clinic's real internet drop would look.
3. Confirm the header's connectivity chip flips to "شغّال محلي" (local-only)
   within a few seconds.
4. Over a **real 8-hour window** (a full clinic shift, ideally — do not
   compress this into a rapid burst; part of what this measures is
   long-elapsed-time survivability, not just "can it write once offline"),
   perform a realistic day's mix of operations: several bookings (existing
   and new patients), the one-tap status advances (arrived → in_room →
   completed) for each, at least one cancel and one no-show, a walk-in, an
   invoice with a partial payment, and a cash close at the end. Leave the
   tablet's screen locked/unlocked at points during the window the way
   staff actually would, rather than keeping the tab continuously
   foregrounded.
5. At the end of the 8 hours, confirm every operation performed is still
   visible exactly once, with correct data (patient names, amounts, status
   history) — check the audit log (سجل التدقيق) as the authoritative
   timeline, not just the day grid.
6. Turn Wi-Fi back on. Confirm the chip flips to "متصل" (online).
7. Record: did anything need a page reload to appear correct? Did the tab
   ever visibly freeze, crash, or reload itself unprompted during the 8
   hours? Was any operation from step 4 missing or duplicated at step 5?

**Result**: not yet run — this is a real-device, real-time drill outside
what an agent session can execute. Recording it here so it can actually be
run and its result filled in.

**Verdict**: ⏳ Pending manual run.

**بالعربي**: الشغل من غير نت لمدة ٨ ساعات لازم يتجرب فعليًا على تابلت حقيقي
بقطع شبكة الواي فاي فعلاً، مش في بيئة اختبار آلي — الخطوات مكتوبة فوق بالتفصيل
عشان يتم تنفيذها وتسجيل النتيجة.

---

## 8. Sync after disconnect: no duplication, no loss

Measured two ways: the e2e suite on the in-browser fake transport, and,
since #37, two real devices against the real API (`web/e2e-live`,
`pnpm --dir web test:live`).

### The real transport: `web/e2e-live` (test:live)

`web/e2e-live/sync.live.spec.ts` registers two devices of one freshly
provisioned clinic, each in its own browser context, and syncs them over
`HttpTransport` against the Laravel API and Postgres (`clintra_test`). It
covers, in order (`web/e2e-live/README.md`):

1. A booking on one device appears on the other once; a status change made
   on the second appears on the first.
2. A payment round trip, with each device's invoice numbers in its own
   series letter.
3. Offline work coming back once: one device offline books three patients
   and takes a payment; once it reconnects the other shows each booking
   once and the payment once.
4. The API stopped and restarted: the chip reads "السيرفر مش راد", a reload
   keeps the new booking, and both devices converge once the API is back.
5. The same slot booked offline on both: the first to reconnect keeps it;
   the other is asked to review, naming its lost booking, and receives the
   winner's.
6. The same visit changed offline on both: once both reconnect they show
   the same status.
7. Adding staff offline is refused and adds no one; online it reaches the
   server and the other device.

It runs locally only (it starts the API and provisions an organization,
which it removes afterwards); CI runs the fake-transport suite below.

**The earlier "converges correctly" held for the fake transport only.**
The first live run found three blockers no fake-transport test could see
(`docs/bug-hunt.md`): `HttpTransport` failed every request with "Illegal
invocation" (B-05), every create carried `base_rev: null` and the server
rejected the whole batch (B-07), and two quick changes to one visit
reviewed against themselves (B-09). All three were fixed in #37, with the
live run above passing afterwards.

### The fake transport: `web/e2e/hardening.spec.ts` (CI)

`"offline work is never lost locally, and a resend after reconnecting does
not duplicate the record"` drives the real sync engine (`sync/engine.ts`)
against `sync/fakeTransport.ts`, a second in-browser IndexedDB database
(`clintra-fake-server`). `context.setOffline()` flips the app's
connectivity chip but does not block that transport, so this proves the
engine's and the UI's side of the contract, not the network's:

1. **No local data loss while offline**: a booking made while the chip
   reads "local-only" lands in the local `visits` store (`mutate()` never
   waits on the network). The test diffs each row's content rather than
   counting rows: a booking can reuse a freed cancelled/no-show visit's own
   row.
2. **Convergence once reachable**: the visit's `sync_ops` row gets its
   `synced_at`, and the fake server holds that row exactly once.
3. **No duplication on a forced resend**: resetting that op's `synced_at`
   and syncing again still leaves one row on the fake server (`op_id`
   deduplication, `docs/schema.md`'s sync rules).

`sync/fakeTransport.test.ts` and `sync/engine.test.ts` cover the same
contracts in isolation, including a two-device slot race between two
`FakeTransport` instances.

**Result**: both pass: the fake-transport test in every e2e run, the live
run locally on #37's head and after.

**Verdict**: ✅ Pass. The real-transport half is a local run, not a CI
check.

**بالعربي**: البيانات ما بتتفقدش وقت انقطاع الشبكة، ومن غير تكرار. من #37
فيه اختبار بجهازين حقيقيين على الـ API الحقيقي (`test:live`)، وهو اللي لقى
ثلاث مشاكل في المزامنة الحقيقية واتصلحت. قبل كده، "بيتظبط صح" كانت متقاسة
على السيرفر الوهمي بس.

---

## 9. Simulated clinic day: 30 scenarios, zero errors

**Measurement**: **cannot be automated** — the specification is explicit
that this drill requires two humans (one on the tablet as the assistant,
one acting as patients over the phone, not face to face) and a real,
unannounced mid-drill network cut, repeated until it runs with zero moments
of confusion. That is a human usability and training measure, not a
correctness check a script can stand in for; a script would only prove the
30 written scenarios don't throw exceptions, not that a real assistant
under time pressure gets through them smoothly.

**The 30-scenario checklist** (grouped for readability; run in one
continuous sitting, on the deployed app, as a single simulated day):

*Booking (1–7)*
1. Book an existing patient by name into an empty slot.
2. Book a brand-new patient (name only, no phone — "من غير رقم").
3. Book a second family member sharing the exact same phone number as an
   existing patient.
4. Search for a patient by a misspelled/variant name (e.g. ى vs ي, or ة vs
   ه) and confirm the fold still finds them.
5. Attempt to book two different patients into the same slot at (almost)
   the same time — confirm the second gets "الميعاد ده اتحجز لسه من ثانية,"
   not a silent double-booking.
6. Book a patient with no upcoming appointment at all (a true first visit,
   no booking history to show).
7. Trigger the overbook flow once the day's slots are genuinely full.

*Modifications (8–13)*
8. Move a booked appointment to tomorrow.
9. Move a booked appointment to a day later in the week.
10. Cancel a visit with reason "المريض ألغى."
11. Cancel a visit with reason "العيادة ألغت."
12. Mark a visit no-show explicitly (not merged with cancelled).
13. Record a doctor delay (15/30/60 minutes) and confirm the rest of the
    day's display accounts for it.

*Attendance and the visit itself (14–18)*
14. Walk in a patient with no prior booking; confirm they're auto-marked
    arrived and slotted into the nearest opening.
15. Advance a patient booked → arrived → in_room → completed, one tap each.
16. Open the general visit form on an in_room visit, fill both fields, and
    confirm the muted "اتحفظ" indicator appears after each field's blur.
17. Complete a visit with the visit form left empty; confirm the muted
    "الزيارة اتقفلت من غير تسجيل" hint appears and nothing blocks
    completion.
18. Undo a one-tap status mark within the five-minute window, and confirm a
    second attempt after the window (or after another change) is refused.

*Money (19–23)*
19. Complete a visit and confirm its invoice is generated automatically,
    unpaid.
20. Record a partial payment; confirm the invoice flips to "partial" and
    the remaining balance is visibly flagged.
21. Record the remaining balance; confirm the invoice flips to "paid."
22. Attempt to void an invoice that already has a payment recorded; confirm
    it's refused with the reason shown, not silently allowed.
23. Print a receipt for a payment and confirm the print-header warning
    appears (not a fabricated default clinic header).

*Day-level operations (24–27)*
24. Switch a practitioner's schedule between slots mode and queue mode
    (owner/settings, the working-hours switch) mid-simulation. The switch
    takes effect from tomorrow: confirm today's grid, today's visits and
    today's mode are unchanged, the line under the switch says so, and
    tomorrow opens in the new mode with every visit already booked from
    tomorrow on converted (none lost or duplicated, none before tomorrow
    touched). Switch back before tomorrow and confirm nothing changes.
25. Add a patient to the queue directly (queue-mode day) and confirm their
    expected-wait estimate appears once at least two consultations have
    completed that day.
26. Print tomorrow's day sheet ("ورقة الغد") and confirm it lists names and
    numbers, not today's list.
27. Close the day's cash: enter a collected total that deliberately
    mismatches the expected total, and confirm the difference-reason field
    is required before the close is accepted.

*Resilience and audit (28–30)*
28. **Mid-drill, with no warning to the person on the tablet**, disconnect
    the network entirely. Continue performing 3–4 of the scenarios above
    while offline; confirm the connectivity chip reflects it and nothing
    visibly breaks. Reconnect later in the drill and confirm everything
    synced with no duplication (cross-check the audit log's entity/action
    filters).
29. Lock the device (idle timeout or manual), then unlock as a *different*
    staff member (owner vs assistant) and confirm the next few actions are
    attributed to the new person in the audit log, not the previous one.
30. Open the audit log at the end of the day and confirm every one of the
    above actions appears with a specific, human-readable verb (not a
    generic "عدّل") and the correct actor — this is the drill's own
    built-in cross-check that nothing above was silently lost or
    misattributed.

**Result**: not yet run.

**Verdict**: ⏳ Pending manual run. Per the specification, this drill is
mandatory before any real installation and must be repeated until it passes
without a single moment of confusion — a one-time clean pass is not
sufficient on its own if it took visible hesitation to get there.

**بالعربي**: يوم العيادة المصطنع بالثلاثين سيناريو المذكورين فوق لازم يتنفذ
بشخصين حقيقيين (واحد على التابلت وواحد بيمثل المرضى بالتليفون فعلاً)، مع قطع
نت مفاجئ في المنتصف، ويتكرر لحد ما يعدي من غير أي لحظة ارتباك — مش حاجة ممكن
تتقاس آليًا.

---

## Failing / pending criteria

| Criterion | Status | What would need to change |
|---|---|---|
| **3. App opens on today: ≤1s** | ❌ Fails as measured on this dev machine (0.75s–2.3s observed) | Re-measure on the actual target tablet hardware, idle, with a stopwatch — this dev sandbox's shared/variable CPU makes it an unreliable stand-in for the specification's own "measured with a stopwatch" methodology. If it's still over budget on real hardware, look at the boot critical path in `DayScreen.tsx`'s load effect (seed check → device registration → four sequential `Promise.all` reads) for anything that can be parallelized further or deferred past first paint. |
| **7. Offline: 8 hours, zero data loss** | ⏳ Not yet run | Needs a human to actually run the manual drill in section 7 above, on the target tablet, over a real 8-hour window. |
| **9. Simulated clinic day: 30 scenarios** | ⏳ Not yet run | Needs two humans to run the checklist in section 9 above, including the unannounced mid-drill network cut, repeated until zero confusion. |
| **8. Sync after disconnect** (informational, not failing) | ✅ Passes on the fake transport (CI) and the real API with two devices (`test:live`, local since #37) | Run `test:live` in CI once the workflow can start the API and a Postgres with the provisioning roles. |

Nothing above was fixed in this task, per the brief: these are recorded for
a separate decision on which to pursue.

## Phases 2 and 4: search, the day and the bundle (P11)

Measured on the same machine and Chromium (161.0.8219.4), nothing else running, with `SEARCH_BENCHMARK=1`
(e2e/patient-search-benchmark.spec.ts, desktop project, one worker, 15 cold samples each, medians). The baseline is
`main` at 26a7737: the same spec file copied into a checkout of it, built with `pnpm build:e2e` and run with
`BENCH_BASELINE=1`, which leaves out the attachments main has no table for.

| | main (26a7737) | phases 2 and 4 |
|---|---|---|
| Search, 5,000 patients | 242 ms | 236 ms |
| Search, 5,000 patients and 200 attachments | — | 238 ms |
| Search, 5,000 patients, 200 attachments and 20,000 visits (main: no attachments) | 245 ms | 242 ms |
| Opening the day, 5,000 patients | 173 ms | 199 ms |
| Opening the day, 5,000 patients and 200 attachments | — | 200 ms |

Search is timed from typing to the first result shown (the 120 ms debounce included). Opening the day is timed
inside the page: from the reload's navigation start to the first render of the day's row, read from
`performance.now()`, so neither the test driver nor its polling counts (an earlier run timed it from the driver and
under load, and read about 1 s for both).

Search holds its budget (under 0.5 s) and does not change. Opening the day is 26 ms (15 %) slower than main; it stays
far inside its 1 s budget, and the 200 attachments make no difference. The cost is the larger main script to parse
(below) and what the day screen loads at start (follow-ups, link answers, the morning summary's data on the doctor's
screen). This is a recorded deviation (local/build/DECISIONS.md, P11), not a fix: the next step, if it matters on the
clinic's tablet, is moving more of phases 2 and 4 out of the main script.

Bundle (`pnpm build`, minified, gzip in brackets):

| | main (26a7737) | phases 2 and 4 |
|---|---|---|
| Main script | 919.5 kB (269.6 kB) | 1,064.2 kB (316.7 kB) |
| Pages and panels in chunks of their own | Gallery 16.6 kB | Gallery, follow-ups 9.6 kB, weekly report 7.3 kB, form builder 10.6 kB, review panel 22.0 kB, specialty form 6.7 + 15.5 kB, attachments 10.7 kB |
| Styles | 87.4 kB (14.0 kB) | 94.3 kB (15.2 kB) |

The visit workspace and the patient profile sheet stay in the main script: they are imported statically by the sync
review and the profile itself, so a lazy import would not split them (Vite reports it ineffective).

A page still running an older release after a deploy can ask for a chunk that is gone: Vite fires
`vite:preloadError`, and src/domain/chunkReload.ts reloads the page once to pick up the new release (at most once a
minute, so a chunk that is truly missing cannot loop; without session storage it lets the error through).
