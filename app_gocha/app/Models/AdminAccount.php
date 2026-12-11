<?php

namespace App\Models;

use App\Admin\AdminPermission;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * A sign-in for the web admin at /admin (docs/design/admin.md).
 *
 * Separate from users.password and from users.is_admin: the app signs in with
 * one-time codes, and is_admin stays the gate for /api/admin/*.
 */
class AdminAccount extends Authenticatable
{
    protected $fillable = [
        'user_id',
        'email',
        'role',
        'password',
    ];

    protected $hidden = [
        'password',
        'totp_secret',
        'recovery_codes',
    ];

    protected $casts = [
        'password' => 'hashed',
        'totp_secret' => 'encrypted',
        'recovery_codes' => 'array',
        'totp_confirmed_at' => 'datetime',
        'locked_until' => 'datetime',
        'password_changed_at' => 'datetime',
        'last_login_at' => 'datetime',
        'disabled_at' => 'datetime',
        'failed_attempts' => 'integer',
        'auth_version' => 'integer',
        'totp_last_step' => 'integer',
        'password_change_required' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** No "remember me": an admin session never outlives the browser. */
    public function getRememberTokenName()
    {
        return '';
    }

    /**
     * Off, an unknown role, or a Gocha user an admin disabled (3-17 review):
     * not active. AuthenticateAdmin checks this on every request, so a live
     * session ends at its next page. The user is read once per loaded model
     * (each admin request loads the account again).
     */
    public function isActive(): bool
    {
        if ($this->disabled_at !== null || ! in_array($this->role, AdminPermission::ROLES, true)) {
            return false;
        }

        $user = $this->user;

        return $user instanceof User && ! $user->isDisabled();
    }

    public function isLocked(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }

    public function hasTwoFactor(): bool
    {
        return $this->totp_confirmed_at !== null && ! empty($this->totp_secret);
    }

    public function allows(string $permission): bool
    {
        return $this->isActive() && AdminPermission::allows($this->role, $permission);
    }

    public function recoveryCodesLeft(): int
    {
        return count($this->recovery_codes ?? []);
    }
}
