<?php

namespace App\Services\GochaAi\Ordering;

use App\Exceptions\OrderException;
use App\Models\BusinessListing;
use App\Models\Order;
use App\Models\User;
use App\Services\Ai\Tools\ToolDraft;
use App\Services\Ai\Tools\ToolResult;
use App\Services\Chat\Cards\CommerceCardRole;
use App\Services\Chat\Cards\OrderCardPresenter;
use App\Services\Commerce\CommerceService;
use App\Support\CommerceText;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Makes a draft a tool returned visible to the person (4-09,
 * docs/design/ai-pipeline.md section 17). Called by GochaAiChatService after
 * the tool has returned, so outside ToolSideEffectGuard and outside any
 * transaction. This is the only code on the AI path that stores anything, and
 * it can do exactly one thing:
 *
 * - an order draft becomes an order in `draft` through
 *   CommerceService::placeOrder(draft: true), the service every order goes
 *   through: same locks, stock, caps, business and block checks, idempotency
 *   and prices from the catalog rows. No chat is named, so no card message is
 *   written and the business hears nothing. It holds stock and expires like
 *   any draft. Only the person can submit, cancel or pay it, by the normal
 *   order routes;
 * - a reservation draft stores nothing: the proposal goes to the app.
 *
 * It never submits, cancels, pays or messages. What goes back to the model is
 * the stored order's own lines and total, or a failure code.
 */
final class OrderDraftWriter
{
    public function __construct(
        private readonly CommerceService $commerce,
        private readonly OrderCardPresenter $cards,
        private readonly AiOrdering $ordering,
    ) {
    }

    public function write(User $user, ToolDraft $draft, OrderingTurn $turn, string $correlationId): ToolResult
    {
        // The tool checked this before it ran; a second draft of the same model answer is caught here.
        if ($refusal = $turn->draftRefusal()) {
            return ToolResult::failed($refusal);
        }

        if ($draft->kind === ToolDraft::RESERVATION) {
            $turn->addDraft(['kind' => ToolDraft::RESERVATION, 'proposal' => $draft->payload]);
            $this->ordering->countDraft($user);

            return ToolResult::draft($draft);
        }

        $payload = $draft->payload;
        $business = BusinessListing::query()->find((int) ($payload['businessId'] ?? 0));
        if (! $business) {
            return ToolResult::failed('not_found');
        }

        try {
            [$order] = $this->commerce->placeOrder($user, $business, [
                // One key per draft of a turn: a repeat of the same turn's call returns the same draft.
                'idempotencyKey' => 'ai:'.substr(hash('sha256', $correlationId), 0, 40).':'.count($turn->drafts()),
                'fulfilment' => (string) $payload['fulfilment'],
                'address' => $payload['address'] ?? null,
                'note' => $payload['note'] ?? null,
                'draft' => true,
                'lines' => (array) $payload['lines'],
            ]);
        } catch (OrderException $e) {
            // A fixed code (OUT_OF_STOCK, ITEM_UNAVAILABLE, TOO_MANY_OPEN_ORDERS, ...), never its message.
            return ToolResult::failed(strtolower($e->errorCode));
        } catch (Throwable $e) {
            Log::warning('gocha.ai.ordering.draft_failed', [
                'correlation_id' => $correlationId,
                'exception' => $e::class,
            ]);

            return ToolResult::failed('failed');
        }

        $turn->addDraft([
            'kind' => ToolDraft::ORDER,
            'id' => (int) $order->id,
            'card' => $this->cards->forOrder($order, CommerceCardRole::CUSTOMER),
        ]);
        $this->ordering->countDraft($user);

        return ToolResult::draft(new ToolDraft(ToolDraft::ORDER, $this->summary($order)));
    }

    /**
     * The stored draft for the model: the database's names, prices and total.
     *
     * @return array<string, mixed>
     */
    private function summary(Order $order): array
    {
        $currency = (string) $order->currency;

        return [
            'business' => (string) $order->business_name,
            'lines' => $order->lines->map(fn ($line) => [
                'name' => (string) $line->name,
                'quantity' => (int) $line->quantity,
                'lineTotal' => CommerceText::money((int) $line->line_total_minor, $currency),
            ])->values()->all(),
            'total' => CommerceText::money((int) $order->total_minor, $currency),
            'fulfilment' => (string) $order->fulfilment_type,
        ];
    }
}
