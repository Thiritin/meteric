<?php

declare(strict_types=1);

namespace Meteric\Models;

use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Meteric\Casts\PeriodCast;
use Meteric\Enums\BillingMode;
use Meteric\Enums\ItemState;
use Meteric\Support\Models;
use Meteric\Support\Period;

/**
 * @property string $id
 * @property string $subscription_id
 * @property string $product_id
 * @property string $price_id
 * @property ?string $price_override_id
 * @property ?string $label
 * @property ?string $group
 * @property float $quantity
 * @property ?BillingMode $billing_mode
 * @property ItemState $state
 * @property ?Period $current_period
 * @property ?array $pending_change
 * @property ?int $minimum_term_periods the term agreed at signup, in periods
 * @property ?CarbonImmutable $committed_until the moment that term expires; null = no term
 */
class SubscriptionItem extends MetericModel
{
    protected string $baseTable = 'subscription_items';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'quantity' => 'float',
            'billing_mode' => BillingMode::class,
            'state' => ItemState::class,
            'current_period' => PeriodCast::class,
            'activated_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'minimum_term_periods' => 'integer',
            'committed_until' => 'immutable_datetime',
            'pending_change' => 'array',
            'version' => 'integer',
            'metadata' => 'array',
        ];
    }

    /** @return BelongsTo<Subscription, $this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Models::for(Subscription::class), 'subscription_id');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Models::for(Product::class), 'product_id');
    }

    /**
     * The catalog price the item is on. Read `$item->price` rather than this
     * relation: the accessor below returns the override where one is set, which
     * is what every calculation in the package is expected to see.
     *
     * @return BelongsTo<Price, $this>
     */
    public function price(): BelongsTo
    {
        return $this->belongsTo(Models::for(Price::class), 'price_id');
    }

    /**
     * A price belonging to this item alone, billing an amount its product does
     * not publish. Null for almost every item.
     *
     * @return BelongsTo<Price, $this>
     */
    public function priceOverride(): BelongsTo
    {
        return $this->belongsTo(Models::for(Price::class), 'price_override_id');
    }

    /**
     * **The price this item actually bills, and the reason an override is a
     * price row rather than an amount column.**
     *
     * `$item->price` is read in two dozen places across the managers, the
     * accruer, the prorator and checkout, and every one of them keeps working
     * unchanged because this returns the override where there is one. Had the
     * override been an amount on the item, each of those call sites would have
     * had to remember to consult it, and the one that forgot would be a silent
     * money bug - the relative addon prices computing against `periodAmount()`
     * most quietly of all.
     *
     * `price_id` still names the plan the item is on, which is what makes the
     * override reset on a plan change: moving the item to another price clears
     * the column beside it.
     */
    public function getPriceAttribute(): ?Price
    {
        return $this->price_override_id === null
            ? $this->getRelationValue('price')
            : $this->getRelationValue('priceOverride');
    }

    /** Whether this item bills a price of its own rather than its product's. */
    public function hasPriceOverride(): bool
    {
        return $this->price_override_id !== null;
    }

    public function resource(): MorphTo
    {
        return $this->morphTo('resource', 'resource_type', 'resource_id');
    }

    /** @return HasMany<Addon, $this> */
    public function addons(): HasMany
    {
        return $this->hasMany(Models::for(Addon::class), 'item_id')->chaperone('item');
    }

    /** @return HasMany<ItemOption, $this> */
    public function options(): HasMany
    {
        return $this->hasMany(Models::for(ItemOption::class), 'item_id')->chaperone('item');
    }

    /** @return HasMany<Discount, $this> */
    public function discounts(): HasMany
    {
        return $this->hasMany(Models::for(Discount::class), 'item_id');
    }

    /** @return HasMany<UsageRecord, $this> */
    public function usageRecords(): HasMany
    {
        return $this->hasMany(Models::for(UsageRecord::class), 'item_id');
    }

    /** Invoice line title: "Product - label" (e.g. "VPS XL - vps12345.example"), or just the product name. */
    public function lineTitle(?Product $product = null): string
    {
        $name = ($product ?? $this->product)->name;

        return $this->label !== null ? $name.' - '.$this->label : $name;
    }

    /** Effective billing mode (item override → price → in-advance default). */
    public function billingMode(): BillingMode
    {
        return $this->billing_mode ?? $this->price->billing_mode ?? BillingMode::InAdvance;
    }

    /**
     * The current billing cycle window. Query your usage API for this range, then
     * record the cycle-to-date value with 'last' aggregation: rollup takes the
     * latest report as the cycle total, and the next cycle starts fresh.
     */
    public function billingCycle(): ?Period
    {
        return $this->current_period;
    }

    /** Amount for one full period at the item's quantity. */
    public function periodAmount(): Money
    {
        return $this->price->amountFor((float) $this->quantity);
    }

    /**
     * Whole periods the minimum term still commits the item to after its
     * current one, 0 where there is no term left to run.
     *
     * Walks the recurrence one period at a time from the current period's end,
     * the ladder `Price::minimumTermEnd()` builds, so a clamped month end
     * counts the same here as it did when the term was set. A step counts
     * while it ends on or before `committed_until`, by day, as cancelling to
     * the term end does.
     */
    public function periodsLeftInTerm(): int
    {
        $rule = $this->price?->recurrence();

        if ($this->committed_until === null || $this->current_period === null || $rule === null || ! $rule->isRecurring()) {
            return 0;
        }

        $limit = $this->committed_until->startOfDay();
        $count = 0;

        for ($period = $rule->after($this->current_period); $period->end->startOfDay()->lessThanOrEqualTo($limit); $period = $rule->after($period)) {
            $count++;
        }

        return $count;
    }

    public function hasPendingChange(): bool
    {
        return ! empty($this->pending_change);
    }
}
