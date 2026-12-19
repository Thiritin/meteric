<?php

declare(strict_types=1);

use Brick\Math\RoundingMode;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Meteric\Contracts\TaxResolver;
use Meteric\Enums\AnchorMode;
use Meteric\Enums\Interval;
use Meteric\Facades\Meteric;
use Meteric\Models\BillingAccount;
use Meteric\Models\Price;
use Meteric\Models\Product;
use Meteric\Models\TaxRate;
use Meteric\Models\TaxRegistration;
use Meteric\Pricing\CheckoutPricer;
use Meteric\Quoting\TermQuote;
use Meteric\Subscriptions\OrderBuilder;
use Meteric\Tax\DatabaseTaxResolver;
use Meteric\Tax\EuVatResolver;
use Meteric\Tax\FlatRateTaxResolver;
use Meteric\Tax\NullTaxResolver;
use Meteric\Tax\TaxContext;
use Meteric\Tax\TaxResult;

uses(RefreshDatabase::class);

function qtProduct(array $config = []): Product
{
    return Product::create(['type' => 'vps', 'slug' => 'qt-'.uniqid(), 'name' => 'Plan '.uniqid(), 'pricing_model' => 'fixed', 'config' => $config]);
}

function qtPrice(Product $product, int $minor, array $attributes = []): Price
{
    return Price::create([
        'product_id' => $product->id, 'currency' => 'EUR', 'amount_minor' => $minor, 'purpose' => 'recurring',
        'pricing_model' => 'fixed', 'interval' => 'month', 'interval_count' => 1, 'billing_mode' => 'in_advance',
        ...$attributes,
    ]);
}

function qtAccount(): BillingAccount
{
    return BillingAccount::create(['owner_type' => 'user', 'owner_id' => (string) random_int(1, PHP_INT_MAX), 'currency' => 'EUR']);
}

/** The pricer holds its resolver, so it is rebuilt around the new one. */
function qtTax(TaxResolver $resolver): void
{
    app()->instance(TaxResolver::class, $resolver);
    app()->forgetInstance(CheckoutPricer::class);
}

/**
 * Every product's sheet is `Product::terms()`, and every term's quote is the
 * one `quote()` gives a cart holding that term alone.
 *
 * @param  Closure():OrderBuilder  $cart
 * @param  list<Product>  $products
 */
function qtExpectParity(Closure $cart, array $products): void
{
    $sheet = $cart()->quoteTerms($products);
    $currency = (fn () => $this->currency)->call($cart());

    foreach ($products as $product) {
        $terms = $product->fresh()->terms($currency);
        $quoted = $sheet[$product->id] ?? [];

        expect(array_map(fn (TermQuote $t) => $t->price->id, $quoted))->toBe($terms->pluck('id')->all(), "terms of {$product->slug}");

        foreach ($terms as $i => $term) {
            expect($quoted[$i]->quote()->toArray())->toBe($cart()->add($term)->quote()->toArray(), "quote of {$product->slug} term {$i}")
                ->and($quoted[$i]->price->minimumTerm())->toBe($term->minimumTerm())
                ->and($quoted[$i]->price->getAttributes())->toBe($term->getAttributes());
        }
    }

    expect(array_diff(array_keys($sheet), array_map(fn (Product $p) => $p->id, $products)))->toBe([])
        ->and(array_map(fn (array $terms) => array_map(fn (Price $p) => $p->id, $terms), Meteric::termsOf($products, $currency)))
        ->toBe(array_map(fn (array $terms) => array_map(fn (TermQuote $t) => $t->price->id, $terms), $sheet));
}

beforeEach(function () {
    test()->travelTo(CarbonImmutable::parse('2026-06-17T09:30:00Z'));
    qtTax(new FlatRateTaxResolver(0.19));
});

