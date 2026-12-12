<?php

namespace App\Services\Auth;

use App\Models\BusinessDraftUpload;
use App\Models\BusinessListing;
use App\Models\CatchUpBrief;
use App\Models\CatchUpItemDismissal;
use App\Models\CatchUpOverview;
use App\Models\CommunityGroup;
use App\Models\CommunityGroupMembership;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\LoginOtp;
use App\Models\Message;
use App\Models\ProfileCard;
use App\Models\Order;
use App\Models\Reservation;
use App\Models\StatusItem;
use App\Models\SuggestedReply;
use App\Models\User;
use App\Models\VerificationSubmission;
use App\Services\Ai\Consent\Purgers\CatchUpDismissalPurger;
use App\Services\Business\BusinessPhotoService;
use App\Services\Business\CatalogService;
use App\Services\Chat\ChatMediaStorage;
use App\Services\Commerce\CommerceService;
use App\Services\Media\PrivateMedia;
use App\Services\Push\PushTokenRegistry;
use App\Support\CommunityGroupMembershipStatus;
use App\Support\MessagePreview;
use App\Support\OrderStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Permanently deletes a user (App Store guideline 5.1.1(v)).
 *
 * Database rows that reference the user cascade through their foreign keys
 * (messages, participants, statuses, profile cards, listings, links, blocks).
 * Uploaded files and API tokens do not, so they are removed here first.
 */
class AccountDeletionService
{
    public function delete(User $user): void
    {
        $files = $this->collectFiles($user);

        // Read before the transaction on purpose: inside it, the first plain
        // read fixes what later plain reads see (MySQL REPEATABLE READ), and
        // that must come after the locks below (CommerceService::settleAccountDeletion).
        $conversationIds = ConversationParticipant::query()
            ->where('user_id', $user->id)
            ->pluck('conversation_id')
            ->all();
        $listingIds = BusinessListing::query()->where('owner_user_id', $user->id)->pluck('id')->all();
        $businessChatIds = $listingIds === []
            ? []
            : Conversation::query()->whereIn('business_listing_id', $listingIds)->pluck('id')->all();

        // Up to 3 attempts: a deadlock (1213) or a lock wait timeout rolls the
        // whole attempt back and Laravel runs it again; the store rules say
        // deletion must not fail. The lock order (docs/design/orders.md
        // section 5) avoids the deadlocks we know of; this covers the rest.
        // Running it again is safe:
        // - InnoDB rolled back everything the attempt wrote, and the next one
        //   is a new transaction with its own snapshot, so it settles the
        //   orders and bookings from scratch: each moves once, from what is
        //   committed (a cancel, a refund request, stock given back).
        // - Everything else in the closure is a database write too. What
        //   must leave the database waits for the commit: refund and
        //   PaymentIntent jobs, chat card events and pushes are DB::afterCommit
        //   callbacks, and Laravel drops the callbacks of a rolled-back
        //   transaction (DatabaseTransactionsManager::rollback). The files are
        //   deleted after the transaction returns.
        // - The user is deleted with a query, not $user->delete(): that marks
        //   the model as gone, and on a second attempt would skip the delete.
        // Laravel retries only an outermost transaction; nothing calls this
        // inside another one.
        DB::transaction(function () use ($user, $conversationIds, $businessChatIds) {
            // Lock order (docs/design/orders.md section 5): the conversations
            // first, as a message send does, then the user. A sender in one of
            // these chats, or an order placed in a business chat, waits for
            // the deletion instead of deadlocking with it.
            $this->lockConversations(array_merge($conversationIds, $businessChatIds));

            // Orders and reservations: open ones of the user's businesses, and
            // the user's own unpaid ones, are cancelled by the system (refund
            // requested where paid) before anything cascades.
            app(CommerceService::class)->settleAccountDeletion($user);

            $this->handOverCommunityGroups($user);

            $user->tokens()->delete();
            app(PushTokenRegistry::class)->forgetUser((int) $user->id);

            LoginOtp::query()
                ->whereIn('identifier', array_values(array_filter([$user->email, $user->phone])))
                ->delete();

            // Other people's AI summaries may quote this user; they regenerate.
            // Also of a group the user left but wrote in (as the consent purger).
            // Their overall summaries (4-05) repeat those briefs, so they go too:
            // the readers are read from the brief rows before they are deleted,
            // so one who has left the chat is not missed (PR #118 review).
            $catchUpChats = array_values(array_unique(array_merge(
                array_map('intval', $conversationIds),
                Message::query()->where('sender_user_id', $user->id)->distinct()->pluck('conversation_id')->map(fn ($id) => (int) $id)->all(),
            )));
            foreach (array_chunk($catchUpChats, 500) as $chunk) {
                $readerIds = CatchUpBrief::query()->whereIn('conversation_id', $chunk)->distinct()->pluck('user_id')->all();
                CatchUpBrief::query()->whereIn('conversation_id', $chunk)->delete();
                // 4-07: replies suggested in those chats may have been written from this
                // user's messages. A cache; they are made again without them.
                SuggestedReply::query()->whereIn('conversation_id', $chunk)->delete();
                foreach (array_chunk($readerIds, 500) as $readers) {
                    CatchUpOverview::query()->whereIn('user_id', $readers)->delete();
                }
            }

            // 4-06: the Catch Up items the user dismissed, and every reader's
            // dismissals of items on the user's messages (also gone by cascade
            // with the messages below; deleted here so it does not depend on it).
            CatchUpItemDismissal::query()->where('user_id', $user->id)->delete();
            CatchUpDismissalPurger::onMessagesOf((int) $user->id)->delete();
            // 4-07: the replies suggested to the user (also gone by cascade with the user row).
            SuggestedReply::query()->where('user_id', $user->id)->delete();

            // Orders and reservations stay as records of a sale (their user
            // link becomes NULL); what the customer typed does not. A paid
            // order still being fulfilled keeps its address until it finishes
            // (delivered, completed, cancelled, refunded): CommerceService
            // clears it then. Every reservation is closed by now.
            Order::query()
                ->where('customer_user_id', $user->id)
                ->whereIn('status', OrderStatus::terminal())
                ->update([
                    'delivery_address' => null,
                    'pickup_note' => null,
                    'customer_note' => null,
                ]);
            Reservation::query()->where('customer_user_id', $user->id)->update(['customer_note' => null]);

            User::query()->whereKey($user->id)->delete();

            // The user's messages are gone (cascade); fix list previews that showed them.
            $this->refreshLastMessages($conversationIds);
        }, 3);
        $user->exists = false;

        $this->deleteFiles($user, $files);

        Log::info('gocha.account.deleted', ['user_id' => $user->id]);
    }

