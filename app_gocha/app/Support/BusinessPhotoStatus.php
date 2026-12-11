<?php

namespace App\Support;

/** States of a business photo (3-07). Website imports pass through pending and importing. */
final class BusinessPhotoStatus
{
    public const PENDING = 'pending';

    public const IMPORTING = 'importing';

    public const READY = 'ready';

    public const FAILED = 'failed';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [self::PENDING, self::IMPORTING, self::READY, self::FAILED];
    }

    /**
     * Rows that hold a place in the gallery (ready, or still being imported).
     *
     * @return list<string>
     */
    public static function counted(): array
    {
        return [self::PENDING, self::IMPORTING, self::READY];
    }

    /**
     * @return list<string>
     */
    public static function active(): array
    {
        return [self::PENDING, self::IMPORTING];
    }
}
