<?php

declare(strict_types=1);

namespace Meteric\Pricing;

use Brick\Math\BigDecimal;
use Brick\Money\Currency;
use Brick\Money\Money;
use Meteric\Contracts\ProportionalTaxResolver;
use Meteric\Contracts\TaxResolver;
use Meteric\Enums\PricePurpose;
use Meteric\Enums\PriceScope;
use Meteric\Models\Price;
use Meteric\Models\Product;
use Meteric\Support\Models;
use Meteric\Tax\TaxContext;

/**
 * The terms of a list of products and what each prices to, read and worked
 * out by one statement: the rows `Product::terms()` picks, in its order, with
 * the period amount at quantity one and the tax on it and on the setup fee.
 */
final class TermSheet
{
    public function __construct(private TaxResolver $tax) {}

    /**
     * @param  iterable<Product>  $products
     * @param  ?TaxContext  $context  null reads the terms and works out no tax
     * @return array<string,list<SheetTerm>> by product id; a product with no term has no key
     */
    public function read(iterable $products, string $currency, PricePurpose $purpose, ?TaxContext $context): array
    {
        $byId = [];
        $values = [];
        $bindings = [];

        foreach ($products as $product) {
            $byId[(string) $product->getKey()] = $product;
            $values[] = '(?::uuid, ?::int)';
            array_push($bindings, $product->getKey(), $product->minimumTerm());
        }

        if ($byId === []) {
            return [];
        }

        /** @var Price $model */
        $model = Models::query(Price::class)->getModel();
        $table = $model->getConnection()->getQueryGrammar()->wrapTable($model->getTable());
        $tax = $this->taxExpression($currency, $context);
        $minor = '1'.str_repeat('0', Currency::of($currency)->getDefaultFractionDigits());

        // Both orderings repeat Product::currentPrices(): newest row first, then
        // the lowest own minimum term (unset first), then the lowest id.
        $newest = 'valid_from desc, minimum_term_periods asc nulls first, id asc';

        $rows = $model->getConnection()->select(
            "select s.*, {$tax('s.sheet_full_minor')} as sheet_tax_minor, {$tax('s.setup_fee_minor')} as sheet_setup_tax_minor
            from (
                select distinct on (r.product_id, r.interval, r.interval_count, r.sheet_minimum) r.*
                from (
                    select p.*,
                        greatest(0, coalesce(p.minimum_term_periods, m.minimum)) as sheet_minimum,
                        case when p.unit_rate is null then p.amount_minor else round(p.unit_rate * {$minor})::bigint end as sheet_full_minor
                    from {$table} p
                    join (values ".implode(', ', $values).") as m (product_id, minimum) on m.product_id = p.product_id
                    where p.scope = ? and p.valid_to is null and p.currency = ? and p.purpose = ?
                        and p.interval is not null and p.interval_count is not null
                ) r
                order by r.product_id, r.interval, r.interval_count, r.sheet_minimum, {$newest}
            ) s
            order by s.product_id,
                timestamp '2000-01-01' + case s.interval
                    when 'hour' then make_interval(hours => s.interval_count)
                    when 'day' then make_interval(days => s.interval_count)
                    when 'week' then make_interval(weeks => s.interval_count)
                    when 'month' then make_interval(months => s.interval_count)
                    when 'year' then make_interval(years => s.interval_count)
                end,
                s.sheet_minimum, {$newest}",
            [...$bindings, PriceScope::Catalog->value, $currency, $purpose->value],
        );

        $sheet = [];

        foreach ($rows as $row) {
            $row = (array) $row;
            $figures = [];

            foreach (['sheet_minimum', 'sheet_full_minor', 'sheet_tax_minor', 'sheet_setup_tax_minor'] as $column) {
                $figures[$column] = $row[$column];
                unset($row[$column]);
            }

            $product = $byId[$row['product_id']];

            $sheet[$row['product_id']][] = new SheetTerm(
                price: $model->newFromBuilder($row)->setRelation('product', $product),
                fullMinor: (int) $figures['sheet_full_minor'],
                taxMinor: $figures['sheet_tax_minor'] === null ? null : (int) $figures['sheet_tax_minor'],
                setupTaxMinor: $figures['sheet_setup_tax_minor'] === null ? null : (int) $figures['sheet_setup_tax_minor'],
            );
        }

        return $sheet;
    }

    /**
     * SQL for the tax on a column of minor amounts, in whole-number arithmetic
     * so it rounds exactly as the resolver's decimal math does.
     *
     * @return \Closure(string):string
     */
    private function taxExpression(string $currency, ?TaxContext $context): \Closure
    {
        if ($context === null || ! $this->tax instanceof ProportionalTaxResolver) {
            return fn (string $column): string => 'null::bigint';
        }

        $rate = $this->tax->resolve(Money::ofMinor(0, $currency), $context)->rate;

        if ($rate <= 0.0) {
            return fn (string $column): string => '0::bigint';
        }

        // The strings the resolvers hand to brick/money, as fractions of whole numbers.
        [$share, $shareOf] = $this->fraction((string) $rate);
        [$gross, $grossOf] = $this->fraction((string) (1 + $rate));
        $halfUp = fn (string $numerator, string $denominator): string => "div(2 * ({$numerator}) + {$denominator}, 2 * {$denominator})";

        return function (string $column) use ($context, $share, $shareOf, $gross, $grossOf, $halfUp): string {
            $base = $context->taxInclusive ? $halfUp("{$column}::numeric * {$grossOf}", $gross) : "{$column}::numeric";

            return $halfUp("{$base} * {$share}", $shareOf).'::bigint';
        };
    }

    /** @return array{string,string} numerator and denominator, digits only */
    private function fraction(string $decimal): array
    {
        $number = BigDecimal::of($decimal);

        return [(string) $number->getUnscaledValue(), '1'.str_repeat('0', $number->getScale())];
    }
}
