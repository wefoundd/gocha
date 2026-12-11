<?php

namespace App\Services\Business;

use App\Exceptions\BusinessChatException;
use App\Models\BusinessListing;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\User;
use App\Models\UserBlock;
use App\Support\ConversationType;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Chat with a business (3-02). A business conversation is a `dm` between the
 * customer and the listing's owner (no staff accounts), marked `is_business`
 * and kept apart from any personal chat the two already have. One thread per
 * (listing, customer): starting again reopens it.
 *
 * Rules, checked on every start (new or reopened):
 * - the listing is approved (any other status, a future "suspended" included,
 *   is treated as not found) and has chat turned on;
 * - the owner cannot message their own business;
 * - no block between the customer and the owner, either way;
 * - only a new thread counts against the per-user hourly and daily caps.
 */
class BusinessChatService
{
    /**
     * @return array{conversation: Conversation, created: bool}
     */
    public function start(User $customer, BusinessListing $listing): array
    {
        $this->assertCanMessage($customer, $listing);

        $existing = $this->find($customer, $listing);
        if ($existing !== null) {
            return ['conversation' => $existing, 'created' => false];
        }

        $this->hitNewConversationLimits($customer);

        try {
            $conversation = DB::transaction(function () use ($customer, $listing) {
                $conversation = Conversation::query()->create([
                    'type' => ConversationType::DM,
                    'is_business' => true,
                    'business_listing_id' => $listing->id,
                    'created_by_user_id' => $customer->id,
                    // Kept so the customer still sees the business name if the listing goes away.
                    'name' => $listing->name,
                ]);

                foreach ([$customer->id, $listing->owner_user_id] as $userId) {
                    ConversationParticipant::query()->create([
                        'conversation_id' => $conversation->id,
                        'user_id' => $userId,
                    ]);
                }

                return $conversation;
            });
        } catch (QueryException $e) {
            // A second request won the race (unique listing + customer): use its thread.
            $winner = $this->find($customer, $listing);
            if ($winner === null) {
                throw $e;
            }

            return ['conversation' => $winner, 'created' => false];
        }

        return ['conversation' => $conversation, 'created' => true];
    }

    /**
     * Whether the customer may send in an existing business conversation. The
     * owner may always answer; the customer only while the listing is open.
     */
    public function assertCustomerCanSend(Conversation $conversation, User $sender): void
    {
        if (! $conversation->isBusinessCustomer($sender)) {
            return;
        }

        $listing = $conversation->businessListing;
        if ($listing === null || ! $listing->isApproved() || ! $listing->chat_enabled) {
            throw new BusinessChatException(
                'BUSINESS_CHAT_UNAVAILABLE',
                'This business is not taking messages right now.',
                403,
            );
        }
    }

    private function assertCanMessage(User $customer, BusinessListing $listing): void
    {
        if (! $listing->isApproved()) {
            throw new BusinessChatException('NOT_FOUND', 'That business could not be found.', 404);
        }

        if ((int) $listing->owner_user_id === (int) $customer->id) {
            throw new BusinessChatException('OWN_BUSINESS', 'You cannot message your own business.', 422);
        }

        if (! $listing->chat_enabled) {
            throw new BusinessChatException(
                'BUSINESS_CHAT_DISABLED',
                'This business is not taking messages in Gocha.',
                403,
            );
        }

        if (UserBlock::existsBetween((int) $customer->id, (int) $listing->owner_user_id)) {
            throw new BusinessChatException('USER_BLOCKED', 'You can\'t message this business.', 403);
        }
    }

    private function find(User $customer, BusinessListing $listing): ?Conversation
    {
        return Conversation::query()
            ->where('is_business', true)
            ->where('business_listing_id', $listing->id)
            ->where('created_by_user_id', $customer->id)
            ->first();
    }

    private function hitNewConversationLimits(User $customer): void
    {
        $limits = [
            'hour' => [(int) config('gocha.business_chat.new_per_hour', 10), 3600],
            'day' => [(int) config('gocha.business_chat.new_per_day', 30), 86400],
        ];

        foreach ($limits as $window => [$max, $decay]) {
            $key = "business-chat-new:{$window}:{$customer->id}";
            if ($max > 0 && RateLimiter::tooManyAttempts($key, $max)) {
                throw new BusinessChatException(
                    'RATE_LIMITED',
                    'You have started a lot of business chats. Try again later.',
                    429,
                    ['retryAfterSeconds' => max(1, RateLimiter::availableIn($key))],
                );
            }
        }

        foreach ($limits as $window => [, $decay]) {
            RateLimiter::hit("business-chat-new:{$window}:{$customer->id}", $decay);
        }
    }
}
