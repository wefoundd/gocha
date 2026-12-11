<?php

namespace App\Http\Controllers\Admin;

use App\Admin\AdminAudit;
use App\Admin\AdminPermission;
use App\Models\ContentReport;
use App\Models\DevicePushToken;
use App\Models\Order;
use App\Models\User;
use App\Services\Auth\UserDisableService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Users (3-17): look up by email, username, phone or id (support and admin);
 * disable and enable (admin only, UserDisableService).
 *
 * The pages read a fixed list of columns. Never shown: password hash,
 * remember token, any access or push token value, message content, or the
 * person's AI summaries.
 */
class UserController extends AdminController
{
    /** The only user columns the pages read. */
    private const COLUMNS = [
        'id', 'username', 'name', 'email', 'phone', 'language', 'primary_login_channel', 'profile_mode',
        'is_admin', 'user_verification_status', 'user_verified_at', 'onboarding_completed_at',
        'email_verified_at', 'phone_verified_at', 'created_at', 'disabled_at', 'disabled_by_user_id', 'disabled_reason',
    ];

    public function __construct(
        private readonly UserDisableService $disabler,
        private readonly AdminAudit $audit,
    ) {}

    public function index(Request $request): View
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:255']]);
        $q = trim((string) ($data['q'] ?? ''));
        $rows = null;

        if ($q !== '') {
            $query = User::query()->select(self::COLUMNS);

            if (ctype_digit($q)) {
                $query->whereKey((int) $q);
            } elseif (str_contains($q, '@') && ! str_starts_with($q, '@')) {
                $query->where('email', 'like', self::likePrefix(strtolower($q)));
            } elseif (str_starts_with($q, '+')) {
                $query->where('phone', 'like', self::likePrefix($q));
            } else {
                $query->where('username', 'like', self::likePrefix(ltrim($q, '@')));
            }

            $rows = $query->orderBy('id')->simplePaginate(50)->withQueryString();
        }

        return view('admin.users.index', ['rows' => $rows, 'q' => $q]);
    }

    public function show(Request $request, int|string $user): View
    {
        $person = User::query()->select(self::COLUMNS)->findOrFail($user);

        $tokens = $person->tokens()->selectRaw('count(*) as total, max(last_used_at) as last_used')->first();

        return view('admin.users.show', [
            'person' => $person,
            'targetAdmin' => $person->adminAccount()->first(['id', 'role', 'disabled_at']),
            'disabledBy' => $person->disabled_by_user_id ? User::query()->find($person->disabled_by_user_id, ['id', 'username', 'email']) : null,
            'tokenCount' => (int) ($tokens->total ?? 0),
            'tokenLastUsed' => $tokens->last_used ?? null,
            'pushDevices' => DevicePushToken::query()->where('user_id', $person->id)->count(),
            'businesses' => $person->ownedBusinessListings()->orderBy('id')->get(['id', 'name', 'slug', 'status']),
            'reportsAgainst' => ContentReport::query()->where('reported_user_id', $person->id)->count(),
            'openReportsAgainst' => ContentReport::query()->where('reported_user_id', $person->id)->where('status', ContentReport::STATUS_OPEN)->count(),
            'reportsFiled' => ContentReport::query()->where('reporter_user_id', $person->id)->count(),
            'ordersPlaced' => Order::query()->where('customer_user_id', $person->id)->count(),
            'canDisable' => $this->admin($request)->allows(AdminPermission::USERS_DISABLE),
        ]);
    }

    public function disable(Request $request, int|string $user): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        $person = User::query()->findOrFail($user);
        $by = $this->actingUser($request);

        $result = DB::transaction(function () use ($person, $by, $data) {
            $result = $this->disabler->disable($person, $by, $data['reason']);
            $this->audit->record('users.disabled', ['User', $person->id], ['disabled' => $result['changed'] ? false : true], [
                'disabled' => true,
                'reason' => $data['reason'],
                'sessions_revoked' => $result['tokensRevoked'],
                'admin_sign_in_disabled' => $result['adminSignInDisabled'],
                'changed' => $result['changed'],
            ]);

            return $result;
        });

        $adminNote = $result['adminSignInDisabled'] ? ' Their web admin sign-in was turned off too.' : '';

        return redirect()->route('admin.users.show', $person->id)->with('admin_notice', ($result['changed']
            ? 'User disabled. '.$result['tokensRevoked'].' sign-in token(s) revoked.'
            : 'This user was already disabled. Nothing changed.').$adminNote);
    }

    public function enable(Request $request, int|string $user): RedirectResponse
    {
        $person = User::query()->findOrFail($user);
        $by = $this->actingUser($request);

        $changed = DB::transaction(function () use ($person, $by) {
            // Refuses your own account (a disabled admin must not lift their own disable).
            $changed = $this->disabler->enable($person, $by);
            $this->audit->record('users.enabled', ['User', $person->id], ['disabled' => $changed], ['disabled' => false, 'changed' => $changed]);

            return $changed;
        });

        return redirect()->route('admin.users.show', $person->id)->with('admin_notice', $changed
            ? 'User enabled. They can sign in again with a code. A web admin sign-in they had stays off until it is turned on in Admins.'
            : 'This user was not disabled. Nothing changed.');
    }
}