it('picks and orders the terms Product::terms() does', function () {
    config(['meteric.catalog.minimum_term_periods' => 3]);

    $plain = qtProduct();
    $committed = qtProduct(['minimum_term_periods' => 12]);
    $none = qtProduct();

    foreach ([$plain, $committed] as $product) {
        foreach (Interval::cases() as $interval) {
            foreach ([1, 3, 12] as $count) {
                qtPrice($product, 100 * $count + strlen($interval->value), ['interval' => $interval->value, 'interval_count' => $count]);
            }
        }

        // The same term again: an older row, a newer one, and two written in the same instant.
        qtPrice($product, 5000, ['interval' => 'month', 'interval_count' => 1, 'valid_from' => '2026-01-01T00:00:00Z']);
        qtPrice($product, 5100, ['interval' => 'month', 'interval_count' => 1, 'valid_from' => '2030-01-01T00:00:00Z']);
        qtPrice($product, 5200, ['interval' => 'year', 'interval_count' => 1, 'valid_from' => '2030-01-01T00:00:00Z']);
        qtPrice($product, 5300, ['interval' => 'year', 'interval_count' => 1, 'valid_from' => '2030-01-01T00:00:00Z']);
        // Its own minimum term makes a row a term of its own, zero and the product's figure included.
        qtPrice($product, 5400, ['interval' => 'month', 'interval_count' => 1, 'minimum_term_periods' => 0]);
        qtPrice($product, 5500, ['interval' => 'month', 'interval_count' => 1, 'minimum_term_periods' => 3]);
        qtPrice($product, 5600, ['interval' => 'month', 'interval_count' => 1, 'minimum_term_periods' => 12]);
        qtPrice($product, 5700, ['interval' => 'month', 'interval_count' => 1, 'minimum_term_periods' => 24]);
        // None of these is a term.
        qtPrice($product, 6000, ['valid_to' => '2026-06-01T00:00:00Z']);
        qtPrice($product, 6100, ['currency' => 'USD']);
        qtPrice($product, 6200, ['purpose' => 'addon']);
        qtPrice($product, 6300, ['interval' => null, 'interval_count' => null, 'pricing_model' => 'one_off']);
        qtPrice($product, 6400)->asOverride(1);
    }

    qtPrice($none, 100, ['currency' => 'USD']);
    $account = qtAccount();

    qtExpectParity(fn () => Meteric::createOrder()->account($account)->tax(new TaxContext(countryCode: 'DE')), [$plain, $committed, $none]);

    expect(Meteric::createOrder()->account($account)->quoteTerms([$none]))->toBe([]);
});

it('quotes every amount to the cent under every resolver and context', function (Closure $resolver, TaxContext $context) {
    TaxRegistration::create(['country' => 'DE', 'scheme' => 'de_vat']);
    TaxRegistration::create(['country' => 'CH', 'scheme' => 'ch_vat']);
    TaxRate::create(['country' => 'DE', 'category' => 'standard', 'rate' => '0.190000', 'effective_from' => '2020-01-01']);
    TaxRate::create(['country' => 'DE', 'category' => 'reduced', 'rate' => '0.070000', 'effective_from' => '2020-01-01']);
    TaxRate::create(['country' => 'CH', 'category' => 'standard', 'rate' => '0.081000', 'effective_from' => '2024-01-01']);
    qtTax($resolver());

    $products = [];

    // Consecutive cents cross every rounding boundary of the rate.
    foreach (array_chunk([...range(0, 240), 999, 1190, 4999, 123456789], 40) as $chunk) {
        $product = qtProduct();

        foreach ($chunk as $i => $minor) {
            qtPrice($product, $minor, ['interval' => 'day', 'interval_count' => $i + 1, 'setup_fee_minor' => $i % 3 === 0 ? 0 : $minor + 7]);
        }

        $products[] = $product;
    }

    $account = qtAccount();

    qtExpectParity(fn () => Meteric::createOrder()->account($account)->tax($context), $products);
})->with([
    'flat' => [fn () => new FlatRateTaxResolver(0.19)],
    'flat at a long rate' => [fn () => new FlatRateTaxResolver(0.0775)],
    'eu vat' => [fn () => new EuVatResolver],
    'database' => [fn () => new DatabaseTaxResolver],
    'none' => [fn () => new NullTaxResolver],
])->with([
    'domestic' => [new TaxContext(countryCode: 'DE')],
    'tax inclusive' => [new TaxContext(countryCode: 'DE', taxInclusive: true)],
    'reduced' => [new TaxContext(countryCode: 'DE', category: 'reduced')],
    'swiss' => [new TaxContext(countryCode: 'CH')],
    'swiss inclusive' => [new TaxContext(countryCode: 'CH', taxInclusive: true)],
    'reverse charge' => [new TaxContext(countryCode: 'AT', isBusiness: true, vatId: 'ATU12345678')],
    'exempt' => [new TaxContext(countryCode: 'DE', taxExempt: true, exemptReason: 'Embassy')],
    'outside the EU' => [new TaxContext(countryCode: 'US')],
    'no context' => [new TaxContext],
]);

