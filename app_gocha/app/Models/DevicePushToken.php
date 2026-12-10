<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Where to push for one account on one device (docs/design/push.md).
 */
class DevicePushToken extends Model
{
    public const PLATFORM_IOS = 'ios';

    public const PLATFORM_ANDROID = 'android';

    public const PLATFORM_WEB = 'web';

    protected $fillable = [
        'user_id',
        'personal_access_token_id',
        'device_id',
        'platform',
        'token',
        'token_hash',
        'app_version',
        'last_seen_at',
    ];

    protected $hidden = [
        'token',
        'token_hash',
    ];

    protected $casts = [
        'last_seen_at' => 'datetime',
    ];

    /** @return list<string> */
    public static function platforms(): array
    {
        return [self::PLATFORM_IOS, self::PLATFORM_ANDROID, self::PLATFORM_WEB];
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
