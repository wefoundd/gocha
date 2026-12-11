<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminAccount;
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
}
