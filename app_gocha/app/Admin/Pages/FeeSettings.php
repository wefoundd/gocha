<?php

namespace App\Admin\Pages;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Gocha's fee for the admin fee page (3-17), on the 3-14 design
 * (docs/design/payments-stripe.md sections 2.3 and 15): `platform_fee_settings`
 * is a history, the newest row is current, before any row the config default
 * applies, and a change is a new row. Orders copy `fee_bps` at creation, so a
 * change only reaches orders created after it.
 *
 * When 3-14's own service exists (PR #104 merged) every read and change goes
 * through it, so the admin page and `PUT /api/admin/payments/fee` share one
 * rule. Before that the same rule is applied here on the table directly.
 */
class FeeSettings
{
    private const SERVICE = 'App\\Services\\Payments\\PlatformFeeSettings';

    public function available(): bool
    {
        return PaymentTables::exist(PaymentTables::FEES);
    }

    public function maxFeeBps(): int
    {
        return (int) config('payments.max_fee_bps', 1000);
    }

    /**
     * @return array{feeBps: int, refundReturnsFee: bool, since: ?Carbon, isDefault: bool}
     */
    public function current(): array
    {
        $row = DB::table('platform_fee_settings')->orderByDesc('id')->first();

        if (class_exists(self::SERVICE)) {
            $current = app(self::SERVICE)->current();
        } else {
            $current = [
                'feeBps' => $row ? (int) $row->fee_bps : (int) config('payments.default_fee_bps', 100),
                'refundReturnsFee' => $row ? (bool) $row->refund_returns_fee : (bool) config('payments.default_refund_returns_fee', true),
            ];
        }

        return [
            'feeBps' => (int) $current['feeBps'],
            'refundReturnsFee' => (bool) $current['refundReturnsFee'],
            'since' => $row ? Carbon::parse($row->effective_at) : null,
            'isDefault' => $row === null,
        ];
    }

    /** A new history row. Returns its id. */
    public function change(int $feeBps, bool $refundReturnsFee, User $admin): int
    {
        if ($feeBps < 0 || $feeBps > $this->maxFeeBps()) {
            throw new InvalidArgumentException('Fee out of range.');
        }

        if (class_exists(self::SERVICE)) {
            return (int) app(self::SERVICE)->change($feeBps, $refundReturnsFee, $admin)->getKey();
        }

        return (int) DB::table('platform_fee_settings')->insertGetId([
            'fee_bps' => $feeBps,
            'refund_returns_fee' => $refundReturnsFee,
            'changed_by_user_id' => $admin->id,
            'effective_at' => now(),
            'created_at' => now(),
        ]);
    }

    public function history(int $perPage = 50): \Illuminate\Contracts\Pagination\Paginator
    {
        return DB::table('platform_fee_settings')
            ->leftJoin('users', 'users.id', '=', 'platform_fee_settings.changed_by_user_id')
            ->select('platform_fee_settings.*', 'users.email as changed_by_email', 'users.username as changed_by_username')
            ->orderByDesc('platform_fee_settings.id')
            ->simplePaginate($perPage)
            ->withQueryString();
    }

    /** "1.00%" from basis points. */
    public static function percent(int $bps): string
    {
        return number_format($bps / 100, 2).'%';
    }
}
