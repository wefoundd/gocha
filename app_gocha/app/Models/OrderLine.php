<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of an order: a copy of the catalog item as it was when the order
 * was placed (3-10). Never updated afterwards.
 */
class OrderLine extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'unit_price_minor' => 'integer',
        'options' => 'array',
        'options_total_minor' => 'integer',
        'quantity' => 'integer',
        'line_total_minor' => 'integer',
        'duration_minutes' => 'integer',
        'stock_decremented' => 'boolean',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'id' => $this->id,
            'itemId' => $this->catalog_item_id,
            'type' => $this->item_type,
            'name' => $this->name,
            'unitPriceMinor' => $this->unit_price_minor,
            'options' => $this->options ?? [],
            'optionsTotalMinor' => $this->options_total_minor,
            'quantity' => $this->quantity,
            'lineTotalMinor' => $this->line_total_minor,
            'durationMinutes' => $this->duration_minutes,
        ];
    }
}
