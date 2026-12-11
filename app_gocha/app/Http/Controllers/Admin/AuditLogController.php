<?php

namespace App\Http\Controllers\Admin;

use App\Models\AdminAuditLog;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Read-only viewer. There is no route that changes or removes a row. */
class AuditLogController extends AdminController
{
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'actor' => ['nullable', 'string', 'max:255'],
            'action' => ['nullable', 'string', 'max:100'],
            'target_type' => ['nullable', 'string', 'max:100'],
            'target_id' => ['nullable', 'string', 'max:64'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        // Prefix match. % and \\ are dropped; _ stays (it only matches one character).
        $prefix = fn (string $value) => str_replace(['%', '\\'], '', $value).'%';

        $rows = AdminAuditLog::query()
            ->when($filters['actor'] ?? null, fn ($q, $v) => $q->where('actor_email', 'like', $prefix($v)))
            ->when($filters['action'] ?? null, fn ($q, $v) => $q->where('action', 'like', $prefix($v)))
            ->when($filters['target_type'] ?? null, fn ($q, $v) => $q->where('target_type', $v))
            ->when($filters['target_id'] ?? null, fn ($q, $v) => $q->where('target_id', $v))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->where('created_at', '<=', $v))
            ->orderByDesc('id')
            ->simplePaginate(50)
            ->withQueryString();

        return view('admin.audit.index', [
            'rows' => $rows,
            'filters' => $filters,
            'databaseGuard' => AdminAuditLog::databaseGuardActive(),
        ]);
    }
}
