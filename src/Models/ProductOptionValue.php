<?php

declare(strict_types=1);

namespace Meteric\Models;

use Brick\Money\Money;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;
use Meteric\Support\Models;
use Meteric\Support\Pg;

/**
 * One allowed value of a product option, with its own Price (recurring + setup,
 * possibly tiered). For quantity/toggle options there is a single value. Its
 * term prices price it explicitly on other intervals; see priceFor().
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

    /** @return BelongsToMany<Price, $this> */
    public function termPrices(): BelongsToMany
    {
        return $this->belongsToMany(Models::for(Price::class), Pg::table('option_value_prices'), 'value_id', 'price_id');
    }

    /**
     * The price this value bills on $term: its term price for the term's
     * interval and currency when it has one, else its base price, which
     * Price::amountForTerm() scales to the term.
     */
    public function priceFor(?Price $term): ?Price
    {
        if ($term === null || ! $term->isRecurring()) {
            return $this->price;
        }

        return $this->termPrices->first(fn (Price $p): bool => $p->currency === $term->currency
            && $p->interval === $term->interval
            && ($p->interval_count ?? 1) === ($term->interval_count ?? 1)) ?? $this->price;
    }

    /** Price this value explicitly on $price's interval, replacing the term price it had there. */
    public function setTermPrice(Price $price): void
    {
        DB::transaction(function () use ($price): void {
            $replaced = $this->termPrices()
                ->where('currency', $price->currency)
                ->where('interval', $price->interval?->value)
                ->where('interval_count', $price->interval_count ?? 1)
                ->pluck('id');

            $this->termPrices()->detach($replaced->all());
            $this->termPrices()->attach($price->id);
        });

        $this->unsetRelation('termPrices');
    }

    /** Charge for this value at a quantity, per period of $term when given (free when it has no price). */
    public function amountFor(float $qty = 1, ?Price $term = null): ?Money
    {
        return $this->priceFor($term)?->amountForTerm($qty, $term);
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
        $price = $this->priceFor($term);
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
