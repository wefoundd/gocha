<?php

namespace App\Models;

use App\Services\Safety\ContentFilter;
use App\Support\CatalogCurrency;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

/**
 * One product or service a business sells (3-09, docs/design/catalog.md).
 *
 * `price_minor` is an integer count of the currency's minor unit. `stock` NULL
 * means unlimited; orders (3-10) decrement it under a row lock. Soft deleted so
 * orders can still point at an item the owner removed.
 */
class CatalogItem extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'business_listing_id',
        'type',
        'name',
        'description',
        'price_minor',
        'currency',
        'photo_path',
        'is_available',
        'stock',
        'duration_minutes',
        'sort_order',
    ];

    protected $casts = [
        'price_minor' => 'integer',
        'is_available' => 'boolean',
        'stock' => 'integer',
        'duration_minutes' => 'integer',
        'sort_order' => 'integer',
    ];

    protected static function booted(): void
    {
        // Customers read these words: mask objectionable terms (guideline 1.2).
        static::saving(function (self $model) {
            foreach (['name', 'description'] as $column) {
                if ($model->isDirty($column) && is_string($model->{$column})) {
                    $model->{$column} = app(ContentFilter::class)->clean($model->{$column});
                }
            }
        });
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(BusinessListing::class, 'business_listing_id');
    }

    public function optionGroups(): HasMany
    {
        return $this->hasMany(CatalogOptionGroup::class)->orderBy('sort_order')->orderBy('id');
    }

    public function photoUrl(): ?string
    {
        return $this->photo_path ? Storage::disk('public')->url($this->photo_path) : null;
    }

    public function isSoldOut(): bool
    {
        return $this->stock !== null && $this->stock <= 0;
    }

    /** What anyone may see on the business page. */
    public function toPublicPayload(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'name' => $this->name,
            'description' => $this->description,
            'priceMinor' => $this->price_minor,
            'currency' => $this->currency,
            'currencyDecimals' => CatalogCurrency::decimals($this->currency),
            'photoUrl' => $this->photoUrl(),
            'durationMinutes' => $this->duration_minutes,
            'soldOut' => $this->isSoldOut(),
            'options' => $this->optionGroups
                ->map(fn (CatalogOptionGroup $group) => $group->toPayload())
                ->values()
                ->all(),
        ];
    }

    /** The owner's editor also needs availability, the stock count and the order. */
    public function toOwnerPayload(): array
    {
        return array_merge($this->toPublicPayload(), [
            'available' => $this->is_available,
            'stock' => $this->stock,
            'sortOrder' => $this->sort_order,
            'updatedAt' => $this->updated_at?->toIso8601String(),
        ]);
    }
}
