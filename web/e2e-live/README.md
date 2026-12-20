# Live two-device sync run

`pnpm --dir web test:live` drives two registered devices of one clinic,
each in its own browser context, against the real API and Postgres — the
path the ordinary e2e suite never takes (it runs on the in-browser
`FakeTransport`). Local only: CI does not run it.

## What it checks

`sync.live.spec.ts`, in order, on one freshly provisioned organization:

1. The first device sets up the clinic in settings (today a working day,
   one service); a booking on A appears on B once; a status set on B
   appears on A.
2. A payment taken on B reaches A; B's invoice numbers carry B's own series
   letter.
3. Once A's first pull has landed, A goes offline, books three patients and takes a payment, comes back:
   B shows each booking once and the payment once.
   A separate backlog of 230 patient creates crosses the 200-op push limit,
   reaches the real API in two requests, and appears on B after pull.
4. Once A's first pull has landed (pull cursor written, schedules on the
   device — `firstPullLanded`), the API is stopped: A's chip reads "السيرفر مش راد", a reload keeps A's
   new booking; the API is started again and both devices converge.
5. Both devices go offline and book the same slot: the first to reconnect
   keeps it; the other is asked to review, naming its lost booking and
   time, and receives the winner's booking.
6. Both offline change the same visit (A marks it arrived, B cancels it):
   once both reconnect, both show the same status.
7. Adding a staff member offline is refused with "إضافة موظف محتاجة اتصال
   بالإنترنت" and adds no one.
8. Adding a staff member online creates them on the server, and the other
   device receives them.
9. With that staff member signed in on A (an assistant) and the owner on B:
   A books, completes and is paid for a visit; B's audit log lists the
   booking, the completion and the payment once each, under the
   assistant's name, and B's invoice reads "إنشاء {time} · {the
   assistant}". A booking A makes offline reaches B's audit log once A is
   back (docs/audit-sync.md).
10. With the assistant signed in on A: a booking A makes reads "سجّله
    {the assistant}" on B, and still on A after its own pull — not the
    owner the device token belongs to (api/docs/rls.md's "Actor
    attribution").
11. The owner on A makes tomorrow a working day and switches the doctor to
    queue: B receives both schedule rows still in slots today and in queue
    from tomorrow (`next_mode_from`), B's grid today is unchanged, and B's
    working hours show the switch on queue and tomorrow's weekday in queue
    (docs/bug-hunt.md's A-03).
12. An invoice's first line repriced on A: B shows the new total.
13. B, offline, edits an invoice's items after A recorded a payment on it:
    once B reconnects it is asked to review ("الفاتورة دي اتدفع فيها،
    مينفعش تتعدّل"), and A never gets B's edit.
14. A archives a patient whose one visit is cancelled: B's patients screen
    stops finding them, and shows them marked "مؤرشف" with "إظهار
    المؤرشفين" on (docs/schema.md's v25 additions).
15. Today goes to queue mode through a schedule write A pushes
    (`queueToday`: the settings switch only takes effect tomorrow), A
    adds three walk-ins and moves the second up: B shows A's order.
16. Both offline reorder the same queue (A moves a visit up, B moves it
    down); A reconnects first. B's reorder is refused whole: B is asked to
    review once ("ترتيب الدور — …", only "تمام") and shows A's order.
17. A sends the first of the queue to the end: the server applies the
    move whole (one group), and B shows A's order.
18. Both offline send a different visit to the end; A reconnects first.
    B's move is refused whole: B is asked to review once ("ترتيب الدور —
    …") and shows A's order.
19. A switches the doctor back to slots, books two visits tomorrow out of
    time order (straight into its store, one create op each —
    `bookDirect`), then switches to queue: the switch renumbers them by
    time and is applied whole, and B gets them in that order.
20. Both offline switch the doctor to slots; A reconnects first. B's switch
    is refused whole: B is asked to review once ("نظام الحجز …") and shows
    A's day.
21. A closes today in settings ("إجازات ومواعيد استثنائية") with a reason
    ("سبب الإجازة"), confirming over today's queue: B receives the closure
    and shows its reason on the closed day's line, keeps the queue flagged
    "خارج مواعيد العمل" (still arrived) and offers no walk-in; A removes
    the closure and B can add to the queue again (docs/schema.md's v26 and
    v27 additions).
22. A closes the day with an opening float: B shows the same opening and
    the same expected cash. Last, since a closed day refuses later edits.

Every wait nudges the sync engine (as returning to the tab does) and polls;
nothing sleeps.

## Running it

Prerequisites: the API's "Fresh local setup" (`api/README.md`) done, with
`clintra_test` migrated:

```
cd api
DB_DATABASE=clintra_test php artisan migrate --database=pgsql_owner
```

Then, from the repository root:

```
pnpm --dir web test:live
```

The run:

- starts the API itself (PHP's built-in server on the Laravel app, what
  `php artisan serve` runs) on `127.0.0.1:8000` with
  `DB_DATABASE=clintra_test` — never the dev database — and stops and
  restarts it for scenario 4. If anything already answers on port 8000 it
  refuses to start: stop that server first.
- starts `pnpm dev` on port 5173 (or reuses one already running); Vite's
  `/api` proxy reaches the API.
- provisions a new organization through `php artisan clintra:provision`,
  answering its prompts on stdin, and mints a fresh activation code per
  device with `clintra:mint-activation-code`. Each run therefore works on
  its own clinic and never shares slots with an earlier run.
  The clinic starts enforced, as every new one does: the first device
  creates the owner's account ("إنشاء حسابك", `createOwnerAccount`) and
  every later device signs in with it (`accountSignIn`); staff get an
  account from the owner's settings (`giveStaffAccount`). The identity and
  visit-vitals specs provision with `--legacy` (`provisionOrg({ legacy: true })`)
  so clinics from before enforcement stay covered.
- removes that organization, with every row hanging off it, when it ends,
  and first any "Live Clinic …" an interrupted run left
  (`removeLiveOrgs.php`, through the local-only `clintra_fixtures` role,
  refusing any database but `clintra_test`). Left behind, the payments two
  device series take at one location would trip the Pest suite's migration
  rollback check. By hand, from `api/`:
  `DB_DATABASE=clintra_test php ../web/e2e-live/removeLiveOrgs.php`.

The provisioned names are Latin ("Live Clinic 1234", "Live Owner") on
purpose: on Windows, the console layer reads piped answers in the OEM code
page, which has no Arabic, so an Arabic answer would be stored garbled.
The answers are written one at a time, each only after its prompt shows,
because the hidden PIN prompt (`--legacy` only) reads straight from the inherited stdin.

Browser captures use a fresh timestamped subfolder of each ignored shot folder
for every invocation, including `web/e2e/admin-shots/<run>/` for suspension
captures. The timestamp uses Cairo time and a unique suffix separates runs
started in the same second. The run prints its screenshot and failure-artifact
folder paths when it ends; earlier captures are preserved.
