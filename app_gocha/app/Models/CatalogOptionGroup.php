<?php

namespace App\Models;

use App\Services\Safety\ContentFilter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An option group on a catalog item, e.g. "Size" (3-09). */
class CatalogOptionGroup extends Model
{
    protected $fillable = [
        'catalog_item_id',
        'name',
        'is_required',
        'selection',
        'sort_order',
    ];

    protected $casts = [
        'is_required' => 'boolean',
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

    public function item(): BelongsTo
    {
        return $this->belongsTo(CatalogItem::class, 'catalog_item_id');
    }

    public function values(): HasMany
    {
        return $this->hasMany(CatalogOptionValue::class)->orderBy('sort_order')->orderBy('id');
    }

    public function toPayload(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'required' => $this->is_required,
            'selection' => $this->selection,
            'values' => $this->values
                ->map(fn (CatalogOptionValue $value) => $value->toPayload())
                ->values()
                ->all(),
        ];
    }
}
