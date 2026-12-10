<?php

namespace App\Console\Commands;

use App\Services\Chat\MessageSequencer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Repair for messages stored without a sequence (docs/design/realtime.md,
 * section 8): rows written by older code after a rollback, or during the
 * moment of a deploy before the migration ran. Safe to run at any time and
 * as often as needed; it does nothing when every message has a number.
 */
class MessagesResequenceCommand extends Command
{
    protected $signature = 'gocha:messages-resequence
        {--conversation= : Only this conversation id}
        {--dry-run : Report what would change without writing}';

    protected $description = 'Give messages without a sequence their place in each conversation.';

    public function handle(MessageSequencer $sequencer): int
    {
        if (! $sequencer->available()) {
            $this->error('The sequence columns do not exist yet. Run the migrations first.');

            return self::FAILURE;
        }

        $conversationId = $this->option('conversation');

        $unnumbered = DB::table('messages')
            ->whereNull('sequence')
            ->when($conversationId !== null, fn ($query) => $query->where('conversation_id', (int) $conversationId));

        $messages = (clone $unnumbered)->count();
        $conversations = (clone $unnumbered)->distinct()->count('conversation_id');

        if ($this->option('dry-run')) {
            $this->info("Dry run: {$messages} message(s) without a sequence in {$conversations} conversation(s).");

            return self::SUCCESS;
        }

        $result = $conversationId !== null
            ? ['conversations' => $conversations, 'messages' => $sequencer->resequence((int) $conversationId)]
            : $sequencer->resequenceAll();

        $this->info("Numbered {$result['messages']} message(s) in {$result['conversations']} conversation(s).");

        return self::SUCCESS;
    }
}
