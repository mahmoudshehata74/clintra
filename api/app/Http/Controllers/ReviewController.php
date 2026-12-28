<?php

namespace App\Http\Controllers;

use App\Support\Identity\Identity;
use App\Support\Reviews\ReviewInputSource;
use App\Support\Sync\SupportAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * The visit review (AI.md; screens 23 and 30), online only, behind the
 * device token (`membership`), the person's proof in an enforced clinic and
 * its own throttle. Nothing clinical is ever taken from a request: the
 * server builds a review's input from its own rows (ReviewInputSource).
 *
 * - GET /api/reviews/settings: the clinic's mode (off under the kill
 *   switch), whether the feature can answer at all, and the month's
 *   remaining count with the day it starts again.
 * - POST /api/visits/{visit}/reviews {id, requested_by}: a review of an open
 *   visit by its own practitioner, the patient's consent recorded as yes,
 *   the clinic's mode not off, the month's cap and 5 per visit not reached,
 *   complaint and first impression written. 202 with the review, or a
 *   named refusal. The same id again is the same review (a double tap).
 * - GET /api/reviews/{id}, GET /api/visits/{visit}/reviews: to whoever reads
 *   clinical text. A review that never finished within 2 minutes is
 *   answered as expired; `changed` says the visit's input is no longer what
 *   was reviewed; a silent review's result is held until the visit is
 *   completed.
 * - POST /api/reviews/{id}/cancel: the visit's practitioner, while it runs.
 * - POST /api/reviews/{id}/marks {id, item, mark, marked_by}: the visit's
 *   practitioner, on a finished review; append-only, the same id again is
 *   the same mark.
 *
 * A support session is refused (403). A visit or review the caller cannot
 * see is answered as a route that does not exist (404).
 */
class ReviewController extends Controller
{
    public function __construct(private readonly ReviewInputSource $source) {}

    public function settings(Request $request): JsonResponse
    {
        $settings = $this->clinicSettings();
        [$used, $resetsOn] = $this->month();

        return response()->json([
            'mode' => $settings['mode'],
            'available' => $this->unavailable() === null,
            'remaining' => max(0, $settings['monthly_cap'] - $used),
            'resets_on' => $resetsOn,
        ]);
    }

