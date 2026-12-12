<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BusinessListing;
use App\Models\Conversation;
use App\Models\Order;
use App\Services\Business\BusinessChatService;
use App\Services\Chat\Cards\CommerceCardRole;
use App\Services\Chat\Cards\OrderCardPresenter;
use App\Services\Commerce\CommerceService;
use App\Support\BusinessListingStatus;
use App\Support\IdempotencyKey;
use App\Support\FulfilmentType;
use App\Support\OrderActor;
use App\Support\OrderKind;
use App\Support\OrderStatus;
use App\Support\OrderTransitions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Orders (3-10, docs/design/orders.md). Every change goes through
 * CommerceService. There is no route that marks an order paid, refunded or
 * expired: those are the payment webhook (3-14) and the expiry job.
 */
class OrderController extends Controller
{
    public function __construct(private readonly CommerceService $commerce) {}

    // ---- Customer --------------------------------------------------------

    /** POST /businesses/{businessListing}/orders */
    public function store(Request $request, BusinessListing $businessListing): JsonResponse
    {
        // An unapproved business does not exist for customers.
        abort_if($businessListing->status !== BusinessListingStatus::APPROVED, 404);
        $this->authorize('placeOrder', $businessListing);

        $limits = config('orders.limits');
        $data = $request->validate([
            ...IdempotencyKey::rules($request),
            'fulfilment' => ['required', Rule::in(FulfilmentType::all())],
            'address' => ['required_if:fulfilment,'.FulfilmentType::DELIVERY, 'nullable', 'string', 'max:'.$limits['address_max']],
            'pickupNote' => ['nullable', 'string', 'max:'.$limits['address_max']],
            'note' => ['nullable', 'string', 'max:'.$limits['note_max']],
            'conversationId' => ['nullable', 'integer', 'min:1'],
            'draft' => ['sometimes', 'boolean'],
            'lines' => ['required', 'array', 'min:1', 'max:'.$limits['max_lines']],
            'lines.*.itemId' => ['required', 'integer', 'min:1'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:'.$limits['max_quantity']],
            'lines.*.options' => ['sometimes', 'array', 'max:300'],
            'lines.*.options.*' => ['integer', 'min:1'],
        ]);

        // 3-11: the card goes into the business chat, so the chat must be open
        // to the customer (BusinessChatService::assertCustomerCanSend).
        $this->assertChatOpen($request, $data['conversationId'] ?? null);

        [$order, $created] = $this->commerce->placeOrder($request->user(), $businessListing, $data);

        return response()->json(
            ['order' => $order->toPayload(OrderActor::CUSTOMER)],
            $created ? 201 : 200,
        );
    }

    /** GET /orders */
    public function index(Request $request): JsonResponse
    {
        $query = Order::query()
            ->where('customer_user_id', $request->user()->id)
            ->where('kind', OrderKind::ORDER);

        return $this->page($request, $query, OrderActor::CUSTOMER, OrderStatus::all());
    }

    /** GET /orders/{order} */
    public function show(Order $order): JsonResponse
    {
        $this->authorize('view', $order);

        return $this->one($order, OrderActor::CUSTOMER);
    }

    /** POST /orders/{order}/submit */
    public function submit(Request $request, Order $order): JsonResponse
    {
        $this->authorize('submit', $order);
        // 4-09: a draft made without a chat (Gocha AI) may name the customer's
        // business chat when it is placed, so its card goes there like any order's.
        $data = $request->validate(['conversationId' => ['nullable', 'integer', 'min:1']]);
        $this->assertChatOpen($request, $data['conversationId'] ?? null);

        return $this->one(
            $this->commerce->submitOrder($order, $request->user(), isset($data['conversationId']) ? (int) $data['conversationId'] : null),
            OrderActor::CUSTOMER,
        );
    }

    /** POST /orders/{order}/cancel */
    public function cancel(Request $request, Order $order): JsonResponse
    {
        $this->authorize('cancel', $order);
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:'.config('orders.limits.reason_max')],
        ]);

        return $this->one(
            $this->commerce->cancelOrderAsCustomer($order, $request->user(), $data['reason'] ?? null),
            OrderActor::CUSTOMER,
        );
    }

    // ---- Business owner --------------------------------------------------

    /** GET /businesses/mine/{businessListing}/orders */
    public function businessIndex(Request $request, BusinessListing $businessListing): JsonResponse
    {
        $this->authorize('manageOrders', $businessListing);

        // A draft is the customer's own until they submit it.
        $visible = array_values(array_diff(OrderStatus::all(), [OrderStatus::DRAFT]));
        $query = Order::query()
            ->where('business_listing_id', $businessListing->id)
            ->where('kind', OrderKind::ORDER)
            ->whereIn('status', $visible);

        return $this->page($request, $query, OrderActor::BUSINESS, $visible);
    }

    /** GET /businesses/mine/{businessListing}/orders/{order} */
    public function businessShow(BusinessListing $businessListing, Order $order): JsonResponse
    {
        $this->authorize('manageOrders', $businessListing);
        $this->assertBelongs($businessListing, $order);

        return $this->one($order, OrderActor::BUSINESS);
    }

    /** POST /businesses/mine/{businessListing}/orders/{order}/transition */
    public function businessTransition(Request $request, BusinessListing $businessListing, Order $order): JsonResponse
    {
        $this->authorize('manageOrders', $businessListing);
        $this->assertBelongs($businessListing, $order);

        $data = $request->validate([
            'to' => ['required', Rule::in(OrderTransitions::businessTargets())],
            'refund' => ['sometimes', 'boolean'],
            'reason' => ['nullable', 'string', 'max:'.config('orders.limits.reason_max')],
        ]);

        $updated = $this->commerce->transitionOrderAsBusiness(
            $order,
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

    /** Route model binding is not scoped; a draft is not the business's to see. */
    private function assertBelongs(BusinessListing $listing, Order $order): void
    {
        abort_if(
            (int) $order->business_listing_id !== (int) $listing->id || $order->status === OrderStatus::DRAFT,
            404,
        );
    }

    private function one(Order $order, string $viewer): JsonResponse
    {
        $order->loadMissing(['lines', 'reservation', 'customer', 'transitions']);

        return response()->json(['order' => $order->toPayload($viewer, withHistory: true)] + ($viewer === OrderActor::CUSTOMER
            // 4-09: the customer's card, as the business chat would draw it, for an
            // order shown outside a chat (a draft made in Gocha AI chat).
            ? ['card' => app(OrderCardPresenter::class)->forOrder($order, CommerceCardRole::CUSTOMER)]
            : []));
    }

    /**
     * Newest first. `before` is the id of the last order of the previous page.
     * `status` is one status, `group` one of OrderStatus::listGroups().
     *
     * @param  list<string>  $statuses
     */
    private function page(Request $request, Builder $query, string $viewer, array $statuses): JsonResponse
    {
        $groups = OrderStatus::listGroups();
        $data = $request->validate([
            'status' => ['sometimes', Rule::in($statuses)],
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
            ->with(['lines', 'customer'])
            ->orderByDesc('id')
            ->limit($limit + 1)
            ->get();

        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);

        return response()->json([
            'orders' => $rows->map(fn (Order $order) => $order->toPayload($viewer))->values(),
            'paging' => ['nextBefore' => $more ? $rows->last()->id : null],
        ]);
    }
}
