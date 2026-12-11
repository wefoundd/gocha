<?php

namespace App\Http\Controllers\Admin;

use App\Admin\AdminAudit;
use App\Models\BusinessListing;
use App\Models\Order;
use App\Models\Reservation;
use App\Models\User;
use App\Services\Business\BusinessListingService;
use App\Support\BusinessListingStatus;
use App\Support\OrderStatus;
use App\Support\ReservationStatus;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Businesses (3-17, admin): list, detail, approve, reject, suspend,
 * unsuspend. Uses BusinessListingService, the same service as the app's
 * /api/admin routes. Suspension rules: docs/design/admin.md section 10.
 */
class BusinessController extends AdminController
{
    public function __construct(
        private readonly BusinessListingService $businesses,
        private readonly AdminAudit $audit,
    ) {}

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'status' => ['nullable', 'string', Rule::in(BusinessListingStatus::all())],
            'q' => ['nullable', 'string', 'max:120'],
        ]);
        $status = $filters['status'] ?? null;
        $q = trim((string) ($filters['q'] ?? ''));

        $rows = BusinessListing::query()
            ->with('owner:id,username,email,phone')
            ->when($status, fn ($query, $value) => $query->where('status', $value))
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($inner) use ($q) {
                    $inner->where('name', 'like', '%'.str_replace(['%', '\\'], '', $q).'%')
                        ->orWhere('slug', 'like', self::likePrefix($q));
                    if (ctype_digit($q)) {
                        $inner->orWhere('id', (int) $q);
                    }
                });
            })
            // Waiting ones first in time order; otherwise newest first.
            ->when($status === BusinessListingStatus::PENDING_REVIEW, fn ($query) => $query->orderBy('submitted_at')->orderBy('id'), fn ($query) => $query->orderByDesc('id'))
            ->simplePaginate(50)
            ->withQueryString();

        return view('admin.businesses.index', [
            'rows' => $rows,
            'filters' => ['status' => $status, 'q' => $q],
            'statuses' => BusinessListingStatus::all(),
        ]);
    }

    public function show(BusinessListing $businessListing): View
    {
        $businessListing->load(['owner', 'reviewer:id,username,email', 'verificationSubmissions' => fn ($q) => $q->orderByDesc('id')]);

        $openOrders = Order::query()->where('business_listing_id', $businessListing->id)
            ->whereNotIn('status', OrderStatus::terminal())->count();
        $openReservations = Reservation::query()->where('business_listing_id', $businessListing->id)
            ->whereIn('status', [ReservationStatus::REQUESTED, ReservationStatus::CONFIRMED])->count();

        return view('admin.businesses.show', [
            'listing' => $businessListing,
            'openOrders' => $openOrders,
            'openReservations' => $openReservations,
            'suspendedBy' => $businessListing->suspended_by_user_id
                ? User::query()->find($businessListing->suspended_by_user_id, ['id', 'username', 'email'])
                : null,
        ]);
    }

    public function approve(Request $request, BusinessListing $businessListing): RedirectResponse
    {
        $admin = $this->actingUser($request);

        DB::transaction(function () use ($businessListing, $admin) {
            $locked = $this->lockPending($businessListing);
            $this->businesses->approve($locked, $admin);
            $this->audit->record('businesses.approved', $locked, ['status' => BusinessListingStatus::PENDING_REVIEW], ['status' => BusinessListingStatus::APPROVED]);
        });

        return back()->with('admin_notice', 'Business approved. It is live in Discover.');
    }

    public function reject(Request $request, BusinessListing $businessListing): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        $admin = $this->actingUser($request);

        DB::transaction(function () use ($businessListing, $admin, $data) {
            $locked = $this->lockPending($businessListing);
            $this->businesses->reject($locked, $admin, $data['reason']);
            $this->audit->record('businesses.rejected', $locked, ['status' => BusinessListingStatus::PENDING_REVIEW], [
                'status' => BusinessListingStatus::REJECTED,
                'reason' => $data['reason'],
            ]);
        });

        return back()->with('admin_notice', 'Business rejected. The owner sees the reason.');
    }

    public function suspend(Request $request, BusinessListing $businessListing): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        $admin = $this->actingUser($request);

        DB::transaction(function () use ($businessListing, $admin, $data) {
            $result = $this->businesses->suspend($businessListing, $admin, $data['reason']);
            $this->audit->record('businesses.suspended', $result['listing'], ['status' => $result['before']], [
                'status' => BusinessListingStatus::SUSPENDED,
                'reason' => $data['reason'],
            ]);
        });

        return back()->with('admin_notice', 'Business suspended. It is hidden and takes no new chats, orders or bookings; open orders stay with the owner.');
    }

    public function unsuspend(Request $request, BusinessListing $businessListing): RedirectResponse
    {
        $admin = $this->actingUser($request);

        DB::transaction(function () use ($businessListing, $admin) {
            $listing = $this->businesses->unsuspend($businessListing, $admin);
            $this->audit->record('businesses.unsuspended', $listing, ['status' => BusinessListingStatus::SUSPENDED], ['status' => BusinessListingStatus::APPROVED]);
        });

        return back()->with('admin_notice', 'Business unsuspended. It is live again.');
    }

    /** The web admin approves or rejects only what is waiting for review, on the locked row. */
    private function lockPending(BusinessListing $listing): BusinessListing
    {
        $locked = BusinessListing::query()->whereKey($listing->id)->lockForUpdate()->firstOrFail();
        if ($locked->status !== BusinessListingStatus::PENDING_REVIEW) {
            throw ValidationException::withMessages(['listing' => ['Only a listing waiting for review can be approved or rejected (it is '.$locked->status.').']]);
        }

        return $locked;
    }
}
