<?php

namespace App\Services\GochaAi\FindIt;

use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\User;
use App\Services\Ai\Output\OutputValidator;
use App\Services\Ai\Prompt\PromptBuilder;
use App\Services\Ai\Retrieval\RetrievalSearch;
use App\Services\Ai\Tools\AiTool;
use App\Services\Ai\Tools\ToolContext;
use App\Services\Ai\Tools\ToolMode;
use App\Services\Ai\Tools\ToolResult;
use App\Support\MessageType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * `find_messages` (4-08, docs/design/ai-pipeline.md section 16): the
 * read-only retrieval tool of Gocha AI chat. It runs through ToolRegistry, so
 * inside ToolSideEffectGuard.
 *
 * - It searches as the person in ToolContext only (RetrievalSearch: their
 *   memberships now, hits checked against `messages`, sender consent), and
 *   checks every result again with FindItResults (the shared read-time rule,
 *   plus only messages sent after their sender agreed while the owner's
 *   interim rule holds).
 * - Its arguments are model output: a query string, a name, two dates and a
 *   kind from a closed list. The name is matched only against people in the
 *   person's own chats; nothing can name a user id or a conversation.
 * - Each result carries a ref ("m12") set by this code. The answer may cite
 *   only refs a call returned (ToolTranscript, OutputValidator).
 *
 * One instance per turn: it remembers what it returned to the model.
 */
final class FindMessagesTool implements AiTool
{
    public const NAME = 'find_messages';

    public const KINDS = ['file', 'photo', 'voice', 'link'];

    /** The one note for a sender filter that found nothing, whether or not the name matched someone. */
    public const NOTHING_FROM_THAT_SENDER = 'no_matching_messages_from_that_sender';

    /** @var array<int, string> message id => the snippet the model was shown, every call of the turn */
    private array $returned = [];

    /** @var list<int> */
    private array $last = [];

    public function __construct(
        private readonly RetrievalSearch $search,
        private readonly FindItResults $results,
    ) {
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Search the user\'s own chats for a message, file, photo, voice note or link they or someone else sent. '
            .'Read-only: it returns matching messages with a ref, the chat, the sender, the date and a short text. '
            .'query: words to look for (a topic, a file name, a word from the message; for a file with no topic use its type, for example pdf). '
            .'sender: a name as the user said it, "me" for the user, or null. '
            .'sentAfter and sentBefore: dates as YYYY-MM-DD or null. kind: file, photo, voice, link or null.';
    }

