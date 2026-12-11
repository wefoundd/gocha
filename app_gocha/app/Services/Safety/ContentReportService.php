<?php

namespace App\Services\Safety;

use App\Models\ContentReport;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Closing a user report: resolved (action taken) or dismissed (no breach).
 * Used by the web admin (3-17) and the app's API admin route, so both apply
 * the same rule: an open report can be closed once; closing it again the same
 * way changes nothing; a closed report cannot be closed the other way.
 */
class ContentReportService
{
    /**
     * @return array{changed: bool, before: string, report: ContentReport}
     */
    public function close(ContentReport $report, string $status, ?User $by, ?string $note = null): array
    {
        if (! in_array($status, [ContentReport::STATUS_RESOLVED, ContentReport::STATUS_DISMISSED], true)) {
            throw new \InvalidArgumentException("Unknown report outcome [{$status}].");
        }

        return DB::transaction(function () use ($report, $status, $by, $note) {
            $locked = ContentReport::query()->whereKey($report->id)->lockForUpdate()->firstOrFail();
            $before = (string) $locked->status;

            if ($before === $status) {
                return ['changed' => false, 'before' => $before, 'report' => $locked];
            }

            if ($before !== ContentReport::STATUS_OPEN) {
                throw ValidationException::withMessages([
                    'report' => ['This report is already closed ('.$before.').'],
                ]);
            }

            $locked->forceFill([
                'status' => $status,
                'resolved_by_user_id' => $by?->id,
                'resolved_at' => now(),
                'resolution_note' => $note !== null && trim($note) !== '' ? trim($note) : null,
            ])->save();

            return ['changed' => true, 'before' => $before, 'report' => $locked->fresh()];
        });
    }
}
