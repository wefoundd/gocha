<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BusinessListing;
use App\Models\BusinessPhoto;
use App\Services\Business\BusinessPhotoService;
use App\Services\WebsiteReader\SafeUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Business photos (3-07, docs/design/business-photos.md). Owner only through
 * BusinessListingPolicy::managePhotos; a photo must belong to the listing in
 * the path (404). The public gallery is part of GET /businesses/{slug}.
 */
class BusinessPhotoController extends Controller
{
    public function __construct(private readonly BusinessPhotoService $photos) {}

    public function index(Request $request, BusinessListing $businessListing): JsonResponse
    {
        $this->authorize('managePhotos', $businessListing);

        return $this->gallery($businessListing, $this->photos->ownerPhotos($businessListing));
    }

    /** Multipart: `photo` (the file) and `rightsConfirmed` (true). */
    public function store(Request $request, BusinessListing $businessListing): JsonResponse
    {
        $this->authorize('managePhotos', $businessListing);
        // Before the file is even looked at.
        $this->photos->assertRights($request->boolean('rightsConfirmed'));

        $validated = $request->validate([
            // Size only: the type is decided from the bytes by BusinessPhotoProcessor.
            'photo' => ['required', 'file', 'max:'.(int) config('gocha.business_photos.max_upload_kb')],
        ]);

        $photo = $this->photos->upload(
            $businessListing,
            $request->user(),
            (string) $validated['photo']->getContent(),
            $request->boolean('rightsConfirmed'),
        );

        return response()->json([
            'photo' => $photo->toOwnerPayload(),
            ...$this->galleryBody($businessListing, $this->photos->ownerPhotos($businessListing)),
        ], 201);
    }

    public function candidates(Request $request, BusinessListing $businessListing): JsonResponse
    {
        $this->authorize('managePhotos', $businessListing);

        return response()->json($this->photos->websiteCandidates($businessListing));
    }

    /** JSON: `urls` (website image URLs from the candidates) and `rightsConfirmed` (true). 202: queued. */
    public function import(Request $request, BusinessListing $businessListing): JsonResponse
    {
        $this->authorize('managePhotos', $businessListing);
        $this->photos->assertRights($request->boolean('rightsConfirmed'));

        $max = max(1, (int) config('gocha.business_photos.max_photos'));
        $validated = $request->validate([
            'urls' => ['required', 'array', 'min:1', 'max:'.$max],
            'urls.*' => ['required', 'string', 'max:'.SafeUrl::MAX_LENGTH],
        ]);

        $this->photos->import(
            $businessListing,
            $request->user(),
            array_values($validated['urls']),
            $request->boolean('rightsConfirmed'),
        );

        return response()->json(
            $this->galleryBody($businessListing, $this->photos->ownerPhotos($businessListing)),
            202,
        );
    }

    public function reorder(Request $request, BusinessListing $businessListing): JsonResponse
    {
        $this->authorize('managePhotos', $businessListing);

        $validated = $request->validate([
            'ids' => ['required', 'array', 'max:500'],
            'ids.*' => ['required', 'integer', 'distinct'],
        ]);

        return $this->gallery($businessListing, $this->photos->reorder($businessListing, $validated['ids']));
    }

    public function cover(Request $request, BusinessListing $businessListing, BusinessPhoto $businessPhoto): JsonResponse
    {
        $this->authorize('managePhotos', $businessListing);
        $this->assertBelongs($businessListing, $businessPhoto);

        return $this->gallery($businessListing, $this->photos->setCover($businessListing, $businessPhoto));
    }

    public function destroy(Request $request, BusinessListing $businessListing, BusinessPhoto $businessPhoto): JsonResponse
    {
        $this->authorize('managePhotos', $businessListing);
        $this->assertBelongs($businessListing, $businessPhoto);

        return $this->gallery($businessListing, $this->photos->delete($businessListing, $businessPhoto));
    }

    private function assertBelongs(BusinessListing $listing, BusinessPhoto $photo): void
    {
        abort_if((int) $photo->business_listing_id !== (int) $listing->id, 404);
    }

    /**
     * @param  Collection<int, BusinessPhoto>  $photos
     */
    private function gallery(BusinessListing $listing, Collection $photos): JsonResponse
    {
        return response()->json($this->galleryBody($listing, $photos));
    }

    /**
     * @param  Collection<int, BusinessPhoto>  $photos
     * @return array<string, mixed>
     */
    private function galleryBody(BusinessListing $listing, Collection $photos): array
    {
        $fresh = $listing->fresh();

        return [
            'businessId' => $listing->id,
            'photos' => $photos->map(fn (BusinessPhoto $photo) => $photo->toOwnerPayload())->values(),
            'coverPhotoUrl' => $fresh?->coverPhotoUrl(),
            'limits' => $this->photos->limits(),
        ];
    }
}
