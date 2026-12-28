<?php

namespace App\Http\Controllers;

use App\Support\Attachments\AttachmentStore;
use App\Support\Attachments\FileType;
use App\Support\Identity\Identity;
use App\Support\Sync\SupportAccess;
use App\Support\Sync\SyncableTables;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * An attachment's bytes (docs/design-phase-2-4.md, P7; screen 29), behind
 * the device token (`membership`), the person's proof in an enforced clinic
 * and their own throttle:
 *
 * - PUT /api/attachments/{id}/file and /thumb take the raw body. The
 *   metadata row must be the caller's — visible through attachments' own
 *   policy and created by the acting member — and already synced. The file
 *   must be its row's size and sha256, and its type read from the bytes
 *   themselves must be the row's; the thumbnail a JPEG of at most 60 KB, of
 *   a stored file. The same bytes again are accepted (a retried upload);
 *   different bytes are refused. A file that would pass the clinic's quota
 *   is refused as `quota_exceeded`.
 * - GET of both answers the bytes as a download (`nosniff`,
 *   `private, no-store`, `Content-Disposition: attachment`) to whoever
 *   reads clinical text (an owner, a practitioner, `clinical.view`) or
 *   uploaded it. A support session is refused (403).
 *
 * A row the caller cannot see is answered as a route that does not exist
 * (404). Every read and write goes through AttachmentStore.
 */
class AttachmentFileController extends Controller
{
    public function __construct(private readonly AttachmentStore $store) {}

    public function putFile(Request $request, string $attachment): JsonResponse
    {
        $row = $this->ownRow($request, $attachment);
        if ($row instanceof JsonResponse) {
            return $row;
        }
        $bytes = $request->getContent();
        if (strlen($bytes) !== (int) $row->size_bytes || strlen($bytes) > SyncableTables::ATTACHMENT_MAX_BYTES) {
            return $this->refused('attachment_size', 'حجم الملف مش زي ما اتسجّل', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if (hash('sha256', $bytes) !== $row->sha256) {
            return $this->refused('attachment_hash', 'الملف اتغيّر في الطريق، جرّب تاني', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if (FileType::sniff($bytes) !== $row->mime) {
            return $this->refused('attachment_type', 'نوع الملف مش مسموح', Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
        }

        // The clinic's lock first: two uploads of one file (or two files near the quota) are decided one after the other.
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['attachments_quota:'.$row->org_id]);
        // One file per row: the same bytes again (a retried upload) are accepted as they are.
        $stored = $this->store->file($row->id);
        if ($stored !== null) {
            return $stored === $bytes ? response()->json(['stored' => true]) : $this->refused('attachment_exists', 'المرفق ده اترفع قبل كده', Response::HTTP_CONFLICT);
        }
        if ($this->store->usedBytes() + strlen($bytes) > (int) config('attachments.quota_bytes')) {
            return $this->refused('quota_exceeded', 'مساحة المرفقات بتاعة العيادة خلصت. كلّم فريق كلينترا', Response::HTTP_CONFLICT);
        }
        $this->store->putFile($row->id, $row->org_id, $bytes);

        return response()->json(['stored' => true], Response::HTTP_CREATED);
    }

    public function putThumb(Request $request, string $attachment): JsonResponse
    {
        $row = $this->ownRow($request, $attachment);
        if ($row instanceof JsonResponse) {
            return $row;
        }
        $bytes = $request->getContent();
        if ($bytes === '' || strlen($bytes) > SyncableTables::ATTACHMENT_THUMB_MAX_BYTES) {
            return $this->refused('attachment_size', 'حجم الصورة الصغيرة مش مسموح', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if (FileType::sniff($bytes) !== 'image/jpeg') {
            return $this->refused('attachment_type', 'نوع الملف مش مسموح', Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
        }
        if ($this->store->file($row->id) === null) {
            return $this->refused('attachment_missing', 'الملف نفسه لسه ماترفعش', Response::HTTP_CONFLICT);
        }
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['attachments_quota:'.$row->org_id]);
        $stored = $this->store->thumb($row->id);
        if ($stored !== null && $stored !== $bytes) {
            return $this->refused('attachment_exists', 'المرفق ده اترفع قبل كده', Response::HTTP_CONFLICT);
        }
        $this->store->putThumb($row->id, $bytes);

        return response()->json(['stored' => true]);
    }

    public function getFile(Request $request, string $attachment): Response
    {
        return $this->download($request, $attachment, false);
    }

    public function getThumb(Request $request, string $attachment): Response
    {
        return $this->download($request, $attachment, true);
    }

    private function download(Request $request, string $attachment, bool $thumb): Response
    {
        if ($this->isSupport($request)) {
            return $this->refused('support_no_files', 'جلسة الدعم مابتشوفش المرفقات', Response::HTTP_FORBIDDEN);
        }
        $row = Str::isUuid($attachment) ? DB::table('attachments')->where('id', strtolower($attachment))->first() : null;
        if ($row === null) {
            return $this->notFound();
        }
        $actor = $this->actor($request);
        if (! $this->readsClinical($request, $actor) && strtolower((string) $row->created_by) !== strtolower($actor['membership_id'])) {
            return $this->refused('permission_denied', 'مش مسموح لك تفتح المرفقات', Response::HTTP_FORBIDDEN);
        }
        $bytes = $thumb ? $this->store->thumb($row->id) : $this->store->file($row->id);
        if ($bytes === null) {
            return $this->notFound();
        }

        return response($bytes, Response::HTTP_OK, [
            'Content-Type' => $thumb ? 'image/jpeg' : $row->mime,
            'Content-Length' => (string) strlen($bytes),
            'Content-Disposition' => 'attachment; filename="'.$row->id.($thumb ? '-thumb' : '').'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** The metadata row the caller uploaded, synced already; else the refusal to answer with. */
    private function ownRow(Request $request, string $attachment): object
    {
        if ($this->isSupport($request)) {
            return $this->refused('support_read_only', 'جلسة الدعم للقراءة بس', Response::HTTP_FORBIDDEN);
        }
        $row = Str::isUuid($attachment) ? DB::table('attachments')->where('id', strtolower($attachment))->first() : null;
        // In an enforced clinic the proven person must be who added it. Unenforced, a device of the clinic sends the
        // bytes whoever was signed in by PIN when the row was written (the token is the owner's, as for every write).
        if ($row === null || (Identity::enforced($request)
            && strtolower((string) $row->created_by) !== strtolower($this->actor($request)['membership_id']))) {
            return $this->notFound();
        }
        if ($row->removed_at !== null) {
            return $this->refused('attachment_removed', 'المرفق ده اتشال', Response::HTTP_CONFLICT);
        }

        return $row;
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

    /**
     * The device's reading rule (web/src/auth/permissions.ts over
     * domain/clinicalAccess.ts): in an enforced clinic an owner or a holder of
     * clinical.view; otherwise an owner, a practitioner or a member linked to
     * one.
     */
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
