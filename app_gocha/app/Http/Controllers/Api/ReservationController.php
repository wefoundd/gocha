<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BusinessListing;
use App\Models\Conversation;
use App\Models\Reservation;
use App\Services\Business\BusinessChatService;
use App\Services\Commerce\CommerceService;
use App\Support\BusinessListingStatus;
use App\Support\IdempotencyKey;
use App\Support\OrderActor;
use App\Support\ReservationStatus;
use App\Support\ReservationTransitions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Reservations of a service item (3-10, docs/design/orders.md). Every change
 * goes through CommerceService.
 */
class ReservationController extends Controller
{
    public function __construct(private readonly CommerceService $commerce) {}

    // ---- Customer --------------------------------------------------------

    /** POST /businesses/{businessListing}/reservations */
    public function store(Request $request, BusinessListing $businessListing): JsonResponse
    {
        abort_if($businessListing->status !== BusinessListingStatus::APPROVED, 404);
        $this->authorize('placeOrder', $businessListing);

        $settings = config('orders.reservations');
        $data = $request->validate([
            ...IdempotencyKey::rules($request),
            'itemId' => ['required', 'integer', 'min:1'],
            // ISO 8601 with an offset, e.g. 2027-01-05T18:30:00+02:00.
            'startsAt' => [
                'required',
                'date_format:Y-m-d\TH:i:sP,Y-m-d\TH:i:s.vP,Y-m-d\TH:i:s\Z,Y-m-d\TH:i:s.v\Z',
                'after:now',
                'before:'.now()->addDays((int) $settings['max_advance_days'])->toIso8601String(),
            ],
            'partySize' => ['sometimes', 'integer', 'min:1', 'max:'.$settings['max_party_size']],
            'note' => ['nullable', 'string', 'max:'.config('orders.limits.note_max')],
            'conversationId' => ['nullable', 'integer', 'min:1'],
        ]);

        // 3-11: the card goes into the business chat, so the chat must be open
        // to the customer (BusinessChatService::assertCustomerCanSend).
        $this->assertChatOpen($request, $data['conversationId'] ?? null);

        [$reservation, $created] = $this->commerce->requestReservation($request->user(), $businessListing, $data);

        return response()->json(
            ['reservation' => $reservation->toPayload(OrderActor::CUSTOMER)],
            $created ? 201 : 200,
        );
    }

    /** GET /reservations */
    public function index(Request $request): JsonResponse
    {
        return $this->page(
            $request,
            Reservation::query()->where('customer_user_id', $request->user()->id),
            OrderActor::CUSTOMER,
        );
    }

    /** GET /reservations/{reservation} */
    public function show(Reservation $reservation): JsonResponse
    {
        $this->authorize('view', $reservation);

        return $this->one($reservation, OrderActor::CUSTOMER);
    }

    /** POST /reservations/{reservation}/cancel */
    public function cancel(Request $request, Reservation $reservation): JsonResponse
    {
        $this->authorize('cancel', $reservation);
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:'.config('orders.limits.reason_max')],
        ]);

        return $this->one(
            $this->commerce->cancelReservationAsCustomer($reservation, $request->user(), $data['reason'] ?? null),
            OrderActor::CUSTOMER,
        );
    }

    // ---- Business owner --------------------------------------------------

    /** GET /businesses/mine/{businessListing}/reservations */
    public function businessIndex(Request $request, BusinessListing $businessListing): JsonResponse
    {
        $this->authorize('manageOrders', $businessListing);

        return $this->page(
            $request,
            Reservation::query()->where('business_listing_id', $businessListing->id),
            OrderActor::BUSINESS,
        );
    }

    /** GET /businesses/mine/{businessListing}/reservations/{reservation} */
    public function businessShow(BusinessListing $businessListing, Reservation $reservation): JsonResponse
    {
        $this->authorize('manageOrders', $businessListing);
        $this->assertBelongs($businessListing, $reservation);

        return $this->one($reservation, OrderActor::BUSINESS);
    }

    /** POST /businesses/mine/{businessListing}/reservations/{reservation}/transition */
    public function businessTransition(Request $request, BusinessListing $businessListing, Reservation $reservation): JsonResponse
    {
        $this->authorize('manageOrders', $businessListing);
        $this->assertBelongs($businessListing, $reservation);

        $data = $request->validate([
            'to' => ['required', Rule::in(ReservationTransitions::businessTargets())],
            'refund' => ['sometimes', 'boolean'],
            'reason' => ['nullable', 'string', 'max:'.config('orders.limits.reason_max')],
        ]);

        $updated = $this->commerce->transitionReservationAsBusiness(
            $reservation,
            $request->user(),
            $data['to'],
            array_key_exists('refund', $data) ? (bool) $data['refund'] : null,
            $data['reason'] ?? null,
        );

        return $this->one($updated, OrderActor::BUSINESS);
    }

    // ---- Shared ----------------------------------------------------------

    private function assertChatOpen(Request $request, mixed $conversationId): void
    {
        if ($conversationId === null) {
            return;
        }
        $chat = Conversation::query()->find((int) $conversationId);
        if ($chat !== null && $chat->isBusinessCustomer($request->user())) {
            app(BusinessChatService::class)->assertCustomerCanSend($chat, $request->user());
        }
    }

    private function assertBelongs(BusinessListing $listing, Reservation $reservation): void
    {
        abort_if((int) $reservation->business_listing_id !== (int) $listing->id, 404);
    }

    private function one(Reservation $reservation, string $viewer): JsonResponse
    {
        $reservation->loadMissing(['order', 'customer', 'transitions']);

        return response()->json(['reservation' => $reservation->toPayload($viewer, withHistory: true)]);
    }

    /**
     * Newest first. `before` is the id of the last reservation of the previous
     * page. `status` is one status, `group` one of ReservationStatus::listGroups().
     */
    private function page(Request $request, Builder $query, string $viewer): JsonResponse
    {
        $groups = ReservationStatus::listGroups();
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(ReservationStatus::all())],
            // A list filter of the order screens (3-12): several statuses at once.
            'group' => ['sometimes', Rule::in(array_keys($groups))],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'before' => ['sometimes', 'integer', 'min:1'],
        ]);
        $limit = (int) ($data['limit'] ?? 20);

        $rows = $query
            ->when(isset($data['status']), fn (Builder $q) => $q->where('status', $data['status']))
            ->when(isset($data['group']), fn (Builder $q) => $q->whereIn('status', $groups[$data['group']]))
            ->when(isset($data['before']), fn (Builder $q) => $q->where('id', '<', (int) $data['before']))
            ->with(['order', 'customer'])
            ->orderByDesc('id')
            ->limit($limit + 1)
            ->get();

        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);

        return response()->json([
            'reservations' => $rows->map(fn (Reservation $row) => $row->toPayload($viewer))->values(),
            'paging' => ['nextBefore' => $more ? $rows->last()->id : null],
        ]);
    }
}
