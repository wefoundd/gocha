<?php

namespace App\Services\Chat;

use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\User;
use App\Models\UserBlock;
use App\Support\MessagePreview;
use App\Support\MessageType;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class ChatMediaMessageService
{
    private const FILE_NAME_MAX = 120;

    public function __construct(
        private readonly ChatMediaStorage $storage,
        private readonly VoiceTranscoder $transcoder,
    ) {}

    public function createImage(
        Conversation $conversation,
        User $sender,
        UploadedFile $image,
        ?string $caption = null,
    ): Message {
        $path = $this->storage->storeUpload($image, (int) $sender->id);

        return $this->createMessage($conversation, $sender, MessageType::IMAGE, $caption, [
            'mediaPath' => $path,
            'fileName' => $image->getClientOriginalName(),
            'mimeType' => $image->getMimeType() ?: $image->getClientMimeType(),
        ]);
    }

    /**
     * @param  array{extension: string, mimeType: string}  $detected  from ChatUploadInspector::inspectVoice
     */
    public function createVoice(
        Conversation $conversation,
        User $sender,
        UploadedFile $recording,
        array $detected,
        int $durationSec,
    ): Message {
        $userId = (int) $sender->id;
        $extension = $detected['extension'];
        $mimeType = $detected['mimeType'];
        $localPath = (string) $recording->getRealPath();

        // Only the browser formats need converting; phones already send AAC .m4a.
        // The detected extension is also the container name: webm or ogg.
        $converted = $extension === 'm4a' ? null : $this->transcoder->toM4a($localPath, $extension);
        try {
            if ($converted !== null) {
                $extension = 'm4a';
                $mimeType = 'audio/mp4';
            }
            $source = $converted ?? $localPath;
            $size = (int) filesize($source);
            $path = $this->storage->storeLocalFile($source, $userId, $extension);
        } finally {
            if ($converted !== null) {
                @unlink($converted);
            }
        }

        return $this->createMessage($conversation, $sender, MessageType::VOICE, null, [
            'mediaPath' => $path,
            'fileName' => 'voice-message.'.$extension,
            'mimeType' => $mimeType,
            'fileSize' => $size,
            'durationSec' => $durationSec,
        ]);
    }

    /**
     * @param  array{extension: string, mimeType: string}  $detected  from ChatUploadInspector::inspectFile
     */
    public function createFile(
        Conversation $conversation,
        User $sender,
        UploadedFile $file,
        array $detected,
        ?string $caption = null,
    ): Message {
        $path = $this->storage->storeLocalFile((string) $file->getRealPath(), (int) $sender->id, $detected['extension']);

        return $this->createMessage($conversation, $sender, MessageType::FILE, $caption, [
            'mediaPath' => $path,
            'fileName' => self::safeFileName($file->getClientOriginalName(), $detected['extension']),
            'mimeType' => $detected['mimeType'],
            'fileSize' => (int) $file->getSize(),
        ]);
    }

    /** The name shown in the chat: no folders, no control characters, bounded length. */
    public static function safeFileName(string $name, string $extension): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', '', $name));
        if ($name === '' || $name === '.' || $name === '..') {
            return 'file.'.$extension;
        }
        if (mb_strlen($name) > self::FILE_NAME_MAX) {
            $stem = pathinfo($name, PATHINFO_FILENAME);
            $name = mb_substr($stem, 0, self::FILE_NAME_MAX - mb_strlen($extension) - 1).'.'.$extension;
        }

        return $name;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function createMessage(
        Conversation $conversation,
        User $sender,
        string $type,
        ?string $caption,
        array $metadata,
    ): Message {
        $caption = $caption !== null ? trim($caption) : '';

        return DB::transaction(function () use ($conversation, $sender, $type, $caption, $metadata) {
            $message = Message::query()->create([
                'conversation_id' => $conversation->id,
                'sender_user_id' => $sender->id,
                'type' => $type,
                'body' => $caption,
                'metadata' => $metadata,
            ]);

            $conversation->forceFill([
                'last_message_body' => MessagePreview::for($message),
                'last_message_at' => $message->created_at,
                'last_message_sender_user_id' => $sender->id,
            ])->save();

            if (! $conversation->isBroadcast()) {
                ConversationParticipant::query()
                    ->where('conversation_id', $conversation->id)
                    ->where('user_id', '!=', $sender->id)
                    // Blocked people (either direction) do not get unread bumps.
                    ->whereNotIn('user_id', UserBlock::hiddenUserIdsFor((int) $sender->id))
                    ->increment('unread_count');
            }

            ConversationParticipant::query()
                ->where('conversation_id', $conversation->id)
                ->where('user_id', $sender->id)
                ->update([
                    'last_read_at' => $message->created_at,
                    'unread_count' => 0,
                ]);

            return $message->fresh(['sender']);
        });
    }
}
