<?php

namespace App\Http\Controllers\Admin;

use App\Admin\AdminAudit;
use App\Models\VerificationSubmission;
use App\Services\Media\PrivateMedia;
use App\Services\Verification\VerificationService;
use App\Support\VerificationStatus;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * Verifications (3-17, admin): the queue of user identity and business
 * (3-03) documents, the document itself, approve and reject. Uses
 * VerificationService, the same as the app's /api/admin routes.
 *
 * The document is read from the private disk and served only by this
 * controller, behind the admin sign-in and the verifications permission,
 * through a URL signed for a few minutes (admin.documents.url_ttl_minutes).
 * Every time it is served an audit row is written.
 */
class VerificationController extends AdminController
{
    public const TYPES = ['user_identity', 'business_listing'];

    /** Shown in the page with <img>. PDFs open in their own tab; anything else downloads. */
    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    public function __construct(
        private readonly VerificationService $verifications,
        private readonly PrivateMedia $media,
        private readonly AdminAudit $audit,
    ) {}

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'status' => ['nullable', 'string', Rule::in(VerificationStatus::all())],
            'type' => ['nullable', 'string', Rule::in(self::TYPES)],
        ]);
        $status = $filters['status'] ?? VerificationStatus::PENDING;

        $rows = VerificationSubmission::query()
            ->with(['user:id,username,email,phone', 'businessListing:id,name,slug,owner_user_id'])
            ->where('status', $status)
            ->when($filters['type'] ?? null, fn ($q, $type) => $q->where('type', $type))
            ->when($status === VerificationStatus::PENDING, fn ($q) => $q->orderBy('id'), fn ($q) => $q->orderByDesc('id'))
            ->simplePaginate(50)
            ->withQueryString();

        return view('admin.verifications.index', [
            'rows' => $rows,
            'filters' => ['status' => $status, 'type' => $filters['type'] ?? null],
            'statuses' => VerificationStatus::all(),
        ]);
    }

    public function show(VerificationSubmission $verificationSubmission): View
    {
        $verificationSubmission->load(['user', 'businessListing.owner', 'reviewer:id,username,email']);
        $path = (string) $verificationSubmission->document_path;
        $contentType = $path !== '' ? PrivateMedia::contentType($path) : null;

        return view('admin.verifications.show', [
            'submission' => $verificationSubmission,
            'documentUrl' => $this->documentUrl($verificationSubmission),
            'contentType' => $contentType,
            'isImage' => in_array($contentType, self::IMAGE_TYPES, true),
            'isPdf' => $contentType === 'application/pdf',
            'ttlMinutes' => $this->ttlMinutes(),
        ]);
    }

    public function document(Request $request, VerificationSubmission $verificationSubmission): BinaryFileResponse
    {
        $path = (string) $verificationSubmission->document_path;
        abort_unless(PrivateMedia::isVerificationPath($path), 404);

        $file = $this->media->resolve($path);
        abort_if($file === null, 404);

        $contentType = PrivateMedia::contentType($path);
        $inline = in_array($contentType, self::IMAGE_TYPES, true) || $contentType === 'application/pdf';

        $this->audit->record('verifications.document_viewed', $verificationSubmission, null, [
            'type' => $verificationSubmission->type,
            'content_type' => $contentType,
        ]);

        $response = new BinaryFileResponse($file, 200, [
            'Content-Type' => $contentType,
            'X-Content-Type-Options' => 'nosniff',
        ], false, null, false, true);
        $name = 'verification-'.$verificationSubmission->id.'.'.strtolower(pathinfo($path, PATHINFO_EXTENSION) ?: 'bin');
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(
            $inline ? ResponseHeaderBag::DISPOSITION_INLINE : ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            $name,
        ));

        // AdminBoundary adds no-store, the no-script policy and no framing.
        return $response;
    }

    public function approve(Request $request, VerificationSubmission $verificationSubmission): RedirectResponse
    {
        $admin = $this->actingUser($request);

        DB::transaction(function () use ($verificationSubmission, $admin) {
            $locked = $this->lockPending($verificationSubmission);
            $this->verifications->approve($locked, $admin);
            $this->audit->record('verifications.approved', $locked, ['status' => VerificationStatus::PENDING], [
                'status' => VerificationStatus::VERIFIED,
                'type' => $locked->type,
                'user_id' => $locked->user_id,
                'business_listing_id' => $locked->business_listing_id,
            ]);
        });

        return back()->with('admin_notice', 'Verification approved.');
    }

    public function reject(Request $request, VerificationSubmission $verificationSubmission): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        $admin = $this->actingUser($request);

        DB::transaction(function () use ($verificationSubmission, $admin, $data) {
            $locked = $this->lockPending($verificationSubmission);
            $this->verifications->reject($locked, $admin, $data['reason']);
            $this->audit->record('verifications.rejected', $locked, ['status' => VerificationStatus::PENDING], [
                'status' => VerificationStatus::REJECTED,
                'type' => $locked->type,
                'reason' => $data['reason'],
            ]);
        });

        return back()->with('admin_notice', 'Verification rejected. The person can upload a new document.');
    }

    /** A relative URL (signature over path and query), valid for a few minutes. */
    private function documentUrl(VerificationSubmission $submission): ?string
    {
        if (! PrivateMedia::isVerificationPath((string) $submission->document_path)) {
            return null;
        }

        return URL::temporarySignedRoute(
            'admin.verifications.document',
            now()->addMinutes($this->ttlMinutes()),
            ['verificationSubmission' => $submission->id],
            false,
        );
    }

    private function ttlMinutes(): int
    {
        return max(1, (int) config('admin.documents.url_ttl_minutes', 5));
    }

    private function lockPending(VerificationSubmission $submission): VerificationSubmission
    {
        $locked = VerificationSubmission::query()->whereKey($submission->id)->lockForUpdate()->firstOrFail();
        if ($locked->status !== VerificationStatus::PENDING) {
            throw ValidationException::withMessages(['submission' => ['This request was already decided ('.$locked->status.').']]);
        }

        return $locked;
    }
}
