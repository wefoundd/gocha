<?php

namespace App\Models;

use App\Support\BusinessDraftStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One AI extraction run for a business and the draft it produced (3-05,
 * docs/design/business-extraction.md). `result` holds only output that
 * passed DraftValidator; every field is an `ai_draft` until the owner
 * approves it through BusinessDraftService::apply.
 */
class BusinessDraft extends Model
{
    protected $fillable = [
        'business_listing_id',
        'requested_by_user_id',
        'website_read_id',
        'upload_ids',
        'status',
        'stage',
        'reason',
        'partial',
        'result',
        'started_at',
        'finished_at',
        'applied_at',
    ];

    protected $casts = [
        'upload_ids' => 'array',
        'partial' => 'array',
        'result' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'applied_at' => 'datetime',
    ];

    public function businessListing(): BelongsTo
    {
        return $this->belongsTo(BusinessListing::class);
    }

    public function isActive(): bool
    {
        return in_array($this->status, BusinessDraftStatus::active(), true);
    }

    /**
     * @return array<string, mixed>
     */
    public function toOwnerPayload(bool $withDraft = true): array
    {
        $payload = [
            'id' => $this->id,
            'businessId' => $this->business_listing_id,
            'status' => $this->status,
            'reason' => $this->reason,
            'sources' => [
                'websiteReadId' => $this->website_read_id,
                'uploadIds' => array_values(array_map('intval', (array) ($this->upload_ids ?? []))),
            ],
            'createdAt' => $this->created_at?->toIso8601String(),
            'startedAt' => $this->started_at?->toIso8601String(),
            'finishedAt' => $this->finished_at?->toIso8601String(),
            'appliedAt' => $this->applied_at?->toIso8601String(),
        ];

        if ($withDraft) {
            $payload['draft'] = $this->status === BusinessDraftStatus::DONE ? $this->result : null;
        }

        return $payload;
    }
}
