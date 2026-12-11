<?php

namespace App\Models;

use App\Support\WebsiteReadStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One read of a business website (3-04). `result` holds text and URLs taken
 * from the public web: untrusted data, never instructions.
 */
class BusinessWebsiteRead extends Model
{
    protected $fillable = [
        'business_listing_id',
        'requested_by_user_id',
        'url',
        'final_url',
        'status',
        'reason',
        'robots_policy',
        'pages_fetched',
        'result',
        'started_at',
        'finished_at',
    ];

    protected $casts = [
        'result' => 'array',
        'pages_fetched' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function businessListing(): BelongsTo
    {
        return $this->belongsTo(BusinessListing::class);
    }

    public function isActive(): bool
    {
        return in_array($this->status, WebsiteReadStatus::active(), true);
    }

    /**
     * @return array<string, mixed>
     */
    public function toOwnerPayload(bool $withResult = true): array
    {
        $payload = [
            'id' => $this->id,
            'businessId' => $this->business_listing_id,
            'status' => $this->status,
            'reason' => $this->reason,
            'url' => $this->url,
            'finalUrl' => $this->final_url,
            'robotsPolicy' => $this->robots_policy,
            'pagesFetched' => $this->pages_fetched,
            'createdAt' => $this->created_at?->toIso8601String(),
            'startedAt' => $this->started_at?->toIso8601String(),
            'finishedAt' => $this->finished_at?->toIso8601String(),
        ];

        if ($withResult) {
            $payload['result'] = $this->status === WebsiteReadStatus::DONE ? $this->result : null;
        }

        return $payload;
    }
}
