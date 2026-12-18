<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Meteric\Enums\AnchorMode;
use Meteric\Enums\OptionType;
use Meteric\Facades\Meteric;
use Meteric\Models\BillingAccount;
use Meteric\Models\Price;
use Meteric\Models\Product;
use Meteric\Models\ProductAddon;
use Meteric\Models\ProductOption;
use Meteric\Models\ProductOptionValue;
use Meteric\Pricing\DiscountSpec;
use Meteric\Subscriptions\OrderBuilder;
use Meteric\Tax\TaxContext;

uses(RefreshDatabase::class);

function qvPrice(int $minor, ?string $productId = null, string $purpose = 'recurring', array $attributes = []): Price
{
    $productId ??= Product::create(['type' => 'vps', 'slug' => 'qv-'.uniqid(), 'name' => 'VPS '.$minor, 'pricing_model' => 'fixed'])->id;

    return Price::create([
        'product_id' => $productId, 'currency' => 'EUR', 'amount_minor' => $minor, 'purpose' => $purpose,
        'pricing_model' => 'fixed', 'interval' => 'month', 'interval_count' => 1, 'billing_mode' => 'in_advance',
        ...$attributes,
    ]);
}

function qvValue(Price $base, string $key, OptionType $type, ?Price $price): ProductOptionValue
{
    $option = ProductOption::create(['product_id' => $base->product_id, 'key' => $key, 'type' => $type->value, 'min_qty' => 0, 'max_qty' => 8]);

    return ProductOptionValue::create(['option_id' => $option->id, 'value' => $key.'-1', 'price_id' => $price?->id]);
}

/**
 * The variants every case prices: options with and without a setup fee, an
 * unpriced one, catalog and override addons, and a discount.
 *
 * @return array<string,Closure(OrderBuilder):mixed>
 */
function qvVariants(Price $base): array
{
    $ram = qvValue($base, 'ram', OptionType::Choice, qvPrice(333, $base->product_id, 'option', ['setup_fee_minor' => 777]));
    $ips = qvValue($base, 'ips', OptionType::Quantity, qvPrice(149, $base->product_id, 'option'));
    $free = qvValue($base, 'free', OptionType::Choice, null);
    $backup = ProductAddon::create(['product_id' => $base->product_id, 'addon_product_id' => qvPrice(251, null, 'addon', ['setup_fee_minor' => 99])->product_id, 'group_key' => 'backup']);

    return [
        'ram' => fn (OrderBuilder $b) => $b->chooseOption($ram),
        'ips' => fn (OrderBuilder $b) => $b->chooseOption($ips, 3),
        'free' => fn (OrderBuilder $b) => $b->chooseOption($free),
        'ram at override' => fn (OrderBuilder $b) => $b->chooseOption($ram, 1, 211),
        'backup' => fn (OrderBuilder $b) => $b->bookAddon($backup),
        'backup at override' => fn (OrderBuilder $b) => $b->bookAddon($backup, 2, 167),
        'two' => fn (OrderBuilder $b) => $b->chooseOption($ram)->bookAddon($backup),
        'discounted' => fn (OrderBuilder $b) => $b->chooseOption($ram)->discount(DiscountSpec::percent('15', 'Launch', terms: 2)),
    ];
}

function qvAccount(): BillingAccount
{
    return BillingAccount::create(['owner_type' => 'user', 'owner_id' => '1', 'currency' => 'EUR']);
}

/**
 * Every variant's quote is the one quote() gives for the same cart.
 *
 * @param  Closure():OrderBuilder  $cart
 */
function qvExpectParity(Closure $cart, array $variants): void
{
    [$base, $quotes] = $cart()->quoteVariants($variants);

    expect($base->toArray())->toBe($cart()->quote()->toArray())
        ->and(array_keys($quotes))->toBe(array_keys($variants));

    foreach ($variants as $key => $variant) {
        $alone = $cart();
        $variant($alone);

        expect($quotes[$key]->toArray())->toBe($alone->quote()->toArray(), "variant {$key}");
    }
}

beforeEach(fn () => test()->travelTo(CarbonImmutable::parse('2026-06-17T09:30:00Z')));

it('quotes each variant as quote() quotes the same cart', function () {
    $base = qvPrice(1190, null, 'recurring', ['setup_fee_minor' => 501]);
    $account = qvAccount();
    $other = qvPrice(449);

    qvExpectParity(
        fn () => Meteric::createOrder()->account($account)->tax(new TaxContext(countryCode: 'DE'))
            ->add($other)->add($base),
        qvVariants($base),
    );
});

it('quotes variants on a prorated first period and an overridden base', function () {
    $base = qvPrice(1190);
    $account = qvAccount();

    qvExpectParity(
        fn () => Meteric::createOrder()->account($account)->tax(new TaxContext(countryCode: 'DE'))
            ->anchor(AnchorMode::FixedDay, 1)->add($base)->overridePrice(997),
        qvVariants($base),
    );
});

it('quotes variants of a base billed in arrears', function () {
    $base = qvPrice(1190, null, 'recurring', ['billing_mode' => 'in_arrears']);
    $account = qvAccount();

    qvExpectParity(fn () => Meteric::createOrder()->account($account)->tax(new TaxContext(countryCode: 'DE'))->add($base), qvVariants($base));
});

it('quotes variants of a trial', function () {
    $base = qvPrice(1190, null, 'recurring', ['setup_fee_minor' => 501]);
    $account = qvAccount();

    qvExpectParity(fn () => Meteric::createOrder()->account($account)->trialDays(14)->add($base), qvVariants($base));
});

it('refuses a variant that changes more than the last item\'s extras', function (string $change) {
    $base = qvPrice(1190);
    $variant = match ($change) {
        'another item' => fn (OrderBuilder $b) => $b->add(qvPrice(100)),
        'a price override' => fn (OrderBuilder $b) => $b->overridePrice(100),
        'a trial' => fn (OrderBuilder $b) => $b->trialDays(7),
    };

    Meteric::createOrder()->account(qvAccount())->add($base)->quoteVariants([$variant]);
})->with(['another item', 'a price override', 'a trial'])->throws(LogicException::class);
