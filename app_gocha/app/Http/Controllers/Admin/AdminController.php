<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminAccount;
use App\Models\User;
use Illuminate\Http\Request;

/** Base class of every /admin page controller. */
abstract class AdminController extends Controller
{
    /** The signed-in admin (set by the `admin.panel` middleware). */
    protected function admin(Request $request): AdminAccount
    {
        $account = $request->user();
        abort_unless($account instanceof AdminAccount, 403);

        return $account;
    }

    /**
     * The signed-in admin's Gocha user, for columns such as
     * `reviewed_by_user_id` and for the services the API admin also uses.
     */
    protected function actingUser(Request $request): User
    {
        $user = $this->admin($request)->user;
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /** `%` and `\` dropped from a LIKE prefix; `_` stays (it matches one character). */
    protected static function likePrefix(string $value): string
    {
        return str_replace(['%', '\\'], '', $value).'%';
    }
}
