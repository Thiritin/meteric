<?php

declare(strict_types=1);

namespace Meteric\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Meteric\Casts\ProductConfigCast;
use Meteric\Contracts\CatalogDefaults;
use Meteric\Enums\DowngradePolicy;
use Meteric\Enums\Interval;
use Meteric\Enums\PricePurpose;
use Meteric\Enums\PriceScope;
use Meteric\Enums\PricingModel;
use Meteric\Pricing\Currencies;
use Meteric\Support\Models;

/**
 * @property string $id
 * @property string $type
 * @property string $slug
 * @property string $name
 * @property PricingModel $pricing_model
 * @property bool $is_proratable
 * @property array $config
 */
class Product extends MetericModel
{
    protected string $baseTable = 'products';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'pricing_model' => PricingModel::class,
            'is_proratable' => 'boolean',
            'active' => 'boolean',
            'config' => ProductConfigCast::class,
            'metadata' => 'array',
        ];
    }

    public function billable(): MorphTo
    {
        return $this->morphTo('billable', 'billable_type', 'billable_id');
    }

    /** @return HasMany<Price, $this> */
    public function prices(): HasMany
    {
        return $this->hasMany(Models::for(Price::class), 'product_id')->chaperone('product');
    }

    /** @return HasMany<MeterDimension, $this> */
    public function meterDimensions(): HasMany
    {
        return $this->hasMany(Models::for(MeterDimension::class), 'product_id');
    }

    /** @return HasMany<ProductOption, $this> */
    public function options(): HasMany
    {
        return $this->hasMany(Models::for(ProductOption::class), 'product_id')->orderBy('sort');
    }

    /**
     * The configurable-option catalog as render-ready data for a checkout or
     * upgrade/downgrade form: every active option that still has an active
     * value, values priced at $qty (per period of $term when given). JSON encode it straight to the frontend.
     *
     * @return list<array<string,mixed>>
     */
    public function optionCatalog(float $qty = 1, ?Price $term = null): array
    {
        return $this->options()->where('active', true)->with('values.price')->get()
            ->filter(fn (ProductOption $o): bool => $o->activeValues()->isNotEmpty())
            ->map(fn (ProductOption $o): array => $o->toDisplay($qty, $term))
            ->values()
            ->all();
    }

    /** @return HasMany<ProductAddon, $this> */
    public function addons(): HasMany
    {
        return $this->hasMany(Models::for(ProductAddon::class), 'product_id')->orderBy('sort');
    }

    /**
     * The bookable addons priced on one of this product's terms, as render-ready
     * data for a checkout form. Inactive addons and addons with no price for
     * that term are left out.
     *
     * @return list<array<string,mixed>>
     */
    public function addonCatalog(Price $term, float $qty = 1): array
    {
        if ($term->product_id !== $this->id) {
            throw new \InvalidArgumentException("Price {$term->id} does not belong to product {$this->slug}.");
        }

        return $this->addons()->where('active', true)->with('addon.prices')->get()
            ->map(fn (ProductAddon $a): ?array => $a->toDisplay($term, $qty))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * The current price for a currency and purpose. Pass an interval to pick
     * one term when a product carries several (monthly and yearly, say); without
     * it the newest current price wins whatever its term.
     *
     * Two terms can share an interval and differ only in minimum term. This
     * lookup cannot tell them apart, so it returns the newest row, then the one
     * with the lowest own `minimum_term_periods` (unset first), then the lowest
     * id. Use `terms()` to offer each of them.
     */
    public function priceFor(string $currency, PricePurpose $purpose = PricePurpose::Recurring, ?Interval $interval = null, ?int $intervalCount = null): ?Price
    {
        return $this->currentPrices($currency, $purpose)
            ->first(fn (Price $p): bool => $interval === null
                || ($p->interval === $interval && $p->interval_count === ($intervalCount ?? 1)));
    }

    /**
     * The currency this product is actually sold in to a buyer who is priced in
     * `$preferred`: that currency where the product carries a current price in
     * it, the default currency where it does not, and null where it carries
     * neither and so cannot be sold at all.
     *
     * The fallback picks a different price row, hand typed like every other.
     * Nothing is converted, so the amount is one the catalog holds and never a
     * rate applied to another currency's amount. A product priced only in the
     * default currency is therefore still sellable to every market, at the
     * default currency's price, rather than dropping out of the catalog.
     */
    public function currencyFor(string $preferred, PricePurpose $purpose = PricePurpose::Recurring): ?string
    {
        $preferred = strtoupper(trim($preferred));

        if ($this->currentRows($preferred, $purpose)->isNotEmpty()) {
            return $preferred;
        }

        $default = Currencies::default();

        if ($default !== $preferred && $this->currentRows($default, $purpose)->isNotEmpty()) {
            return $default;
        }

        return null;
    }

    /**
     * The terms this product is sold on in a currency: one current recurring
     * price per interval, interval count and effective minimum term, shortest
     * period first, then shortest minimum term. Where two current rows describe
     * the same term the newer one wins.
     *
     * @return Collection<int, Price>
     */
    public function terms(string $currency, PricePurpose $purpose = PricePurpose::Recurring): Collection
    {
        $epoch = CarbonImmutable::create(2000, 1, 1, 0, 0, 0, 'UTC');

        // Each price's minimum term and period end are worked out once: both
        // read through casts and the product's config, and a shop page asks
        // for the terms of every product it lists.
        return new Collection($this->currentPrices($currency, $purpose)
            ->filter(fn (Price $p): bool => $p->interval !== null && $p->interval_count !== null)
            ->map(function (Price $p) use ($epoch): array {
                $p = (clone $p)->setRelation('product', $this);
                $minimum = $p->minimumTerm();

                return [
                    'price' => $p,
                    'term' => $p->interval->value.':'.$p->interval_count.':'.$minimum,
                    'order' => [$p->recurrence()->nextEnd($epoch)->getTimestamp(), $minimum],
                ];
            })
            ->unique('term')
            ->sortBy('order')
            ->values()
            ->map(fn (array $row): Price => $row['price'])
            ->all());
    }

    /**
     * The terms as render-ready data for a checkout form, each priced at $qty.
     *
     * @return list<array<string,mixed>>
     */
    public function termCatalog(string $currency, float $qty = 1, PricePurpose $purpose = PricePurpose::Recurring): array
    {
        return $this->terms($currency, $purpose)
            ->map(fn (Price $p): array => [...$p->toDisplay($qty), 'minimum_term' => $p->minimumTerm()])
            ->all();
    }

    /**
     * The prices this product currently sells at.
     *
     * `catalog()` is what keeps a per-item override out of every selection that
     * runs through here - `priceFor()`, the addon resolution, the order path.
     * An override is a price row on this product by design, so that it behaves
     * identically in every calculation, which is exactly why it has to be
     * excluded here by the flag rather than left to each caller to notice.
     *
     * Read from the `prices` relation when it is loaded, so a list of products
     * eager loaded `with('prices')` is priced without a query per product, and
     * with one query otherwise. Newest first, then the lowest own minimum term
     * (unset first), then the lowest id.
     *
     * @return Collection<int, Price>
     */
    private function currentPrices(string $currency, PricePurpose $purpose): Collection
    {
        // sortBy builds each key once; a comparator would parse valid_from on every
        // comparison. The stored value is parsed natively: building a Carbon
        // instance per row through the cast cost more than the rest of pricing
        // a product list.
        return $this->currentRows($currency, $purpose)
            ->sortBy(function (Price $p): array {
                $from = $p->getAttributes()['valid_from'] ?? null;

                return [
                    $from === null ? PHP_INT_MAX : -(float) ($from instanceof \DateTimeInterface ? $from : new \DateTimeImmutable($from))->format('U.u'),
                    $p->minimum_term_periods ?? -1,
                    $p->id,
                ];
            })
            ->values();
    }

    /**
     * The rows `currentPrices()` returns, unordered. A loaded relation is
     * filtered on the stored values rather than the cast ones: the relation
     * holds every currency and every superseded row, and casting four
     * attributes of each was most of what pricing a product list cost.
     *
     * @return Collection<int, Price>
     */
    private function currentRows(string $currency, PricePurpose $purpose): Collection
    {
        if (! $this->relationLoaded('prices')) {
            return $this->prices()
                ->catalog()
                ->whereNull('valid_to')
                ->where('currency', $currency)
                ->where('purpose', $purpose->value)
                ->get();
        }

        return $this->prices->filter(function (Price $p) use ($currency, $purpose): bool {
            $row = $p->getAttributes();

            return ($row['scope'] ?? null) === PriceScope::Catalog->value
                && ($row['valid_to'] ?? null) === null
                && ($row['currency'] ?? null) === $currency
                && ($row['purpose'] ?? null) === $purpose->value;
        });
    }

    public function isMetered(): bool
    {
        return $this->pricing_model->isUsageBased();
    }

    /** Downgrade policy for this product (config 'downgrade' key); defaults to defer. */
    public function downgradePolicy(): DowngradePolicy
    {
        return DowngradePolicy::tryFrom($this->configValue('downgrade') ?? '')
            ?? DowngradePolicy::Defer;
    }

    /**
     * Notice required to cancel a contract: days before the term boundary
     * (config 'cancel_notice_days'), the deployment's default where the product
     * states none, and 0 where neither does. A price may override it.
     */
    public function cancelNoticeDays(): int
    {
        return max(0, (int) ($this->configValue('cancel_notice_days') ?? static::catalogDefaults()->cancelNoticeDays() ?? 0));
    }

    /**
     * Periods a new sale is committed for before it may be cancelled (config
     * 'minimum_term_periods'), the deployment's default where the product
     * states none, and 0 where neither does. A price may override it.
     */
    public function minimumTerm(): int
    {
        return max(0, (int) ($this->configValue('minimum_term_periods') ?? static::catalogDefaults()->minimumTermPeriods() ?? 0));
    }

    /**
     * One key of `config`. `$this->config[$key] ?? ...` would decode the
     * column twice, once for the isset and once for the read.
     */
    private function configValue(string $key): mixed
    {
        $config = $this->config;

        return $config[$key] ?? null;
    }

    /**
     * Resolved on every read rather than held, so a host whose defaults move
     * with the request answers for the request the read is in.
     */
    protected static function catalogDefaults(): CatalogDefaults
    {
        return app(CatalogDefaults::class);
    }
}
