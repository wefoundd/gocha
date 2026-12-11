<?php

namespace App\Support;

final class MessageType
{
    public const TEXT = 'text';

    public const EMOJI = 'emoji';

    public const OFFER = 'offer';

    public const POLL = 'poll';

    public const RSVP = 'rsvp';

    /** A community ride (2-06): origin, destination, date, time and seats; no payment. */
    public const RIDE = 'ride';

    public const IMAGE = 'image';

    public const VOICE = 'voice';

    public const FILE = 'file';

    /** A call-log entry the server writes when a call is over (1B-02). A client cannot send one. */
    public const CALL = 'call';

    /**
     * An order card (3-11). Written by the server when a customer places an
     * order in a business chat (CommerceCards); a client cannot send one.
     */
    public const ORDER = 'order';

    /** A reservation card (3-11), like ORDER. */
    public const RESERVATION = 'reservation';

    /** @return list<string> */
    public static function all(): array
    {
        return [
            self::TEXT, self::EMOJI, self::IMAGE, self::VOICE, self::FILE,
            self::OFFER, self::POLL, self::RSVP, self::RIDE, self::CALL,
            self::ORDER, self::RESERVATION,
        ];
    }

    /** @return list<string> */
    public static function interactive(): array
    {
        return [self::OFFER, self::POLL, self::RSVP, self::RIDE];
    }

    public static function isInteractive(string $type): bool
    {
        return in_array($type, self::interactive(), true);
    }

    /**
     * Order and reservation cards (3-11): business chats only, created through
     * the order API, drawn from the order row (not from a `post`).
     *
     * @return list<string>
     */
    public static function commerce(): array
    {
        return [self::ORDER, self::RESERVATION];
    }

    public static function isCommerce(string $type): bool
    {
        return in_array($type, self::commerce(), true);
    }

    /**
     * Types sent as one uploaded file in the `file` field.
     *
     * @return list<string>
     */
    public static function attachments(): array
    {
        return [self::VOICE, self::FILE];
    }

    public static function isAttachment(string $type): bool
    {
        return in_array($type, self::attachments(), true);
    }
}