it('quotes the terms its statement cannot price as a cart row does', function (Closure $cart) {
    $product = qtProduct();
    qtPrice($product, 1190, ['setup_fee_minor' => 501]);
    qtPrice($product, 0, ['interval' => 'month', 'interval_count' => 3, 'unit_rate' => '3.33335000']);
    qtPrice($product, 700, ['interval' => 'month', 'interval_count' => 6, 'pricing_model' => 'per_unit']);
    qtPrice($product, 900, ['interval' => 'year', 'interval_count' => 1, 'billing_mode' => 'in_arrears', 'setup_fee_minor' => 250]);
    qtPrice($product, 0, ['interval' => 'year', 'interval_count' => 2, 'pricing_model' => 'tiered', 'tiers' => [['up_to' => 10, 'unit_minor' => 250], ['up_to' => null, 'unit_minor' => 100]]]);
    qtPrice($product, 0, ['interval' => 'year', 'interval_count' => 3, 'pricing_model' => 'volume', 'tiers' => [['up_to' => 10, 'unit_minor' => 310], ['up_to' => null, 'unit_minor' => 100]]]);
    qtPrice($product, 400, ['interval' => 'week', 'interval_count' => 1, 'pricing_model' => 'metered']);
    qtPrice($product, 500, ['interval' => 'week', 'interval_count' => 2, 'pricing_model' => 'hourly']);
    // A tier table on a flat price is not read.
    qtPrice($product, 600, ['interval' => 'week', 'interval_count' => 3, 'tiers' => [['up_to' => null, 'unit_minor' => 1]]]);

    $account = qtAccount();

    qtExpectParity(fn () => $cart(Meteric::createOrder()->account($account)->tax(new TaxContext(countryCode: 'DE'))), [$product]);
})->with([
    'a whole first period' => [fn (OrderBuilder $b) => $b],
    'a prorated first period' => [fn (OrderBuilder $b) => $b->anchor(AnchorMode::FixedDay, 1)],
    'a trial' => [fn (OrderBuilder $b) => $b->trialDays(14)],
    'another moment' => [fn (OrderBuilder $b) => $b->at(CarbonImmutable::parse('2027-01-31T23:59:59Z'))],
]);

it('taxes through a resolver that makes no promise of proportion', function () {
    qtTax(new class implements TaxResolver
    {
        public function resolve(Money $net, TaxContext $context): TaxResult
        {
            return new TaxResult(0.19, $net->multipliedBy('0.19', RoundingMode::DOWN)->plus('0.03'), 'Odd');
        }
    });

    $product = qtProduct();
    qtPrice($product, 1195, ['setup_fee_minor' => 995]);
    qtPrice($product, 0, ['interval' => 'year', 'interval_count' => 1]);
    $account = qtAccount();

    qtExpectParity(fn () => Meteric::createOrder()->account($account), [$product]);
});

it('reads any number of products with one statement on the price table', function () {
    $account = qtAccount();
    $products = [];
    $counts = [];

    foreach ([2, 12] as $size) {
        while (count($products) < $size) {
            $products[] = $product = qtProduct();
            qtPrice($product, 1000 + count($products));
            qtPrice($product, 9000, ['interval' => 'year']);
        }

        $listed = Product::query()->whereKey(array_map(fn (Product $p) => $p->id, $products))->get();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $sheet = Meteric::createOrder()->account($account)->quoteTerms($listed);
        $counts[] = count(DB::getQueryLog());
        DB::disableQueryLog();

        expect($sheet)->toHaveCount($size);
    }

    expect($counts)->toBe([1, 1]);
});

it('refuses a cart that already holds an item', function () {
    $product = qtProduct();
    $price = qtPrice($product, 1000);

    expect(fn () => Meteric::createOrder()->account(qtAccount())->add($price)->quoteTerms([$product]))->toThrow(LogicException::class);
});
