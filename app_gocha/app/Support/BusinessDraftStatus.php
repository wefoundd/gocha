<?php

namespace App\Support;

/** Status of an AI business draft run (3-05). */
final class BusinessDraftStatus
{
    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const DONE = 'done';

    public const FAILED = 'failed';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [self::QUEUED, self::RUNNING, self::DONE, self::FAILED];
    }

    /**
     * @return list<string>
     */
    public static function active(): array
    {
        return [self::QUEUED, self::RUNNING];
    }
}
