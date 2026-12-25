<?php

declare(strict_types=1);

namespace Meteric\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Meteric\Enums\ChargeState;
use Meteric\Enums\ItemState;
use Meteric\Enums\LineKind;
use Meteric\Models\Concerns\BillsPriceOverride;
use Meteric\Support\Models;

/**
 * @property string $id
 * @property string $item_id
 * @property string $product_id
 * @property string $price_id
 * @property float $quantity
 * @property ItemState $state
 * @property ?string $group_key
 * @property ?int $periods periods billed before the addon ends, null to recur with the item
 * @property array $metadata
 */
class Addon extends MetericModel
{
    use BillsPriceOverride;

    protected string $baseTable = 'addons';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'quantity' => 'float',
            'periods' => 'integer',
            'state' => ItemState::class,
            'metadata' => 'array',
        ];
    }

    /** @return BelongsTo<SubscriptionItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Models::for(SubscriptionItem::class), 'item_id');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Models::for(Product::class), 'product_id');
    }

    /** @return BelongsTo<Price, $this> */
    public function price(): BelongsTo
    {
        return $this->belongsTo(Models::for(Price::class), 'price_id');
    }

    /**
     * The charges that billed this addon a period. A voided one is billed again.
     *
     * @return Builder<Charge>
     */
    public function billedCharges(): Builder
    {
        return Models::query(Charge::class)
            ->where('origin_type', 'addon')
            ->where('origin_id', $this->id)
            ->where('kind', LineKind::Addon->value)
            ->where('state', '<>', ChargeState::Void->value);
    }

    /** Periods still to bill, null for an addon that recurs with its item. */
    public function periodsLeft(): ?int
    {
        return $this->periods === null ? null : max(0, $this->periods - $this->billedCharges()->count());
    }
}