    public function store(Request $request, string $visit): JsonResponse
    {
        if ($this->isSupport($request)) {
            return $this->refused('support_read_only', 'جلسة الدعم للقراءة بس', Response::HTTP_FORBIDDEN);
        }
        $row = Str::isUuid($visit) ? DB::table('visits')->where('id', strtolower($visit))->first() : null;
        if ($row === null) {
            return $this->notFound();
        }
        $id = $request->input('id');
        $requestedBy = $request->input('requested_by');
        if (! is_string($id) || ! Str::isUuid($id) || ! is_string($requestedBy) || ! Str::isUuid($requestedBy)) {
            return $this->refused('invalid_payload', 'الطلب ناقص', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $id = strtolower($id);
        $actor = $this->claimedActor($request, strtolower($requestedBy));
        if ($actor === null || ! $this->isVisitPractitioner($request, $actor, $row)) {
            return $this->refused('permission_denied', 'المراجعة لدكتور الزيارة بس', Response::HTTP_FORBIDDEN);
        }

        // One decision at a time per clinic: the month's count and the visit's 5 are read and written together.
        return DB::transaction(function () use ($id, $row, $actor) {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['visit_reviews:'.$row->org_id]);
            $existing = DB::table('visit_reviews')->where('id', $id)->first();
            if ($existing !== null) {
                // A double tap: the same review, never a second one.
                return $existing->visit_id === $row->id && $existing->requested_by === $actor['membership_id']
                    ? response()->json(['review' => $this->view($existing, $row)], Response::HTTP_ACCEPTED)
                    : $this->refused('review_id_taken', 'جرّب تاني', Response::HTTP_CONFLICT);
            }
            $refusal = $this->refusal($row);
            if ($refusal !== null) {
                return $refusal;
            }
            $input = $this->source->input($row);
            if (($input['complaint'] ?? '') === '' || ($input['doctor_impression'] ?? '') === '') {
                return $this->refused('not_ready', 'اكتب الشكوى وتشخيصك المبدئي الأول.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $settings = $this->clinicSettings();
            try {
                DB::table('visit_reviews')->insert([
                'id' => $id, 'org_id' => $row->org_id, 'location_id' => $row->location_id, 'visit_id' => $row->id,
                'patient_id' => $row->patient_id, 'practitioner_id' => $row->practitioner_id,
                'requested_by' => $actor['membership_id'], 'mode' => $settings['mode'], 'status' => 'queued',
                'input' => json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'input_hash' => ReviewInputSource::hash($input),
                'provider' => (string) config('reviews.provider'),
                'prompt_version' => (string) config('reviews.prompt_version'),
                ]);
            } catch (QueryException $e) {
                // Never with the bound values: they hold the scrubbed clinical input.
                throw new \RuntimeException('The review could not be stored (SQLSTATE '.$e->getCode().').');
            }

            return response()->json(['review' => $this->view(DB::table('visit_reviews')->where('id', $id)->first(), $row)], Response::HTTP_ACCEPTED);
        });
    }

    public function show(Request $request, string $review): JsonResponse
    {
        [$row, $visit] = $this->readable($request, $review);
        if ($row instanceof JsonResponse) {
            return $row;
        }

        return response()->json(['review' => $this->view($row, $visit)]);
    }

    public function index(Request $request, string $visit): JsonResponse
    {
        if ($this->isSupport($request)) {
            return $this->refused('support_no_reviews', 'جلسة الدعم مابتشوفش المراجعات', Response::HTTP_FORBIDDEN);
        }
        $row = Str::isUuid($visit) ? DB::table('visits')->where('id', strtolower($visit))->first() : null;
        if ($row === null) {
            return $this->notFound();
        }
        if (! $this->readsClinical($request, $this->actor($request))) {
            return $this->refused('permission_denied', 'مش مسموح لك تشوف المراجعات', Response::HTTP_FORBIDDEN);
        }
        $reviews = DB::table('visit_reviews')->where('visit_id', $row->id)->orderByDesc('created_at')->orderByDesc('id')->get();

        return response()->json(['reviews' => $reviews->map(fn (object $review) => $this->view($review, $row))->all()]);
    }

    public function cancel(Request $request, string $review): JsonResponse
    {
        [$row, $visit] = $this->practitionerReview($request, $review, $request->input('by'));
        if ($row instanceof JsonResponse) {
            return $row;
        }
        DB::table('visit_reviews')->where('id', $row->id)->whereIn('status', ['queued', 'running'])
            ->update(['status' => 'cancelled', 'input' => null, 'finished_at' => now()->toIso8601String()]);

        return response()->json(['review' => $this->view(DB::table('visit_reviews')->where('id', $row->id)->first(), $visit)]);
    }

    public function mark(Request $request, string $review): JsonResponse
    {
        [$row, $visit, $actor] = $this->practitionerReview($request, $review, $request->input('marked_by'));
        if ($row instanceof JsonResponse) {
            return $row;
        }
        $id = $request->input('id');
        $item = $request->input('item');
        $mark = $request->input('mark');
        if ($row->status !== 'done') {
            return $this->refused('review_not_done', 'المراجعة لسه ماخلصتش', Response::HTTP_CONFLICT);
        }
        $suggestions = $row->result === null ? [] : (json_decode($row->result, true)['suggestions'] ?? []);
        $valid = is_string($id) && Str::isUuid($id) && in_array($mark, ['added', 'dismissed', 'useful', 'neutral', 'wrong'], true)
            && (in_array($mark, ['added', 'dismissed'], true)
                ? is_int($item) && $item >= 0 && $item < count($suggestions)
                : $item === null);
        if (! $valid) {
            return $this->refused('invalid_payload', 'الطلب ناقص', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $existing = DB::table('visit_review_marks')->where('id', strtolower($id))->first();
        if ($existing !== null) {
            return $existing->review_id === $row->id && $existing->mark === $mark && $existing->item === $item
                ? response()->json(['review' => $this->view($row, $visit)])
                : $this->refused('mark_id_taken', 'جرّب تاني', Response::HTTP_CONFLICT);
        }
        DB::table('visit_review_marks')->insert([
            'id' => strtolower($id), 'org_id' => $row->org_id, 'review_id' => $row->id, 'item' => $item, 'mark' => $mark,
            'marked_by' => $actor['membership_id'],
        ]);

        return response()->json(['review' => $this->view($row, $visit)], Response::HTTP_CREATED);
    }

    /** A review's answer to the device: never its input. */
    private function view(object $review, object $visit): array
    {
        $review = $this->expiredIfStale($review);
        $result = $review->result === null ? null : json_decode($review->result, true);
        $held = $review->mode === 'silent' && $visit->status !== 'completed';
        $marks = DB::table('visit_review_marks')->where('review_id', $review->id)->orderBy('marked_at')->orderBy('id')
            ->get(['id', 'item', 'mark', 'marked_by', 'marked_at'])
            ->map(fn (object $mark) => ['id' => $mark->id, 'item' => $mark->item, 'mark' => $mark->mark,
                'marked_by' => $mark->marked_by, 'marked_at' => Carbon::parse($mark->marked_at)->toIso8601ZuluString()])->all();

        return [
            'id' => $review->id,
            'visit_id' => $review->visit_id,
            'mode' => $review->mode,
            'status' => $review->status,
            'failure' => $review->failure,
            'result' => $held ? null : $result,
            'held_until_completed' => $held && $review->status === 'done',
            'changed' => $review->status === 'done' && $visit->status !== 'completed'
                && ReviewInputSource::hash($this->source->input($visit)) !== $review->input_hash,
            'created_at' => Carbon::parse($review->created_at)->toIso8601ZuluString(),
            'finished_at' => $review->finished_at === null ? null : Carbon::parse($review->finished_at)->toIso8601ZuluString(),
            'marks' => $marks,
        ];
    }

    /** A queued or running review older than 2 minutes is expired here too, so a stopped worker never leaves one spinning. */
    private function expiredIfStale(object $review): object
    {
        if (in_array($review->status, ['queued', 'running'], true)
            && Carbon::parse($review->created_at)->lt(now()->subSeconds((int) config('reviews.expire_after_seconds')))) {
            DB::table('visit_reviews')->where('id', $review->id)->whereIn('status', ['queued', 'running'])
                ->update(['status' => 'expired', 'input' => null, 'finished_at' => now()->toIso8601String()]);

            return DB::table('visit_reviews')->where('id', $review->id)->first();
        }

        return $review;
    }

    /** What stops a new review of this visit, in the order the device shows them; null when nothing does. */
    private function refusal(object $visit): ?JsonResponse
    {
        if ($this->clinicSettings()['mode'] === 'off') {
            return $this->refused('review_off', 'المراجعة مقفولة للعيادة', Response::HTTP_CONFLICT);
        }
        if ($this->unavailable() !== null) {
            return $this->refused('review_unavailable', 'المساعد مش متاح دلوقتي. كمّل الكشف عادي.', Response::HTTP_SERVICE_UNAVAILABLE);
        }
        if (in_array($visit->status, ['completed', 'cancelled', 'no_show', 'rescheduled'], true)) {
            return $this->refused('visit_closed', 'الزيارة اتقفلت', Response::HTTP_CONFLICT);
        }
        $consent = DB::table('patient_clinical_profiles')->where('patient_id', $visit->patient_id)->value('review_consent');
        if ($consent !== 'yes') {
            return $consent === 'no'
                ? $this->refused('consent_refused', 'المريض مش موافق على المراجعة.', Response::HTTP_CONFLICT)
                : $this->refused('no_consent', 'سجّل موافقة المريض الأول', Response::HTTP_CONFLICT);
        }
        if (DB::table('visit_reviews')->where('visit_id', $visit->id)->whereIn('status', ['queued', 'running'])
            ->where('created_at', '>=', now()->subSeconds((int) config('reviews.expire_after_seconds'))->toIso8601String())->exists()) {
            return $this->refused('review_running', 'فيه مراجعة شغالة للزيارة دي', Response::HTTP_CONFLICT);
        }
        [$used, $resetsOn] = $this->month();
        if ($used >= $this->clinicSettings()['monthly_cap']) {
            return response()->json(['error' => 'cap_reached', 'message' => 'مراجعات الشهر خلصت.', 'resets_on' => $resetsOn], Response::HTTP_CONFLICT);
        }
        if (DB::table('visit_reviews')->where('visit_id', $visit->id)->count() >= (int) config('reviews.per_visit_cap')) {
            return $this->refused('visit_cap_reached', 'خلصت مراجعات الزيارة دي', Response::HTTP_CONFLICT);
        }

        return null;
    }

    /** Why the feature cannot answer, as far as the API knows (the key is the worker's alone); null when it can. */
    private function unavailable(): ?string
    {
        if (! config('reviews.enabled')) {
            return 'disabled';
        }

        return match (config('reviews.provider')) {
            // The deterministic provider never answers a real clinic.
            'fake' => app()->environment('local', 'testing') ? null : 'no_provider',
            'anthropic' => is_string(config('reviews.model')) && config('reviews.model') !== '' ? null : 'no_model',
            default => 'no_provider',
        };
    }

    /** @return array{mode: string, monthly_cap: int} the kill switch reads as off */
    private function clinicSettings(): array
    {
        $row = DB::table('clinic_review_settings')->first(['mode', 'monthly_cap']);

        return [
            'mode' => config('reviews.enabled') ? ($row->mode ?? 'off') : 'off',
            'monthly_cap' => (int) ($row->monthly_cap ?? config('reviews.default_monthly_cap')),
        ];
    }

    /** @return array{0: int, 1: string} this Cairo month's reviews of the clinic, and the day the count starts again */
    private function month(): array
    {
        $start = now('Africa/Cairo')->startOfMonth();

        return [DB::table('visit_reviews')->where('created_at', '>=', $start->copy()->utc()->toIso8601String())->count(), $start->copy()->addMonth()->toDateString()];
    }

    /** @return array{0: object|JsonResponse, 1: ?object} */
    private function readable(Request $request, string $review): array
    {
        if ($this->isSupport($request)) {
            return [$this->refused('support_no_reviews', 'جلسة الدعم مابتشوفش المراجعات', Response::HTTP_FORBIDDEN), null];
        }
        $row = Str::isUuid($review) ? DB::table('visit_reviews')->where('id', strtolower($review))->first() : null;
        if ($row === null) {
            return [$this->notFound(), null];
        }
        // A review is seen with its visit: a member whose scope hides the visit finds neither.
        $visit = DB::table('visits')->where('id', $row->visit_id)->first();
        if ($visit === null) {
            return [$this->notFound(), null];
        }
        if (! $this->readsClinical($request, $this->actor($request))) {
            return [$this->refused('permission_denied', 'مش مسموح لك تشوف المراجعات', Response::HTTP_FORBIDDEN), null];
        }

        return [$row, $visit];
    }

    /** @return array{0: object|JsonResponse, 1: ?object, 2: ?array} a review of the acting practitioner's own visit, and the actor */
    private function practitionerReview(Request $request, string $review, mixed $claim): array
    {
        if ($this->isSupport($request)) {
            return [$this->refused('support_read_only', 'جلسة الدعم للقراءة بس', Response::HTTP_FORBIDDEN), null, null];
        }
        $row = Str::isUuid($review) ? DB::table('visit_reviews')->where('id', strtolower($review))->first() : null;
        if ($row === null) {
            return [$this->notFound(), null, null];
        }
        $visit = DB::table('visits')->where('id', $row->visit_id)->first();
        if ($visit === null) {
            return [$this->notFound(), null, null];
        }
        $actor = is_string($claim) && Str::isUuid($claim) ? $this->claimedActor($request, strtolower($claim)) : null;
        if ($actor === null || ! $this->isVisitPractitioner($request, $actor, $visit)) {
            return [$this->refused('permission_denied', 'المراجعة لدكتور الزيارة بس', Response::HTTP_FORBIDDEN), null, null];
        }

        return [$row, $visit, $actor];
    }

    /**
     * The member a request names as acting: in an enforced clinic it must be
     * the proven person; otherwise an active member of the clinic (the device
     * token is the owner's, whoever signed in by PIN).
     *
     * @return array{membership_id: string, role: string, permissions: list<string>}|null
     */
    private function claimedActor(Request $request, string $claim): ?array
    {
        if (Identity::enforced($request)) {
            $actor = $this->actor($request);

            return $actor['membership_id'] === $claim ? $actor : null;
        }
        if (! DB::table('memberships')->where('id', $claim)->where('is_active', true)->exists()) {
            return null;
        }

        return Identity::person($claim) ?? ['membership_id' => $claim, 'role' => '', 'permissions' => []];
    }

    /** The visit's own practitioner, who also reads clinical text. */
    private function isVisitPractitioner(Request $request, array $actor, object $visit): bool
    {
        $practitioner = DB::table('memberships')->where('id', $actor['membership_id'])->value('practitioner_id');

        return $practitioner !== null && $practitioner === $visit->practitioner_id && $this->readsClinical($request, $actor);
    }

    /**
     * The acting member: the proven person in an enforced clinic, else the
     * token's membership.
     *
     * @return array{membership_id: string, role: string, permissions: list<string>}
     */
    private function actor(Request $request): array
    {
        $person = $request->attributes->get('person');
        if (is_array($person)) {
            return $person;
        }
        $membershipId = (string) DB::selectOne('SELECT current_membership() AS id')->id;

        return Identity::person($membershipId) ?? ['membership_id' => $membershipId, 'role' => '', 'permissions' => []];
    }

    /** The device's reading rule (AttachmentFileController::readsClinical, web/src/auth/permissions.ts). */
    private function readsClinical(Request $request, array $actor): bool
    {
        if (Identity::enforced($request)) {
            return $actor['role'] === 'owner' || in_array('clinical.view', $actor['permissions'], true);
        }

        return in_array($actor['role'], ['owner', 'practitioner'], true)
            || DB::table('memberships')->where('id', $actor['membership_id'])->whereNotNull('practitioner_id')->exists();
    }

    private function isSupport(Request $request): bool
    {
        return SupportAccess::filters($request->attributes->get('device_id'))['support'];
    }

    private function refused(string $error, string $message, int $status): JsonResponse
    {
        return response()->json(['error' => $error, 'message' => $message], $status);
    }

    /** The exact body of a route that does not exist (bootstrap/app.php). */
    private function notFound(): JsonResponse
    {
        return response()->json(['error' => 'not_found', 'message' => 'لم يتم العثور على المورد'], Response::HTTP_NOT_FOUND);
    }
}
