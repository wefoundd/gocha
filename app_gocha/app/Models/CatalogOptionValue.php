<?php

namespace App\Models;

use App\Services\Safety\ContentFilter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One choice in an option group, e.g. "Large", with a price delta in minor units (3-09). */
class CatalogOptionValue extends Model
{
    protected $fillable = [
        'catalog_option_group_id',
        'name',
        'price_delta_minor',
        'sort_order',
    ];

    protected $casts = [
        'price_delta_minor' => 'integer',
        'sort_order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $model) {
            if ($model->isDirty('name') && is_string($model->name)) {
                $model->name = app(ContentFilter::class)->clean($model->name);
            }
        });
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(CatalogOptionGroup::class, 'catalog_option_group_id');
    }

    public function toPayload(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'priceDeltaMinor' => $this->price_delta_minor,
        ];
    }
}
