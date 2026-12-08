<?php

declare(strict_types=1);

namespace Meteric\Models;

use Brick\Money\Money;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Meteric\Support\Models;

/**
 * One allowed value of a product option, with its own Price (recurring + setup,
 * possibly tiered). For quantity/toggle options there is a single value.
 *
 * @property string $value
 * @property ?string $label
 * @property ?string $price_id
 * @property bool $active
 */
class ProductOptionValue extends MetericModel
{
    protected string $baseTable = 'product_option_values';

    public $timestamps = false;

    protected $guarded = [];

    protected $attributes = ['active' => true];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'sort' => 'integer',
        ];
    }

    /** On sale: the value and the option it belongs to are both active. */
    public function isBookable(): bool
    {
        return $this->active && $this->option->active;
    }

    /** @return BelongsTo<ProductOption, $this> */
    public function option(): BelongsTo
    {
        return $this->belongsTo(Models::for(ProductOption::class), 'option_id');
    }

    /** @return BelongsTo<Price, $this> */
    public function price(): BelongsTo
    {
        return $this->belongsTo(Models::for(Price::class), 'price_id');
    }

    /** Charge for this value at a quantity, per period of $term when given (free when it has no price). */
    public function amountFor(float $qty = 1, ?Price $term = null): ?Money
    {
        return $this->price?->amountForTerm($qty, $term);
    }

    /**
     * Render-ready data for a checkout / upgrade form: the value, its price at
     * the given quantity, and the raw pricing knobs so a client can recompute
     * as the quantity changes. With a $term the amount and interval are per
     * period of that term, and `term_ratio` is what the knobs are scaled by.
     *
     * @return array<string,mixed>
     */
    public function toDisplay(float $qty = 1, ?Price $term = null): array
    {
        $price = $this->price;
        $amount = $this->amountFor($qty, $term);
        $ratio = $price?->termRatio($term);

        return [
            'value' => $this->value,
            'label' => $this->label ?? $this->value,
            'price_id' => $this->price_id,
            'amount_minor' => $amount?->getMinorAmount()->toInt() ?? 0,
            'amount' => $amount !== null ? (string) $amount->getAmount() : '0',
            'currency' => $price?->currency,
            'interval' => ($ratio !== null ? $term : $price)?->interval?->value,
            'interval_count' => ($ratio !== null ? $term : $price)?->interval_count,
            'term_ratio' => $ratio,
            'pricing_model' => $price?->pricing_model->value,
            'included_qty' => $price?->included_qty,
            'block_size' => $price?->block_size,
            'tiers' => $price !== null ? $price->tiers : [],
            'setup_fee_minor' => $price !== null ? $price->setup_fee_minor : 0,
        ];
    }
}
