<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Meteric\Charges\ChargeAccruer;
use Meteric\Facades\Meteric;
use Meteric\Models\BillingAccount;
use Meteric\Models\Price;
use Meteric\Models\Product;
use Meteric\Models\SubscriptionItem;
use Meteric\Pricing\DiscountSpec;

uses(RefreshDatabase::class);

function loadedQuotePrice(int $minor, string $type): Price
{
    $product = Product::create(['type' => $type, 'slug' => 'lq-'.uniqid(), 'name' => 'Line', 'pricing_model' => 'fixed']);

    return Price::create([
        'product_id' => $product->id, 'currency' => 'EUR', 'amount_minor' => $minor,
        'pricing_model' => 'fixed', 'interval' => 'month', 'interval_count' => 1,
    ]);
}

it('quotes an item from its loaded addons and discounts as it would by querying them', function () {
    $at = CarbonImmutable::parse('2026-06-01T00:00:00Z');
    test()->travelTo($at);
    $acc = BillingAccount::create(['owner_type' => 'user', 'owner_id' => '1', 'currency' => 'EUR']);
    $item = Meteric::subscribe()->account($acc)->at($at)->add(loadedQuotePrice(3000, 'vps'), 1)->create()->items->first();
    Meteric::addAddon($item, loadedQuotePrice(500, 'addon'), qty: 1, at: $at);
    Meteric::applyDiscount($item, DiscountSpec::percent('20', 'TWENTY'));

    $accruer = app(ChargeAccruer::class);
    $price = $item->price;
    $period = $item->fresh()->current_period;
    $queried = $accruer->quote(SubscriptionItem::find($item->id), $price, $period);

    $loaded = SubscriptionItem::with(['price', 'options', 'addons.price', 'discounts', 'subscription'])->find($item->id);
    DB::enableQueryLog();
    $quoted = $accruer->quote($loaded, $price, $period);
    $reads = collect(DB::getQueryLog())->pluck('query')
        ->filter(fn (string $sql) => str_contains($sql, 'meteric_addons') || str_contains($sql, 'meteric_discounts'));

    expect($quoted->getMinorAmount()->toInt())->toBe($queried->getMinorAmount()->toInt())
        ->and($quoted->getMinorAmount()->toInt())->toBe(2800)
        ->and($reads)->toBeEmpty();
});

it('previews window lines from loaded addons and discounts when asked to', function () {
    $at = CarbonImmutable::parse('2026-06-01T00:00:00Z');
    test()->travelTo($at);
    $acc = BillingAccount::create(['owner_type' => 'user', 'owner_id' => '1', 'currency' => 'EUR']);
    $item = Meteric::subscribe()->account($acc)->at($at)->add(loadedQuotePrice(3000, 'vps'), 1)->create()->items->first();
    Meteric::addAddon($item, loadedQuotePrice(500, 'addon'), qty: 1, at: $at);
    Meteric::applyDiscount($item, DiscountSpec::percent('20', 'TWENTY'));

    $accruer = app(ChargeAccruer::class);
    $price = $item->price;
    $period = $price->recurrence()->period($item->fresh()->current_period->end);
    $sum = fn (array $lines): array => array_map(fn ($m): int => $m->getMinorAmount()->toInt(), $lines);
    $spent = [];
    $queried = $sum($accruer->windowLines(SubscriptionItem::find($item->id), $price, $price->amountFor(1.0), $period, $period, null, $spent));

    $loaded = SubscriptionItem::with(['price', 'options', 'addons.price', 'discounts', 'subscription'])->find($item->id);
    $spent = [];
    DB::enableQueryLog();
    $lines = $sum($accruer->windowLines($loaded, $price, $price->amountFor(1.0), $period, $period, null, $spent, loaded: true));
    $reads = collect(DB::getQueryLog())->pluck('query')
        ->filter(fn (string $sql) => str_contains($sql, 'meteric_addons') || str_contains($sql, 'meteric_discounts'));

    expect($lines)->toBe($queried)
        ->and(array_sum($lines))->toBe(2800)
        ->and($reads)->toBeEmpty();
});

it('reads the prices of an item\'s addons and options in one query each', function () {
    $at = CarbonImmutable::parse('2026-06-01T00:00:00Z');
    test()->travelTo($at);
    $acc = BillingAccount::create(['owner_type' => 'user', 'owner_id' => '1', 'currency' => 'EUR']);
    $item = Meteric::subscribe()->account($acc)->at($at)->add(loadedQuotePrice(3000, 'vps'), 1)->create()->items->first();
    foreach ([500, 700, 900] as $minor) {
        Meteric::addAddon($item, loadedQuotePrice($minor, 'addon'), qty: 1, at: $at);
        Meteric::setOption($item, "extra-{$minor}", '1', 'quantity', loadedQuotePrice($minor, 'addon'), at: $at);
    }

    $bare = SubscriptionItem::with('price')->find($item->id);
    DB::enableQueryLog();
    $gross = app(ChargeAccruer::class)->gross($bare, $bare->price);
    $priceReads = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql) => str_contains($sql, 'from "meteric_prices"'));

    expect($gross->getMinorAmount()->toInt())->toBe(3000 + 2 * (500 + 700 + 900))
        ->and($priceReads)->toHaveCount(2);

    $override = loadedQuotePrice(100, 'addon');
    $item->addons()->update(['price_override_id' => $override->id]);
    $item->options()->update(['price_override_id' => $override->id]);
    $bare = SubscriptionItem::with('price')->find($item->id);
    DB::flushQueryLog();
    $gross = app(ChargeAccruer::class)->gross($bare, $bare->price);
    $priceReads = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql) => str_contains($sql, 'from "meteric_prices"'));

    expect($gross->getMinorAmount()->toInt())->toBe(3000 + 6 * 100)
        ->and($priceReads)->toHaveCount(4);
});