    public function mode(): string
    {
        return ToolMode::READ_ONLY;
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'query' => ['type' => 'string', 'maxLength' => 200],
                'sender' => ['type' => ['string', 'null'], 'maxLength' => 80],
                'sentAfter' => ['type' => ['string', 'null'], 'maxLength' => 10],
                'sentBefore' => ['type' => ['string', 'null'], 'maxLength' => 10],
                'kind' => ['type' => ['string', 'null'], 'enum' => [...self::KINDS, null]],
            ],
            'required' => ['query', 'sender', 'sentAfter', 'sentBefore', 'kind'],
        ];
    }

    public function run(array $arguments, ToolContext $context): ToolResult
    {
        $this->last = [];
        $user = $context->user;
        $limit = max(1, min(25, (int) config('gocha.gocha_ai.find_it.tool_results', 8)));

        $query = trim((string) preg_replace('/\s+/u', ' ', (string) $arguments['query']));
        $kind = $arguments['kind'];
        if (mb_strlen($query) < 2) {
            $query = match ($kind) {
                'photo' => 'photo',
                'voice' => 'voice',
                'link' => 'http',
                default => 'file',
            };
        }

        $filters = ['limit' => 25, 'types' => $this->typesFor($kind)];

        $senders = null;
        if (is_string($arguments['sender']) && trim($arguments['sender']) !== '') {
            $senders = $this->senderIds($user, trim($arguments['sender']));
            if ($senders === []) {
                return ToolResult::data(['results' => [], 'note' => self::NOTHING_FROM_THAT_SENDER]);
            }
            if (count($senders) === 1) {
                $filters['senderUserId'] = $senders[0];
            }
        }

        $after = $this->date($arguments['sentAfter']);
        $before = $this->date($arguments['sentBefore']);
        if ($after !== null) {
            $filters['from'] = $after->startOfDay();
        }
        if ($before !== null) {
            $filters['to'] = $before->endOfDay();
        }

        $found = $this->search->search($user, $query, $filters);
        if ($found['mode'] === RetrievalSearch::NO_CONSENT || $found['mode'] === RetrievalSearch::OFF) {
            return ToolResult::failed('not_available');
        }

        $snippets = [];
        foreach ($found['results'] as $row) {
            if ($senders !== null && ! in_array((int) $row['senderUserId'], $senders, true)) {
                continue;
            }
            $snippets[(int) $row['messageId']] = (string) $row['snippet'];
        }

        $rows = [];
        foreach ($this->results->visible($user, array_keys($snippets), true) as $message) {
            if ($kind === 'link' && ! OutputValidator::containsUrl((string) $message->body)) {
                continue;
            }
            $rows[] = $this->row($user, $message, $snippets[(int) $message->id]);
            $this->last[] = (int) $message->id;
            $this->returned[(int) $message->id] = $snippets[(int) $message->id];
            if (count($rows) >= $limit) {
                break;
            }
        }

        // A name that matched someone but found nothing reads the same as a name that
        // matched nobody, so the tool does not tell who is in the asker's chats.
        if ($rows === [] && $senders !== null) {
            return ToolResult::data(['results' => [], 'note' => self::NOTHING_FROM_THAT_SENDER]);
        }

        return ToolResult::data(['results' => $rows]);
    }

    /**
     * The messages the last call returned to the model.
     *
     * @return list<int>
     */
    public function lastMessageIds(): array
    {
        return $this->last;
    }

    /**
     * Every message a call of this turn returned, first found first.
     *
     * @return list<int>
     */
    public function returnedMessageIds(): array
    {
        return array_keys($this->returned);
    }

    public function returnedSnippet(int $messageId): ?string
    {
        return $this->returned[$messageId] ?? null;
    }

    /**
     * What the model sees of one result. Names and text are other people's
     * words: ToolResult::forModel() cleans and JSON-encodes them. The
     * person's own messages are marked with a flag, not with a name.
     *
     * @return array<string, mixed>
     */
    private function row(User $user, Message $message, string $snippet): array
    {
        $own = (int) $message->sender_user_id === (int) $user->id;

        return [
            'ref' => PromptBuilder::messageReference((int) $message->id),
            'chat' => $message->conversation?->displayNameFor($user) ?? 'Conversation',
            'fromUser' => $own,
            'sender' => $own ? null : ($message->sender?->chatDisplayName() ?? 'Gocha user'),
            'kind' => match ((string) $message->type) {
                MessageType::FILE => 'file',
                MessageType::IMAGE => 'photo',
                MessageType::VOICE => 'voice',
                default => 'message',
            },
            'sentOn' => $message->created_at?->utc()->toDateString(),
            'text' => $snippet,
        ];
    }

    /**
     * @return list<string>|null
     */
    private function typesFor(?string $kind): ?array
    {
        return match ($kind) {
            'file' => [MessageType::FILE],
            'photo' => [MessageType::IMAGE],
            'voice' => [MessageType::VOICE],
            'link' => [MessageType::TEXT],
            default => null,
        };
    }

    /**
     * People in the person's own chats (where retrieval may search) whose
     * shown name contains the given name; the person for "me".
     *
     * Only what the asker is shown for that person counts (4-08 review, L1):
     * chatDisplayName() (the business name for a business profile) and the
     * public username. Never the private `name` behind a business profile,
     * so a name cannot be probed through the tool. The database query is a
     * wider pre-filter; the final match is made on the shown names here.
     *
     * @return list<int>
     */
    private function senderIds(User $user, string $name): array
    {
        $needle = mb_strtolower($name);
        if (in_array($needle, ['me', 'myself', 'i', 'user', 'the user'], true)) {
            return [(int) $user->id];
        }

        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $needle).'%';

        $candidates = User::query()
            ->with('activeBusinessListing')
            ->whereIn('id', ConversationParticipant::query()
                ->whereIn('conversation_id', $this->search->currentConversationIds($user))
                ->select('user_id'))
            ->where('id', '!=', $user->id)
            ->where(fn (Builder $any) => $any
                ->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("LOWER(username) LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("LOWER(business_chat_name) LIKE ? ESCAPE '!'", [$like])
                ->orWhereHas('activeBusinessListing', fn (Builder $listing) => $listing->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$like])))
            ->orderBy('id')
            ->limit(50)
            ->get();

        $ids = [];
        foreach ($candidates as $candidate) {
            $shown = [mb_strtolower($candidate->chatDisplayName()), mb_strtolower((string) $candidate->username)];
            foreach ($shown as $label) {
                if ($label !== '' && str_contains($label, $needle)) {
                    $ids[] = (int) $candidate->id;
                    break;
                }
            }
            if (count($ids) >= 6) {
                break;
            }
        }

        return $ids;
    }

    /** A YYYY-MM-DD date the model gave, within ten years back and a day ahead; otherwise ignored. */
    private function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts) !== 1
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC');
        if (! $date instanceof CarbonImmutable) {
            return null;
        }
        $today = CarbonImmutable::now('UTC')->startOfDay();

        return $date->lessThan($today->subYears(10)) || $date->greaterThan($today->addDay()) ? null : $date;
    }
}
