<?php

namespace App\Services\Ai\Retrieval;

use App\Models\Message;
use App\Models\MessageTranscript;
use App\Support\MessageType;

/**
 * What a message offers the retrieval index (docs/design/ai-retrieval.md
 * section 3). The indexer embeds these texts; the search reads them again to
 * cut a snippet and to notice that a source changed since it was indexed.
 * The index itself keeps no text.
 */
final class RetrievalSources
{
    /** The message text: a chat message, a caption, a post's title. */
    public const BODY = 'body';

    /** The name of a shared file. */
    public const FILE_NAME = 'file_name';

    /** The transcript of a voice note (2-08), when one was made. */
    public const TRANSCRIPT = 'transcript';

    /** Reserved: the extracted text of a shared document. Nothing extracts it yet. */
    public const DOCUMENT = 'document';

    /** @return list<string> */
    public static function indexableTypes(): array
    {
        return [
            MessageType::TEXT, MessageType::IMAGE, MessageType::VOICE, MessageType::FILE,
            MessageType::OFFER, MessageType::POLL, MessageType::RSVP, MessageType::RIDE,
        ];
    }

    /**
     * The sources messages of these types can have, for the vector store's
     * filter: every indexable type has a body; only files have a file name and
     * only voice notes a transcript. The exact type is checked on the message.
     *
     * @param  list<string>  $types
     * @return list<string>
     */
    public static function sourcesFor(array $types): array
    {
        $types = array_values(array_intersect($types, self::indexableTypes()));
        if ($types === []) {
            return [];
        }

        $sources = [self::BODY];
        if (in_array(MessageType::FILE, $types, true)) {
            $sources[] = self::FILE_NAME;
        }
        if (in_array(MessageType::VOICE, $types, true)) {
            $sources[] = self::TRANSCRIPT;
        }

        return $sources;
    }

    /**
     * Every source text of the message, longest allowed length applied.
     * `$message->transcript` is used when loaded (null = none).
     *
     * @return array<string, string> source => text
     */
    public static function textsOf(Message $message): array
    {
        // 4-10: an automated business reply is not the owner's words; it is not indexed under them.
        if ($message->deleted_at !== null || $message->sender_kind !== null || ! in_array((string) $message->type, self::indexableTypes(), true)) {
            return [];
        }

        $max = max(100, (int) config('gocha.ai_retrieval.chunk.max_source_chars', 20_000));
        $texts = [];

        $body = (string) $message->body;
        if (trim($body) !== '') {
            $texts[self::BODY] = mb_substr($body, 0, $max);
        }

        if ((string) $message->type === MessageType::FILE) {
            $name = is_array($message->metadata) ? ($message->metadata['fileName'] ?? null) : null;
            if (is_string($name) && trim($name) !== '') {
                $texts[self::FILE_NAME] = mb_substr($name, 0, 255);
            }
        }

        if ((string) $message->type === MessageType::VOICE) {
            $transcript = $message->relationLoaded('transcript') ? $message->transcript : $message->transcript()->first();
            if ($transcript instanceof MessageTranscript && $transcript->status === MessageTranscript::DONE) {
                $text = (string) $transcript->text;
                if (trim($text) !== '') {
                    $texts[self::TRANSCRIPT] = mb_substr($text, 0, $max);
                }
            }
        }

        return $texts;
    }

    /**
     * Tells an unchanged source from an edited one. Keyed with the app key, so
     * the stored value cannot be used to test guesses of a short message.
     */
    public static function hash(string $text): string
    {
        return hash_hmac('sha256', $text, 'ai-retrieval|'.(string) config('app.key'));
    }
}
