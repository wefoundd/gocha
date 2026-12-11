<?php

namespace App\Http\Middleware\Admin;

use App\Admin\AdminAudit;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Safety net: a changing request (anything but GET/HEAD/OPTIONS) that reaches
 * an admin page always leaves an audit row. Pages write their own, richer row
 * with AdminAudit::record(); when one did not, this writes a plain one.
 */
class AuditAdminMutations
{
    public function __construct(private readonly AdminAudit $audit) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->isMethodSafe() || $this->audit->recordedFor($request)) {
            return $response;
        }

        $route = $request->route();
        $target = null;
        foreach ($route?->parameters() ?? [] as $name => $value) {
            $target = $value instanceof Model ? $value : [(string) $name, is_scalar($value) ? (string) $value : null];
            break;
        }

        $this->audit->record('request:'.($route?->getName() ?? $request->path()), $target, null, [
            'method' => $request->method(),
            'status' => $response->getStatusCode(),
            'note' => 'No detailed audit row was written for this request.',
        ]);

        return $response;
    }
}
