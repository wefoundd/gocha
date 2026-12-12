<?php

namespace Database\Seeders;

use App\Models\BusinessListing;
use App\Models\CatchUpBrief;
use App\Models\CatchUpOverview;
use App\Models\CommunityGroup;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\User;
use App\Services\Auth\DeviceTokenService;
use App\Services\Chat\GroupPostService;
use App\Services\Profile\ProfileCardService;
use App\Services\Status\StatusService;
use App\Support\ConversationType;
use App\Support\MessageType;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Fictional demo data for the store screenshots (task 2-04).
 *
 * Local only: refuses to run outside `local`/`testing`. Every person, group
 * and business here is made up. Writes the demo user's device token to
 * storage/app/store-demo/session.json for scripts/capture-store-screenshots.mjs.
 *
 *   php artisan migrate:fresh --seed --seeder=StoreScreenshotSeeder
 */
class StoreScreenshotSeeder extends Seeder
{
    /** @var array<string, User> */
    private array $people = [];

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('StoreScreenshotSeeder runs only in local or testing.');
        }

        // A fixed afternoon today (UTC), so times read well in every run. The
        // capture script freezes the browser clock at this moment.
        $now = Carbon::today()->setTime(16, 20);

        $this->people['maya'] = $this->person('maya', 'Maya Torres', 'maya@example.com', 'Coffee, trails and neighbourhood projects.');
        foreach ([
            'sam' => 'Sam Okafor',
            'lena' => 'Lena Brooks',
            'theo' => 'Theo Nakamura',
            'priya' => 'Priya Raman',
            'jonah' => 'Jonah Webb',
            'aisha' => 'Aisha Karim',
            'marco' => 'Marco Bellini',
            'grace' => 'Grace Lin',
        ] as $key => $name) {
            $this->people[$key] = $this->person($key, $name, $key.'@example.com');
        }

        $maya = $this->people['maya'];

        // Group with the structured cards: giveaway, poll, community ride.
        $street = $this->group('Maple Street Neighbors', ['maya', 'sam', 'lena', 'theo', 'priya', 'jonah', 'aisha']);
        $this->text($street, 'priya', 'Morning all! Bin day moved to Thursday this week 🗑️', $now->copy()->subHours(3)->subMinutes(40));
        $this->text($street, 'jonah', 'Thanks Priya, saved me a trip', $now->copy()->subHours(3)->subMinutes(32));
        $this->text($street, 'aisha', 'Planning the block party! I can bring the folding tables', $now->copy()->subHours(1)->subMinutes(40));
        $posts = app(GroupPostService::class);
        $poll = $this->at($now->copy()->subHours(1)->subMinutes(20), fn () => $posts->create($street, $this->people['sam'], [
            'type' => MessageType::POLL,
            'question' => 'Which day for the block party?',
            'kind' => 'vote',
            'options' => ['Saturday afternoon', 'Sunday brunch', 'Next weekend'],
        ]));
        foreach (['maya' => 'o1', 'lena' => 'o1', 'theo' => 'o1', 'priya' => 'o2', 'aisha' => 'o1', 'jonah' => 'o3'] as $who => $choice) {
            $this->at($now->copy()->subHours(1), fn () => $posts->act($street, $poll, $this->people[$who], [
                'action' => 'vote',
                'choice' => $choice,
                'selected' => true,
            ]));
        }
        $this->at($now->copy()->subMinutes(35), fn () => $posts->create($street, $this->people['lena'], [
            'type' => MessageType::OFFER,
            'title' => 'Solid wood bookshelf',
            'description' => 'Five shelves, a few scratches. Free to a good home!',
            'location' => 'Porch at number 14',
            'locationKind' => 'pickup',
        ]));
        $ride = $this->at($now->copy()->subMinutes(21), fn () => $posts->create($street, $this->people['theo'], [
            'type' => MessageType::RIDE,
            'origin' => 'Maple Street',
            'destination' => 'Farmers market',
            'date' => $now->copy()->next(Carbon::SATURDAY)->toDateString(),
            'time' => '09:30',
            'seats' => 3,
        ]));
        $this->at($now->copy()->subMinutes(18), fn () => $posts->act($street, $ride, $this->people['priya'], ['action' => 'join']));

        // Direct chats and other groups for the chat list.
        $samDm = $this->dm('sam');
        $this->text($samDm, 'maya', 'Are we still on for lunch?', $now->copy()->subMinutes(30));
        $this->text($samDm, 'sam', 'Yes! Running 5 min late', $now->copy()->subMinutes(4));
        $this->text($samDm, 'sam', 'Grab us a table by the window?', $now->copy()->subMinutes(3));

        $hikers = $this->group('Weekend Hikers', ['maya', 'marco', 'grace', 'aisha', 'theo']);
        $this->text($hikers, 'maya', 'What time at the trailhead?', $now->copy()->subMinutes(70));
        $this->text($hikers, 'marco', 'Trailhead at 8, bring layers ⛰️', $now->copy()->subMinutes(14));

        $lenaDm = $this->dm('lena');
        $this->text($lenaDm, 'maya', 'I put the bookshelf on my list, can I grab it tonight?', $now->copy()->subHours(2));
        $this->text($lenaDm, 'lena', 'Of course, any time after 6 🙂', $now->copy()->subMinutes(52));

        $design = $this->group('Studio Crew', ['maya', 'priya', 'jonah', 'grace']);
        $this->text($design, 'priya', 'New mockups are in the shared folder', $now->copy()->subHours(5));
        $this->text($design, 'grace', 'Looks great, two small notes on the header', $now->copy()->subHours(1)->subMinutes(55));

        $theoDm = $this->dm('theo');
        $this->text($theoDm, 'theo', 'Saved you a seat for Saturday', $now->copy()->subHours(6));
        $this->text($theoDm, 'maya', 'You’re the best, see you there', $now->copy()->subHours(5)->subMinutes(50));

        $graceDm = $this->dm('grace');
        $this->text($graceDm, 'grace', 'Happy birthday! 🎉 Have the best day', $now->copy()->subDay()->setTime(18, 12));
        $this->text($graceDm, 'maya', 'Thank you!! 💛', $now->copy()->subDay()->setTime(18, 40));

        $aishaDm = $this->dm('aisha');
        $this->text($aishaDm, 'aisha', 'Book club moved to Thursday', $now->copy()->subDays(2)->setTime(20, 5));

        $marcoDm = $this->dm('marco');
        $this->text($marcoDm, 'marco', 'Photos from the hike are up 📸', $now->copy()->subDays(3)->setTime(9, 30));

        // Maya has read everything except the newest few messages.
        $this->unread($street, 2);
        $this->unread($samDm, 2);
        $this->unread($hikers, 1);
        $this->unread($lenaDm, 0);
        $this->markOwnMessagesRead();

        $this->catchUp($street, 'high',
            'Lena is giving away a solid wood bookshelf. The group is leaning towards Saturday afternoon for the block party, and Theo is driving to the farmers market on Saturday with seats left.',
            ['Lena is giving away a bookshelf, pick-up from her porch.', 'Theo’s ride to the farmers market has 2 seats left.'],
            [['when' => 'Saturday 09:30', 'what' => 'Ride to the farmers market with Theo'], ['when' => 'Saturday afternoon', 'what' => 'Block party (most votes)']],
            $now,
            [
                ['needs_attention', 'Sam asked everyone to vote on the block party day.', 'Which day for the block party?'],
                ['follow_up', 'You wanted Lena’s bookshelf: pick it up from her porch.', 'Solid wood bookshelf'],
            ]);
        $this->catchUp($samDm, 'high',
            'Sam is running about five minutes late for lunch and asked you to get a table by the window.',
            ['Sam asked you to grab a table by the window.'],
            [['when' => 'Today', 'what' => 'Lunch with Sam']],
            $now,
            [['needs_attention', 'Sam asked you to grab a table by the window.', 'Grab us a table by the window?']]);
        $this->catchUp($hikers, 'medium',
            'Marco confirmed the hike: meet at the trailhead at 8 and bring layers.',
            [],
            [['when' => 'Tomorrow 08:00', 'what' => 'Hike, meet at the trailhead']],
            $now,
            [['follow_up', 'Bring layers for the hike, the start is at 8.', 'Trailhead at 8, bring layers']]);
        $this->catchUp($design, 'low',
            'Priya shared new mockups. Grace likes them and has two small notes on the header.',
            [],
            [],
            $now);

        // The overall summary (4-05), written from the four chat summaries above.
        CatchUpOverview::query()->create([
            'user_id' => $maya->id,
            'summary' => 'Sam is on the way to lunch and wants a table by the window. Maple Street is voting on the block party day, and tomorrow’s hike starts at 8 at the trailhead.',
            'source_fingerprint' => hash('sha256', 'store-demo'),
            'conversation_count' => 4,
            'generated_at' => $now->copy()->subMinute(),
        ]);

        // Statuses (seen by Maya through their direct chats).
        $statuses = app(StatusService::class);
        $this->at($now->copy()->subHours(1), fn () => $statuses->createText($this->people['lena'], 'Sunday pancakes are back 🥞 Who’s in?', '#e07a5f'));
        $this->at($now->copy()->subHours(3), fn () => $statuses->createText($this->people['sam'], 'First 10k done! 🏃', '#00734a'));
        $this->at($now->copy()->subHours(4), fn () => $statuses->createText($this->people['grace'], 'New plants for the balcony 🌿', '#3d9a8b'));
        $this->at($now->copy()->subHours(2), fn () => $statuses->createText($maya, 'Block party this Saturday ☀️', '#1B00D8'));

        // Profile cards for the demo user.
        $cards = app(ProfileCardService::class);
        $workCard = $cards->create($maya, [
            'type' => 'professional',
            'title' => 'Work',
            'slug' => 'maya-torres',
            'headline' => 'Product designer',
            'visibility' => 'public',
            'body' => [
                'company' => 'Fernhill Studio',
                'role' => 'Senior product designer',
                'location' => 'Brookside',
                'skills' => 'UX research, prototyping, design systems',
                'about' => 'I design calm, simple apps. Happy to chat about mentoring.',
            ],
        ]);
        $cards->create($maya, [
            'type' => 'custom',
            'title' => 'Running buddy',
            'headline' => 'Easy 5k on weekend mornings',
            'visibility' => 'public',
            'body' => ['details' => 'Usually Saturdays at 7 along the river path. All paces welcome.'],
        ]);

        // Discover: Around Me groups and business listings (all fictional).
        foreach ([
            ['Brookside Running Club', 'Easy group runs three times a week. All paces welcome.', 214],
            ['Maple Street Neighbors', 'Updates, swaps and events for Maple Street.', 86],
            ['Community Garden Volunteers', 'Weekend planting, watering rota and seed swaps.', 57],
            ['Board Game Night', 'Thursday evenings at the library hall. Bring a game or learn one.', 41],
        ] as $index => [$name, $description, $members]) {
            CommunityGroup::query()->create([
                'owner_user_id' => $this->people['jonah']->id,
                'name' => $name,
                'description' => $description,
                'privacy' => 'public',
                'address' => (12 + $index * 7).' Market Lane, Brookside',
                'city' => 'Brookside',
                'state' => 'CA',
                'google_place_id' => 'demo-place-'.($index + 1),
                'show_in_around_me' => true,
                'member_count' => $members,
            ]);
        }

        foreach ([
            ['Sunrise Bakery', 'bakery', 'Sourdough, pastries and good coffee from 7am.'],
            ['Northside Bike Repair', 'sporting_goods', 'Tune-ups, flat fixes and used bikes.'],
            ['Little Fern Florist', 'florist', 'Seasonal bouquets and potted plants.'],
        ] as $index => [$name, $category, $description]) {
            BusinessListing::query()->create([
                'owner_user_id' => $this->people['marco']->id,
                'submitted_by_user_id' => $this->people['marco']->id,
                'slug' => 'demo-'.str($name)->slug(),
                'name' => $name,
                'category' => $category,
                'description' => $description,
                'address' => (40 + $index * 3).' Harbor Road, Brookside',
                'status' => 'approved',
                'verification_status' => 'none',
                'submitted_at' => $now,
                'reviewed_at' => $now,
            ]);
        }

        $token = app(DeviceTokenService::class)->issue($maya)->plainTextToken;
        Storage::disk('local')->put('store-demo/session.json', json_encode([
            'deviceToken' => $token,
            'account' => $maya->toAccountSwitcherPayload(),
            'now' => $now->toIso8601String(),
            'profileCardSlug' => $workCard->slug,
        ], JSON_PRETTY_PRINT));

        Carbon::setTestNow();
    }

    private function person(string $username, string $name, string $email, ?string $bio = null): User
    {
        $now = Carbon::now()->subMonths(2);

        $user = User::query()->create([
            'name' => $name,
            'username' => $username,
            'email' => $email,
            'bio' => $bio,
            'password' => str()->random(40),
            'language' => 'en',
            'discoverable' => true,
            'onboarding_completed_at' => $now,
            'primary_login_channel' => 'email',
            'profile_mode' => 'personal',
            'terms_accepted_at' => $now,
            'ai_features_enabled' => true,
            'ai_consent_decided_at' => $now,
            'ai_consent_version' => 1,
            'ai_consent_version_agreed_at' => $now,
        ]);
        $user->forceFill(['email_verified_at' => $now])->save();

        return $user;
    }

    /** @param list<string> $members */
    private function group(string $name, array $members): Conversation
    {
        $conversation = Conversation::query()->create([
            'type' => ConversationType::GROUP,
            'name' => $name,
            'created_by_user_id' => $this->people[$members[0]]->id,
        ]);
        foreach ($members as $key) {
            ConversationParticipant::query()->create([
                'conversation_id' => $conversation->id,
                'user_id' => $this->people[$key]->id,
            ]);
        }

        return $conversation;
    }

    private function dm(string $other): Conversation
    {
        $conversation = Conversation::query()->create(['type' => ConversationType::DM]);
        foreach (['maya', $other] as $key) {
            ConversationParticipant::query()->create([
                'conversation_id' => $conversation->id,
                'user_id' => $this->people[$key]->id,
            ]);
        }

        return $conversation;
    }

    private function text(Conversation $conversation, string $from, string $body, Carbon $at): void
    {
        $this->at($at, function () use ($conversation, $from, $body, $at) {
            $sender = $this->people[$from];
            Message::query()->create([
                'conversation_id' => $conversation->id,
                'sender_user_id' => $sender->id,
                'type' => MessageType::TEXT,
                'body' => $body,
                'delivered_at' => $at,
            ]);
            $conversation->forceFill([
                'last_message_body' => $body,
                'last_message_at' => $at,
                'last_message_sender_user_id' => $sender->id,
            ])->save();
        });
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function at(Carbon $at, callable $callback): mixed
    {
        Carbon::setTestNow($at);
        try {
            return $callback();
        } finally {
            Carbon::setTestNow();
        }
    }

    private function unread(Conversation $conversation, int $count): void
    {
        $maya = $this->people['maya'];
        $newest = Message::query()->where('conversation_id', $conversation->id)->orderByDesc('sequence')->first();
        ConversationParticipant::query()
            ->where('conversation_id', $conversation->id)
            ->update(['unread_count' => 0, 'last_read_at' => $newest?->created_at]);
        if ($count > 0) {
            $cutoff = Message::query()->where('conversation_id', $conversation->id)
                ->orderByDesc('sequence')->skip($count)->first();
            ConversationParticipant::query()
                ->where('conversation_id', $conversation->id)
                ->where('user_id', $maya->id)
                ->update(['unread_count' => $count, 'last_read_at' => $cutoff?->created_at]);
        }
    }

    private function markOwnMessagesRead(): void
    {
        DB::table('messages')
            ->where('sender_user_id', $this->people['maya']->id)
            ->update(['read_at' => DB::raw('created_at'), 'delivered_at' => DB::raw('created_at')]);
    }

    /**
     * @param  list<string>  $attention
     * @param  list<array{when: string, what: string}>  $plans
     */
    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $items  [kind, reason, text of the message it points at] (4-05)
     */
    private function catchUp(Conversation $conversation, string $priority, string $summary, array $attention, array $plans, Carbon $now, array $items = []): void
    {
        $newest = Message::query()->where('conversation_id', $conversation->id)->orderByDesc('sequence')->first();
        $briefItems = [];
        foreach ($items as [$kind, $reason, $text]) {
            $message = Message::query()->where('conversation_id', $conversation->id)->where('body', 'like', '%'.$text.'%')->first();
            if ($message) {
                $briefItems[] = ['kind' => $kind, 'reason' => $reason, 'messageId' => (int) $message->id];
            }
        }
        CatchUpBrief::query()->create([
            'items' => $briefItems !== [] ? $briefItems : null,
            'user_id' => $this->people['maya']->id,
            'conversation_id' => $conversation->id,
            'summary' => $summary,
            // Older builds read the same items as attention lines.
            'attention' => $briefItems !== [] ? array_column($briefItems, 'reason') : $attention,
            'plans' => $plans,
            'priority' => $priority,
            'source_message_id' => $newest?->id,
            'source_created_at' => $newest?->created_at,
            'generated_at' => $now->copy()->subMinutes(2),
        ]);
    }
}