    /**
     * Exclusive locks on conversation rows, in ascending id.
     *
     * @param  array<int, int|string>  $ids
     */
    private function lockConversations(array $ids): void
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);
        foreach ($ids as $id) {
            Conversation::query()->whereKey($id)->lockForUpdate()->first(['id']);
        }
    }

    /**
     * Community groups survive their owner: the longest-standing approved
     * member takes over. Groups with no other member are deleted with the owner.
     */
    private function handOverCommunityGroups(User $user): void
    {
        CommunityGroup::query()->where('owner_user_id', $user->id)->get()
            ->each(function (CommunityGroup $group) use ($user) {
                $successor = CommunityGroupMembership::query()
                    ->where('community_group_id', $group->id)
                    ->where('user_id', '!=', $user->id)
                    ->where('status', CommunityGroupMembershipStatus::APPROVED)
                    ->orderBy('decided_at')
                    ->orderBy('id')
                    ->first();

                if (! $successor) {
                    return;
                }

                $successor->forceFill(['role' => 'owner'])->save();
                $remaining = CommunityGroupMembership::query()
                    ->where('community_group_id', $group->id)
                    ->where('user_id', '!=', $user->id)
                    ->where('status', CommunityGroupMembershipStatus::APPROVED)
                    ->count();
                $group->forceFill([
                    'owner_user_id' => $successor->user_id,
                    'member_count' => max(1, $remaining),
                ])->save();

                if ($group->conversation_id) {
                    Conversation::query()
                        ->whereKey($group->conversation_id)
                        ->where('created_by_user_id', $user->id)
                        ->update(['created_by_user_id' => $successor->user_id]);
                }
            });
    }

    /**
     * @param  array<int, int>  $conversationIds
     */
    private function refreshLastMessages(array $conversationIds): void
    {
        Conversation::query()->whereIn('id', $conversationIds)->get()
            ->each(function (Conversation $conversation) {
                $latest = Message::query()
                    ->where('conversation_id', $conversation->id)
                    ->whereNull('deleted_at')
                    ->orderByDesc('id')
                    ->first();

                $conversation->forceFill([
                    'last_message_body' => $latest ? MessagePreview::for($latest) : null,
                    'last_message_at' => $latest?->created_at,
                    'last_message_sender_user_id' => $latest?->sender_user_id,
                ])->save();
            });
    }

    /**
     * @return array<int, string>
     */
    private function collectFiles(User $user): array
    {
        $paths = [$user->avatar_path];

        StatusItem::query()->where('user_id', $user->id)->pluck('media_path')
            ->each(function ($path) use (&$paths) {
                $paths[] = $path;
            });

        ProfileCard::query()->where('user_id', $user->id)->pluck('photo_path')
            ->each(function ($path) use (&$paths) {
                $paths[] = $path;
            });

        $listingIds = BusinessListing::query()->where('owner_user_id', $user->id)->pluck('id');
        VerificationSubmission::query()
            ->where('user_id', $user->id)
            ->orWhereIn('business_listing_id', $listingIds)
            ->pluck('document_path')
            ->each(function ($path) use (&$paths) {
                $paths[] = $path;
            });

        // AI draft uploads (3-05), private disk; deleted in deleteFiles().
        BusinessDraftUpload::query()->whereIn('business_listing_id', $listingIds)->pluck('path')
            ->each(function ($path) use (&$paths) {
                $paths[] = $path;
            });

        foreach (app(CatalogService::class)->photoPathsFor($listingIds) as $path) {
            $paths[] = $path;
        }

        foreach (app(BusinessPhotoService::class)->photoPathsFor($listingIds) as $path) {
            $paths[] = $path;
        }

        BusinessListing::query()->where('owner_user_id', $user->id)->get(['cover_photo_path', 'logo_photo_path'])
            ->each(function (BusinessListing $listing) use (&$paths) {
                $paths[] = $listing->cover_photo_path;
                $paths[] = $listing->logo_photo_path;
            });

        return array_values(array_filter($paths, fn ($path) => is_string($path) && $path !== ''));
    }

    /**
     * @param  array<int, string>  $files
     */
    private function deleteFiles(User $user, array $files): void
    {
        try {
            if ($files !== []) {
                Storage::disk('public')->delete($files);
            }
            // Verification documents are on the private disk (1A-16), or still on
            // the public disk if the migration has not run; delete() clears both.
            app(PrivateMedia::class)->delete(array_filter($files, [PrivateMedia::class, 'isVerificationPath']));
            app(PrivateMedia::class)->disk()->delete(array_values(array_filter($files, [BusinessDraftUpload::class, 'isUploadPath'])));
            app(ChatMediaStorage::class)->deleteUserMedia((int) $user->id);
        } catch (Throwable $e) {
            // The account is already gone; leftover files must not fail the request.
            Log::warning('gocha.account.delete_files_failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
