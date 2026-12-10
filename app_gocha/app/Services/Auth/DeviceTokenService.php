<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Sanctum\NewAccessToken;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Device tokens (`device:<uuid>`) and their lifecycle: sliding expiry and
 * silent rotation for clients that opt in. See docs/design/auth-tokens.md.
 *
 * Nothing here may end a session that a client still depends on. A token is
 * only retired after its successor has been used, and tokens of clients that
 * do not send the capability header never expire at request time.
 */
class DeviceTokenService
{
    /** Sent as "1" by clients that understand expiry and rotation. */
    public const CAPABILITY_HEADER = 'X-Gocha-Token-Rotation';

    /** Response hint: the presented token should be rotated. */
    public const ROTATE_HINT_HEADER = 'X-Gocha-Token-Rotate';

    public function clientRotates(?Request $request): bool
    {
        return $request !== null && $request->headers->get(self::CAPABILITY_HEADER) === '1';
    }

    /**
     * Issues a device token. It gets a sliding expiry only when the request
     * comes from a rotation-capable client. `$replaces` marks the new token
     * as the successor of an existing one, which is retired once the new
     * token is first used (never before, so a lost response is harmless).
     */
    public function issue(User $user, ?Request $request = null, ?PersonalAccessToken $replaces = null): NewAccessToken
    {
        $this->prune($user);

        return $this->create($user, $this->clientRotates($request), $replaces);
    }

    /**
     * Returns the valid device token for a plain-text value, or null when it
     * is unknown, revoked, expired, or not a device token.
     */
    public function findValid(?string $plainTextToken): ?PersonalAccessToken
    {
        if (! $plainTextToken) {
            return null;
        }

        $accessToken = PersonalAccessToken::findToken($plainTextToken);
        if (! $accessToken || ! $this->isDeviceToken($accessToken)) {
            return null;
        }

        if ($accessToken->expires_at && $accessToken->expires_at->isPast()) {
            return null;
        }

        return $accessToken->tokenable instanceof User ? $accessToken : null;
    }

    /**
     * Resolves the user who owns a plain-text device token, or null when the
     * token is unknown, revoked, expired, or not a device token.
     */
    public function resolveUser(?string $plainTextToken): ?User
    {
        $accessToken = $this->findValid($plainTextToken);
        if (! $accessToken) {
            return null;
        }

        $this->recordUse($accessToken);

        return $accessToken->tokenable;
    }

    /**
     * Called for every successful authentication with a device token.
     * Confirms a pending successor (which retires its predecessor after the
     * grace period) and slides the expiry forward.
     */
    public function recordUse(PersonalAccessToken $accessToken): void
    {
        if (! $this->isDeviceToken($accessToken)) {
            return;
        }

        // A successor that was never used before: this is its confirmation.
        // `rotated_from_id` is kept so sign-out can still find the family.
        if ($accessToken->rotated_from_id !== null && $accessToken->last_used_at === null) {
            $now = now();

            // whereNull keeps a second, parallel first use from extending the grace.
            PersonalAccessToken::query()
                ->whereKey($accessToken->rotated_from_id)
                ->whereNull('rotated_at')
                ->update([
                    'rotated_at' => $now,
                    'expires_at' => $now->copy()->addMinutes($this->graceMinutes()),
                ]);

            // Successors of the same token that nobody used are not ours: a
            // lost response, or someone else holding the old token.
            PersonalAccessToken::query()
                ->where('rotated_from_id', $accessToken->rotated_from_id)
                ->whereKeyNot($accessToken->getKey())
                ->whereNull('last_used_at')
                ->delete();

            $accessToken->forceFill(['last_used_at' => $now])->save();
        }

        if ($accessToken->expires_at !== null && $accessToken->rotated_at === null) {
            $slidTo = now()->addDays($this->idleDays());

            // One write a day is enough for a window measured in months.
            if ($accessToken->expires_at->lt($slidTo->copy()->subDay())) {
                // Decided in the database, not from this (possibly stale)
                // model: a token retired by a parallel request must keep its
                // short grace expiry.
                PersonalAccessToken::query()
                    ->whereKey($accessToken->getKey())
                    ->whereNull('rotated_at')
                    ->whereNotNull('expires_at')
                    ->update(['expires_at' => $slidTo]);
            }
        }
    }

