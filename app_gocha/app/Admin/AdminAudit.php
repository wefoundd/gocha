<?php

namespace App\Admin;

use App\Models\AdminAccount;
use App\Models\AdminAuditLog;
use App\Support\CorrelationId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Writes the admin audit log. Every admin action calls record(); the
 * AuditAdminMutations middleware writes a fallback row for any changing
 * request that did not, so no change goes unrecorded.
 */
class AdminAudit
{
    /** Request attribute set once a row was written for this request. */
    public const REQUEST_FLAG = 'admin.audit.recorded';

    private const REDACTED = '[redacted]';

    /**
     * Keys whose values never reach the log, matched on whole words of the key
     * (snake_case, kebab-case, camelCase and dots are split): `new_password`,
     * `totpSecret`, `X-Api-Key` and `recovery_codes` are redacted; `passport`,
     * `footprint` and `currency_code` are not.
     */
    private const SECRET_WORDS = [
        'password', 'passwords', 'passwd', 'passphrase', 'pass', 'pwd',
        'secret', 'secrets', 'token', 'tokens', 'otp', 'totp', 'mfa', 'recovery',
        'cookie', 'cookies', 'authorization', 'signature', 'apikey',
        'cardnumber', 'cvc', 'cvv', 'iban', 'pin',
    ];

    /** `key` / `keys` alone or after one of these (api_key, private-key, accessKey). */
    private const KEY_PREFIXES = ['api', 'private', 'access', 'secret', 'signing', 'encryption', 'app', 'webhook'];

    /** `code` / `codes` alone, or after one of these (verification_code, backupCodes); not currency_code. */
    private const CODE_PREFIXES = ['verification', 'auth', 'login', 'security', 'backup', 'reset', 'confirmation', 'access', 'sms', 'email', 'factor', 'one', 'time'];

    /** `number` only after `card`. */
    private const NUMBER_PREFIXES = ['card'];

    private const MAX_STRING = 300;

    private const MAX_KEYS = 60;

    private const MAX_DEPTH = 3;

    /**
     * @param  Model|array{0: string, 1: int|string|null}|null  $target  a model, or [type, id]
     * @param  array<string, mixed>|null  $before  what it was (only the fields that matter)
     * @param  array<string, mixed>|null  $after  what it is now
     */
    public function record(
        string $action,
        Model|array|null $target = null,
        ?array $before = null,
        ?array $after = null,
        ?AdminAccount $actor = null,
        ?string $actorLabel = null,
    ): AdminAuditLog {
        // A named system actor (artisan) is never mixed with a web request's admin.
        $request = $actorLabel === null ? $this->request() : null;
        $actor ??= $this->currentActor($request);

        [$targetType, $targetId] = $this->describeTarget($target);

        $row = AdminAuditLog::query()->create([
            'admin_account_id' => $actor?->getKey(),
            'actor_email' => $actor?->email ?? $actorLabel,
            'actor_role' => $actor?->role,
            'action' => Str::limit($action, 100, ''),
            'target_type' => $targetType,
            'target_id' => $targetId,
            'before' => $before === null ? null : self::sanitize($before),
            'after' => $after === null ? null : self::sanitize($after),
            'ip' => $request?->ip(),
            'user_agent' => $request ? Str::limit((string) $request->userAgent(), 500, '') : 'artisan',
            'correlation_id' => $request ? CorrelationId::current() : null,
            'created_at' => now(),
        ]);

        $request?->attributes->set(self::REQUEST_FLAG, true);

        return $row;
    }

    public function recordedFor(Request $request): bool
    {
        return (bool) $request->attributes->get(self::REQUEST_FLAG, false);
    }

    /**
     * Drops secrets and keeps the summary small. Public so tests and pages
     * can check what would be stored.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function sanitize(array $data, int $depth = 0): array
    {
        $clean = [];

        foreach ($data as $key => $value) {
            if (count($clean) >= self::MAX_KEYS) {
                $clean['…'] = 'truncated';
                break;
            }

            if (is_string($key) && self::isSecretKey($key)) {
                $clean[$key] = self::REDACTED;

                continue;
            }

            if ($value instanceof \DateTimeInterface) {
                $value = $value->format(DATE_ATOM);
            } elseif ($value instanceof \BackedEnum) {
                $value = $value->value;
            } elseif ($value instanceof \Stringable) {
                $value = (string) $value;
            }

            if (is_array($value)) {
                $clean[$key] = $depth + 1 >= self::MAX_DEPTH ? '[nested]' : self::sanitize($value, $depth + 1);
            } elseif (is_string($value)) {
                $clean[$key] = Str::limit($value, self::MAX_STRING);
            } elseif (is_scalar($value) || $value === null) {
                $clean[$key] = $value;
            } else {
                $clean[$key] = '['.get_debug_type($value).']';
            }
        }

        return $clean;
    }

    /** True when a key names a secret (whole words only, see SECRET_WORDS). */
    public static function isSecretKey(string $key): bool
    {
        $spaced = (string) preg_replace('/([a-z0-9])([A-Z])/', '$1 $2', $key);
        $words = preg_split('/[^a-z0-9]+/', strtolower($spaced), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        foreach ($words as $index => $word) {
            if (in_array($word, self::SECRET_WORDS, true)) {
                return true;
            }

            $previous = $words[$index - 1] ?? null;
            $prefixes = match ($word) {
                'key', 'keys' => self::KEY_PREFIXES,
                'code', 'codes' => self::CODE_PREFIXES,
                'number' => self::NUMBER_PREFIXES,
                default => null,
            };
            if ($prefixes === null) {
                continue;
            }
            if (count($words) === 1 && $word !== 'number') {
                return true;
            }
            if ($previous !== null && in_array($previous, $prefixes, true)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{0: ?string, 1: ?string} */
    private function describeTarget(Model|array|null $target): array
    {
        if ($target instanceof Model) {
            return [class_basename($target), $target->getKey() === null ? null : (string) $target->getKey()];
        }

        if (is_array($target)) {
            return [
                isset($target[0]) ? Str::limit((string) $target[0], 100, '') : null,
                isset($target[1]) ? Str::limit((string) $target[1], 64, '') : null,
            ];
        }

        return [null, null];
    }

    private function request(): ?Request
    {
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return null;
        }

        $request = app()->bound('request') ? app('request') : null;

        // In tests a console command runs with the last (or an empty) request bound.
        return $request instanceof Request && $request->route() !== null ? $request : null;
    }

    private function currentActor(?Request $request): ?AdminAccount
    {
        if (! $request) {
            return null;
        }

        $user = auth('admin')->user();

        return $user instanceof AdminAccount ? $user : null;
    }
}
