<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Meteric\Facades\Meteric;
use Meteric\Models\BillingAccount;
use Meteric\Models\MeterDimension;
use Meteric\Models\Price;
use Meteric\Models\Product;
use Meteric\Models\Subscription;
use Meteric\Models\SubscriptionItem;
use Meteric\Support\Period;

uses(RefreshDatabase::class);

const TRAFFIC_TIERS = [
    ['up_to' => 100, 'unit_minor' => 5],    // first 100 GB of overage at €0.05
    ['up_to' => 500, 'unit_minor' => 3],    // 101 to 500 at €0.03
    ['up_to' => null, 'unit_minor' => 1],   // beyond 500 at €0.01
];

function tierDimension(array $overrides): MeterDimension
{
    return MeterDimension::make(array_merge([
        'key' => 'traffic', 'unit' => 'GB', 'aggregation' => 'sum',
        'rate' => '0', 'currency' => 'EUR', 'included_qty' => 0, 'tiers' => TRAFFIC_TIERS,
    ], $overrides));
}

function tierItem(array $dimension): SubscriptionItem
{
    $acc = BillingAccount::create(['owner_type' => 'user', 'owner_id' => '1', 'currency' => 'EUR']);
    $product = Product::create(['type' => 'cloud', 'slug' => 'tier-'.uniqid(), 'name' => 'Cloud', 'pricing_model' => 'metered']);
    MeterDimension::create(array_merge([
        'product_id' => $product->id, 'key' => 'traffic', 'unit' => 'GB',
        'aggregation' => 'sum', 'currency' => 'EUR', 'included_qty' => 0, 'rate' => '0',
    ], $dimension));
    $price = Price::create([
        'product_id' => $product->id, 'currency' => 'EUR', 'amount_minor' => 0,
        'pricing_model' => 'metered', 'interval' => 'month', 'interval_count' => 1, 'billing_mode' => 'in_arrears',
    ]);
    $sub = Subscription::create(['account_id' => $acc->id, 'customer_type' => 'user', 'customer_id' => '1', 'currency' => 'EUR']);

    return SubscriptionItem::create(['subscription_id' => $sub->id, 'product_id' => $product->id, 'price_id' => $price->id, 'quantity' => 1]);
}

it('prices each slice of the overage at its own tier when graduated', function (float $used, int $minor) {
    expect(tierDimension(['pricing_model' => 'tiered'])->amountFor($used)->getMinorAmount()->toInt())->toBe($minor);
})->with([
    'first tier' => [80.0, 400],                       // 80 x 5
    'second tier' => [300.0, 100 * 5 + 200 * 3],       // 1100
    'open tier' => [700.0, 100 * 5 + 400 * 3 + 200],   // 1900
]);

it('prices the whole overage at the tier it lands in when volume', function (float $used, int $minor) {
    expect(tierDimension(['pricing_model' => 'volume'])->amountFor($used)->getMinorAmount()->toInt())->toBe($minor);
})->with([
    'first tier' => [80.0, 400],
    'second tier' => [300.0, 900],
    'open tier' => [700.0, 700],
]);

it('applies tiers to the overage after the allowance', function () {
    $dimension = tierDimension(['pricing_model' => 'tiered', 'included_qty' => 1000]);

    expect($dimension->amountFor(1000)->getMinorAmount()->toInt())->toBe(0)
        ->and($dimension->amountFor(1300)->getMinorAmount()->toInt())->toBe(1100);
});

it('applies tiers to blocks when block_size is set', function () {
    // 250 GB overage in 100 GB blocks is 3 blocks, all in the first tier.
    $dimension = tierDimension(['pricing_model' => 'volume', 'block_size' => 100, 'tiers' => [
        ['up_to' => 5, 'unit_minor' => 400],
        ['up_to' => null, 'unit_minor' => 300],
    ]]);

    expect($dimension->amountFor(250)->getMinorAmount()->toInt())->toBe(1200)
        ->and($dimension->amountFor(650)->getMinorAmount()->toInt())->toBe(2100);
});

it('clamps a tiered charge to the cap', function () {
    expect(tierDimension(['pricing_model' => 'tiered', 'cap_minor' => 1000])->amountFor(700)->getMinorAmount()->toInt())->toBe(1000);
});

it('keeps sub-cent tier rates exact', function () {
    // €0.004 per GB is 0.4 cent; 1250 GB is €5.00.
    $dimension = tierDimension(['pricing_model' => 'volume', 'tiers' => [['up_to' => null, 'unit_minor' => '0.4']]]);

    expect($dimension->amountFor(1250)->getMinorAmount()->toInt())->toBe(500);
});

it('rates by the flat rate when no pricing model is set, even with tiers stored', function () {
    expect(tierDimension(['rate' => '0.05000000'])->amountFor(300)->getMinorAmount()->toInt())->toBe(1500);
});

it('rolls up a tiered dimension with no flat unit rate on the charge', function () {
    $item = tierItem(['pricing_model' => 'tiered', 'tiers' => TRAFFIC_TIERS, 'included_qty' => 100]);
    Meteric::recordUsage($item, 'traffic', 400, CarbonImmutable::parse('2026-06-10Z'));

    $charge = Meteric::rollupUsage($item, new Period(CarbonImmutable::parse('2026-06-01Z'), CarbonImmutable::parse('2026-07-01Z')))[0];

    expect($charge->amount_minor)->toBe(1100)
        ->and((float) $charge->quantity)->toBe(300.0)
        ->and($charge->unit_rate)->toBeNull();
});

it('refuses a tiered dimension without tiers', function () {
    tierItem(['pricing_model' => 'tiered']);
})->throws(QueryException::class);

it('refuses a pricing model a dimension cannot rate by', function () {
    tierItem(['pricing_model' => 'fixed']);
})->throws(QueryException::class);
