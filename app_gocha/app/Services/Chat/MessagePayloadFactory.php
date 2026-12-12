<?php

namespace App\Services\Chat;

use App\Models\Message;
use App\Models\User;
use App\Services\Calls\CallLog;
use App\Services\Chat\Cards\StructuredCardFactory;
use App\Services\Locale\MessageTranslationService;
use App\Services\Locale\TranslationBudget;
use App\Support\MessagePreview;
use App\Support\MessageType;

/**
 * The message object the API returns, built for one viewer. The realtime
 * events send the same object, so the app has one shape to handle.
 */
class MessagePayloadFactory
{
    public function __construct(
        private readonly MessageTranslationService $translations,
        private readonly GroupPostService $groupPosts,
        private readonly ChatMediaStorage $media,
        private readonly StructuredCardFactory $cards,
        private readonly VoiceTranscriptionService $transcripts,
    ) {}

    /**
     * @param  bool  $cachedTranslationOnly  true for realtime events: never opens an OpenAI call.
     * @return array<string, mixed>
     */
    public function make(
        Message $message,
        User $viewer,
        ?TranslationBudget $budget = null,
        bool $cachedTranslationOnly = false,
    ): array {
        $senderUserId = (int) $message->sender_user_id;
        $translated = $this->translate($message, $viewer, $budget, $cachedTranslationOnly);
        $sender = $message->relationLoaded('sender') ? $message->sender : $message->sender()->first();
        $senderName = $sender?->chatDisplayName() ?? 'Gocha user';
        $post = $this->groupPosts->payload($message, $viewer);

        return [
            'id' => (string) $message->id,
            'sequence' => $message->sequence !== null ? (int) $message->sequence : null,
            'type' => $message->type,
            'text' => $translated['text'],
            'originalText' => $translated['originalText'],
            'isTranslated' => $translated['isTranslated'],
            'sourceLanguage' => $translated['sourceLanguage'],
            'sentAt' => $message->created_at?->toIso8601String(),
            'senderUserId' => $senderUserId,
            'senderName' => $senderName,
            'senderAvatarLabel' => self::avatarLabel($senderName),
            'isOutgoing' => $senderUserId === (int) $viewer->id,
            'status' => $this->receiptStatus($message, $viewer),
            'post' => $post,
            ...$this->cardPayload($message, $viewer, $post),
            ...$this->mediaPayload($message),
            ...$this->transcriptPayload($message, $viewer),
            ...$this->callPayload($message),
            ...$this->automatedPayload($message),
        ];
    }

    /**
     * 4-10: a message the business assistant wrote. Marked in data (`automated`,
     * `senderKind`) and attributed to the business, never to the owner as a
     * person; both sides show an "Automated reply" badge. Other messages get no
     * keys (shipped builds see the same shape). Reads only the row: no query.
     *
     * @return array<string, mixed>
     */
    private function automatedPayload(Message $message): array
    {
        if ($message->sender_kind === null) {
            return [];
        }

        $metadata = is_array($message->metadata) ? $message->metadata : [];
        $business = trim((string) ($metadata['assistant']['businessName'] ?? ''));
        $name = $business !== '' ? $business : 'Business';

        return [
            'automated' => true,
            'senderKind' => (string) $message->sender_kind,
            'senderName' => $name,
            'senderAvatarLabel' => self::avatarLabel($name),
        ];
    }

    /**
     * The structured card (2-02, docs/design/structured-card.md), resolved for
     * this viewer. Additive: `post` keeps every field shipped builds read, and
     * types without a presenter get no `card` key at all.
     *
     * @param  array<string, mixed>  $post
     * @return array<string, mixed>
     */
    private function cardPayload(Message $message, User $viewer, array $post): array
    {
        $card = $this->cards->make($message, $viewer, $post);

        return $card !== null ? ['card' => $card] : [];
    }

    /**
     * Call-log entries (1B-02) have no text of their own. `text` gets a plain
     * label so builds that do not know the type still show something, and
     * `call` holds what newer builds draw from. Other types are unchanged.
     *
     * @return array<string, mixed>
     */
    private function callPayload(Message $message): array
    {
        if ((string) $message->type !== MessageType::CALL) {
            return [];
        }

        $label = MessagePreview::for($message);

        return [
            'text' => $label,
            'originalText' => $label,
            'isTranslated' => false,
            'call' => CallLog::payload($message),
        ];
    }

    /**
     * Voice notes only (2-08): `transcript` {status, text, originalText,
     * isTranslated, language}, or null when the note was never transcribed.
     * Additive; builds that do not know it ignore it.
     *
     * @return array<string, mixed>
     */
    private function transcriptPayload(Message $message, User $viewer): array
    {
        if ((string) $message->type !== MessageType::VOICE) {
            return [];
        }

        return ['transcript' => $this->transcripts->payload($message, $viewer)];
    }

    public static function avatarLabel(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $initials = '';
        foreach (array_slice($parts, 0, 2) as $part) {
            $initials .= strtoupper(substr($part, 0, 1));
        }

        return $initials !== '' ? $initials : 'G';
    }

    /**
     * @return array{text: string, originalText: string, isTranslated: bool, sourceLanguage: string|null}
     */
    private function translate(Message $message, User $viewer, ?TranslationBudget $budget, bool $cachedOnly): array
    {
        if (! $cachedOnly) {
            return $this->translations->decorate($message, $viewer, $budget);
        }

        // decorate() returns the original text for these without any remote call.
        if (
            (int) $message->sender_user_id === (int) $viewer->id
            || MessageType::isInteractive((string) $message->type)
            || MessageType::isCommerce((string) $message->type)
        ) {
            return $this->translations->decorate($message, $viewer, $budget);
        }

        return $this->translations->decorateCached($message, $viewer);
    }

    /**
     * Media fields. Images keep the three fields shipped builds read; voice and
     * file add `fileSize` (bytes) and voice adds `durationSec`.
     *
     * @return array<string, mixed>
     */
    private function mediaPayload(Message $message): array
    {
        $type = (string) $message->type;
        if ($type !== MessageType::IMAGE && ! MessageType::isAttachment($type)) {
            return [];
        }

        $metadata = is_array($message->metadata) ? $message->metadata : [];
        $mediaPath = is_string($metadata['mediaPath'] ?? null) ? $metadata['mediaPath'] : null;

        $fileName = is_string($metadata['fileName'] ?? null) ? $metadata['fileName'] : null;

        $payload = [
            // A signed URL (1A-16). Documents download; images and voice notes play inline.
            'mediaUrl' => $this->media->url(
                $mediaPath,
                $type === MessageType::FILE ? ($fileName ?? basename((string) $mediaPath)) : null,
            ),
            'fileName' => $fileName,
            'mimeType' => is_string($metadata['mimeType'] ?? null) ? $metadata['mimeType'] : null,
        ];

        if (MessageType::isAttachment($type)) {
            $payload['fileSize'] = is_numeric($metadata['fileSize'] ?? null) ? (int) $metadata['fileSize'] : null;
        }
        if ($type === MessageType::VOICE) {
            $payload['durationSec'] = is_numeric($metadata['durationSec'] ?? null) ? (int) $metadata['durationSec'] : null;
        }

        return $payload;
    }

    private function receiptStatus(Message $message, User $viewer): string
    {
        // Someone with read receipts off does not see other people's either (1A-11).
        if ($message->read_at) {
            return $viewer->sendsReadReceipts() ? 'read' : 'delivered';
        }

        if ($message->delivered_at) {
            return 'delivered';
        }

        return 'sent';
    }
}
