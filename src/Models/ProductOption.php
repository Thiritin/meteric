<?php

declare(strict_types=1);

namespace Meteric\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Meteric\Enums\OptionType;
use Meteric\Support\Models;

/**
 * A configurable option a product offers (dropdown/radio/quantity/toggle).
 * Its values point at Prices, so per-term and tiered pricing come for free.
 *
 * @property string $key
 * @property ?string $label
 * @property ?string $description
 * @property OptionType $type
 * @property bool $required
 * @property bool $active
 * @property ?float $min_qty
 * @property ?float $max_qty
 * @property array $metadata
 */
class ProductOption extends MetericModel
{
    protected string $baseTable = 'product_options';

    public $timestamps = false;

    protected $guarded = [];

    protected $attributes = ['active' => true, 'metadata' => '{}'];

    protected function casts(): array
    {
        return [
            'type' => OptionType::class,
            'required' => 'boolean',
            'active' => 'boolean',
            'min_qty' => 'float',
            'max_qty' => 'float',
            'sort' => 'integer',
            'metadata' => 'array',
        ];
    }

    /**
     * Values still on sale, in sort order.
     *
     * @return Collection<int, ProductOptionValue>
     */
    public function activeValues(): Collection
    {
        return $this->values->where('active', true)->values();
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Models::for(Product::class), 'product_id');
    }

    /** @return HasMany<ProductOptionValue, $this> */
    public function values(): HasMany
    {
        return $this->hasMany(Models::for(ProductOptionValue::class), 'option_id')->chaperone('option')->orderBy('sort');
    }

    /**
     * Render-ready data for a form control (dropdown/quantity/toggle): the option
     * meta plus each value priced at $qty, per period of $term when given.
     *
     * @return array<string,mixed>
     */
    public function toDisplay(float $qty = 1, ?Price $term = null): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label ?? $this->key,
            'description' => $this->description,
            'type' => $this->type->value,
            'required' => $this->required,
            'min' => $this->min_qty,
            'max' => $this->max_qty,
            'metadata' => $this->metadata,
            'values' => $this->activeValues()->map(fn (ProductOptionValue $v): array => $v->toDisplay($qty, $term))->all(),
        ];
    }
}
