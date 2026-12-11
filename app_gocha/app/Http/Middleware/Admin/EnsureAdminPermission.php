<?php

namespace App\Http\Middleware\Admin;

use App\Admin\AdminAudit;
use App\Admin\AdminPermission;
use App\Models\AdminAccount;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * `admin.can:<permission>`: the signed-in admin's role must hold the
 * permission (App\Admin\AdminPermission). A refusal is a 403 and is audited.
 */
class EnsureAdminPermission
{
    public function __construct(private readonly AdminAudit $audit) {}

    public function handle(Request $request, Closure $next, string $permission = ''): Response
    {
        if (! AdminPermission::exists($permission)) {
            throw new InvalidArgumentException("Unknown admin permission [{$permission}].");
        }

        $account = Auth::guard('admin')->user();

        if (! $account instanceof AdminAccount || ! $account->allows($permission)) {
            $this->audit->record('access.denied', null, null, [
                'permission' => $permission,
                'method' => $request->method(),
                'path' => $request->path(),
            ], $account instanceof AdminAccount ? $account : null);

            return response()->view('admin.denied', ['permission' => $permission], 403);
        }

        return $next($request);
    }
}
