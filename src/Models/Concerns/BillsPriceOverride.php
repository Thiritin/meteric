<?php

declare(strict_types=1);

namespace Meteric\Models\Concerns;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Meteric\Models\Price;
use Meteric\Support\Models;

/**
 * An addon or option billing a price of its own, as `SubscriptionItem` does:
 * `price` returns the override where one is set, so every calculation that
 * reads it bills the override without knowing it exists. `price_id` keeps
 * naming the catalog price.
 *
 * @property ?string $price_override_id
 */
trait BillsPriceOverride
{
    /** @return BelongsTo<Price, $this> */
    public function priceOverride(): BelongsTo
    {
        return $this->belongsTo(Models::for(Price::class), 'price_override_id');
    }

    public function getPriceAttribute(): ?Price
    {
        return $this->price_override_id === null
            ? $this->getRelationValue('price')
            : $this->getRelationValue('priceOverride');
    }

    public function hasPriceOverride(): bool
    {
        return $this->price_override_id !== null;
    }
}