    /**
     * True when a rotation-capable client should replace this token: it is
     * grandfathered (no expiry) or older than the rotation age.
     */
    public function needsRotation(PersonalAccessToken $accessToken): bool
    {
        if (! $this->rotationEnabled()) {
            return false;
        }

        if (! $this->isDeviceToken($accessToken) || $accessToken->rotated_at !== null) {
            return false;
        }

        if ($accessToken->expires_at === null) {
            return true;
        }

        return $accessToken->created_at !== null
            && $accessToken->created_at->lte(now()->subDays($this->rotateAfterDays()));
    }

    /**
     * Issues the successor of a token that is due. The current token stays
     * fully valid until the successor is first used. Null when not due.
     *
     * A token has at most one unconfirmed successor from rotation: an earlier
     * one that was never used is replaced, so retries cannot pile up
     * credentials. (Clients rotate one at a time and only tokens they still
     * hold, so the replaced one is never a token in use.)
     */
    public function rotate(PersonalAccessToken $current): ?NewAccessToken
    {
        $user = $current->tokenable;
        if (! $user instanceof User || ! $this->needsRotation($current)) {
            return null;
        }

        PersonalAccessToken::query()
            ->where('rotated_from_id', $current->getKey())
            ->whereNull('last_used_at')
            ->delete();

        return $this->create($user, true, $current);
    }

    /**
     * Explicit sign-out: deletes the token, the token it replaced, and every
     * successor of either that nobody used yet (its own unused successors and
     * its unused siblings), so no unconfirmed credential outlives the sign-out.
     */
    public function revokeCurrent(?string $plainTextToken): void
    {
        if (! $plainTextToken) {
            return;
        }

        $token = explode('|', $plainTextToken, 2);
        if (count($token) !== 2) {
            return;
        }

        $accessToken = PersonalAccessToken::findToken($plainTextToken);
        if (! $accessToken) {
            return;
        }

        $family = array_values(array_filter([$accessToken->getKey(), $accessToken->rotated_from_id]));

        PersonalAccessToken::query()
            ->whereIn('rotated_from_id', $family)
            ->whereNull('last_used_at')
            ->delete();

        PersonalAccessToken::query()
            ->whereIn('id', $family)
            ->delete();
    }

    private function create(User $user, bool $expiring, ?PersonalAccessToken $replaces): NewAccessToken
    {
        $token = $user->createToken(
            'device:'.Str::uuid(),
            ['account:access'],
            $expiring ? now()->addDays($this->idleDays()) : null,
        );

        if ($replaces && $this->isDeviceToken($replaces) && $replaces->rotated_at === null) {
            $token->accessToken->forceFill(['rotated_from_id' => $replaces->getKey()])->save();
        }

        return $token;
    }

    /**
     * Housekeeping on issue. Expired tokens are already rejected; tokens
     * without an expiry go only when nobody used them for a long time (the
     * rule used to be "created over a year ago", which hit active devices).
     */
    private function prune(User $user): void
    {
        $user->tokens()
            ->where('name', 'like', 'device:%')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now()->subDay())
            ->delete();

        $unusedSince = now()->subDays($this->legacyPruneDays());

        $user->tokens()
            ->where('name', 'like', 'device:%')
            ->whereNull('expires_at')
            ->where(function ($query) use ($unusedSince) {
                $query->where('last_used_at', '<', $unusedSince)
                    ->orWhere(function ($query) use ($unusedSince) {
                        $query->whereNull('last_used_at')->where('created_at', '<', $unusedSince);
                    });
            })
            ->delete();
    }

    private function isDeviceToken(PersonalAccessToken $accessToken): bool
    {
        return str_starts_with((string) $accessToken->name, 'device:');
    }

    /** Server kill switch for rotation. Sliding expiry is not affected. */
    private function rotationEnabled(): bool
    {
        return (bool) config('gocha.auth.device_tokens.rotation_enabled', true);
    }

    private function idleDays(): int
    {
        return max(1, (int) config('gocha.auth.device_tokens.idle_days', 180));
    }

    private function rotateAfterDays(): int
    {
        return max(0, (int) config('gocha.auth.device_tokens.rotate_after_days', 14));
    }

    private function graceMinutes(): int
    {
        return max(1, (int) config('gocha.auth.device_tokens.grace_minutes', 10));
    }

    private function legacyPruneDays(): int
    {
        return max(1, (int) config('gocha.auth.device_tokens.legacy_prune_days', 365));
    }
}
