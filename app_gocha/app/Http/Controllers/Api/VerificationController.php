<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BusinessListing;
use App\Models\VerificationSubmission;
use App\Rules\SniffedUpload;
use App\Services\Media\PrivateMedia;
use App\Services\Verification\VerificationService;
use App\Support\VerificationStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VerificationController extends Controller
{
    public function __construct(
        private readonly VerificationService $verifications,
        private readonly PrivateMedia $media,
    ) {}

    public function mine(Request $request): JsonResponse
    {
        $submissions = VerificationSubmission::query()
            ->where(function ($query) use ($request) {
                $query->where('user_id', $request->user()->id)
                    ->orWhereHas('businessListing', function ($listingQuery) use ($request) {
                        $listingQuery->where('owner_user_id', $request->user()->id);
                    });
            })
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (VerificationSubmission $submission) => $submission->toPayload())
            ->values();

        return response()->json(['submissions' => $submissions]);
    }

    public function submitUserIdentity(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'document' => SniffedUpload::image(5120),
        ]);

        $path = $validated['document']->store('verification/user', $this->media->diskName());
        $submission = $this->verifications->submitUserIdentity($request->user(), $path);

        return response()->json([
            'submission' => $submission->toPayload(),
            'message' => 'Identity document submitted for review.',
        ], 201);
    }

    public function submitBusinessListing(Request $request, BusinessListing $businessListing): JsonResponse
    {
        if ($businessListing->owner_user_id !== $request->user()->id) {
            return response()->json([
                'code' => 'FORBIDDEN',
                'message' => 'You can only verify your own business listings.',
            ], 403);
        }

        // One review at a time (3-03): a new document only when there is none
        // waiting and the listing is not verified yet (a rejection allows a re-upload).
        if ($businessListing->isVerified()) {
            return response()->json([
                'code' => 'ALREADY_VERIFIED',
                'message' => 'This business is already verified.',
            ], 409);
        }

        $pending = VerificationSubmission::query()
            ->where('business_listing_id', $businessListing->id)
            ->where('status', VerificationStatus::PENDING)
            ->exists();
        if ($pending) {
            return response()->json([
                'code' => 'VERIFICATION_PENDING',
                'message' => 'A document for this business is already waiting for review.',
            ], 409);
        }

        // A photo or a PDF. `mimes` checks the file's content, not its name, and
        // store() names it with the extension that content implies.
        $validated = $request->validate([
            'document' => SniffedUpload::image(10240, ['jpg', 'jpeg', 'png', 'webp', 'heic', 'heif', 'pdf']),
        ]);

        $path = $validated['document']->store('verification/business', $this->media->diskName());
        $submission = $this->verifications->submitBusinessListing($businessListing, $path);

        return response()->json([
            'submission' => $submission->toPayload(),
            'message' => 'Business verification submitted for review.',
        ], 201);
    }
}
