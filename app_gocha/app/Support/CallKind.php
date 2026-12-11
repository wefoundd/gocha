<?php

namespace App\Support;

final class CallKind
{
    public const AUDIO = 'audio';

    public const VIDEO = 'video';

    /** @return list<string> */
    public static function all(): array
    {
        return [self::AUDIO, self::VIDEO];
    }
}
