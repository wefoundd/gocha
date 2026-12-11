<?php

namespace App\Http\Controllers\Admin;

use App\Admin\AdminAudit;
use App\Models\ContentReport;
use App\Services\Safety\ContentReportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Reports (3-17, support and admin): the `content_reports` queue the app
 * fills through POST /api/reports. Close a report as resolved (action taken)
 * or dismissed (no breach), with a note. The message excerpt is what the
 * reporter sent in with the report (a participant of that chat); no other
 * message content is shown.
 */
class ReportController extends AdminController
{
    public function __construct(
        private readonly ContentReportService $reports,
        private readonly AdminAudit $audit,
    ) {}

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'status' => ['nullable', 'string', Rule::in([...ContentReport::STATUSES, 'all'])],
            'reason' => ['nullable', 'string', Rule::in(ContentReport::REASONS)],
        ]);
        $status = $filters['status'] ?? ContentReport::STATUS_OPEN;

        $rows = ContentReport::query()
            ->with(['reporter:id,username,email,phone', 'reportedUser:id,username,email,phone'])
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($filters['reason'] ?? null, fn ($q, $reason) => $q->where('reason', $reason))
            // Oldest open report first (the 24-hour promise); closed ones newest first.
            ->when($status === ContentReport::STATUS_OPEN, fn ($q) => $q->orderBy('id'), fn ($q) => $q->orderByDesc('id'))
            ->simplePaginate(50)
            ->withQueryString();

        return view('admin.reports.index', [
            'rows' => $rows,
            'filters' => ['status' => $status, 'reason' => $filters['reason'] ?? null],
        ]);
    }

    public function show(ContentReport $contentReport): View
    {
        $contentReport->load(['reporter', 'reportedUser', 'resolver:id,username,email']);

        return view('admin.reports.show', ['report' => $contentReport]);
    }

    public function close(Request $request, ContentReport $contentReport): RedirectResponse
    {
        $data = $request->validate([
            'outcome' => ['required', 'string', Rule::in([ContentReport::STATUS_RESOLVED, ContentReport::STATUS_DISMISSED])],
            'note' => ['required', 'string', 'max:2000'],
        ]);
        $by = $this->actingUser($request);

        $changed = DB::transaction(function () use ($contentReport, $data, $by) {
            $result = $this->reports->close($contentReport, $data['outcome'], $by, $data['note']);
            $this->audit->record('reports.'.$data['outcome'], $result['report'], ['status' => $result['before']], [
                'status' => $data['outcome'],
                'note' => $data['note'],
                'changed' => $result['changed'],
            ]);

            return $result['changed'];
        });

        return redirect()->route('admin.reports.show', $contentReport)
            ->with('admin_notice', $changed ? 'Report '.$data['outcome'].'.' : 'The report was already '.$data['outcome'].'. Nothing changed.');
    }
}
