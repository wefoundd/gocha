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

    /** Keys whose values never reach the log. */
    private const SECRET_KEY = '/pass(word|phrase)?|secret|token|recovery|totp|otp|^codes?$|api[_-]?key|private[_-]?key|authorization|cookie|signature|card[_-]?number|cvc|cvv|iban/i';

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

            if (is_string($key) && preg_match(self::SECRET_KEY, $key)) {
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
