<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Meteric\Enums\OptionType;
use Meteric\Facades\Meteric;
use Meteric\Models\Addon;
use Meteric\Models\BillingAccount;
use Meteric\Models\ItemOption;
use Meteric\Models\Price;
use Meteric\Models\Product;
use Meteric\Models\ProductOption;
use Meteric\Models\ProductOptionValue;
use Meteric\Models\SubscriptionItem;

uses(RefreshDatabase::class);

it('reads a loaded price back to its product without a query', function () {
    $product = Product::create(['type' => 'vps', 'slug' => 'inv-'.uniqid(), 'name' => 'VPS', 'pricing_model' => 'fixed', 'config' => ['minimum_term_periods' => 3]]);
    Price::create(['product_id' => $product->id, 'currency' => 'EUR', 'amount_minor' => 1000, 'pricing_model' => 'fixed', 'interval' => 'month', 'interval_count' => 1]);
    Price::create(['product_id' => $product->id, 'currency' => 'EUR', 'amount_minor' => 9000, 'pricing_model' => 'fixed', 'interval' => 'year', 'interval_count' => 1]);

    $products = Product::query()->with('prices')->whereKey($product->id)->get();

    DB::enableQueryLog();
    $terms = $products->first()->prices->map(fn (Price $price) => $price->minimumTerm())->all();

    expect(DB::getQueryLog())->toBe([])
        ->and($terms)->toBe([3, 3]);
});

it('reads a loaded option value back to its option without a query', function () {
    $product = Product::create(['type' => 'gameserver', 'slug' => 'inv-'.uniqid(), 'name' => 'Game', 'pricing_model' => 'fixed']);
    $option = ProductOption::create(['product_id' => $product->id, 'key' => 'game', 'label' => 'Game', 'type' => OptionType::Choice]);
    ProductOptionValue::create(['option_id' => $option->id, 'value' => '1', 'label' => 'Minecraft', 'sort' => 0]);
    ProductOptionValue::create(['option_id' => $option->id, 'value' => '2', 'label' => 'Rust', 'sort' => 1, 'active' => false]);

    $options = $product->options()->with('values')->get();

    DB::enableQueryLog();
    $bookable = $options->first()->values->map(fn (ProductOptionValue $value) => $value->isBookable())->all();

    expect(DB::getQueryLog())->toBe([])
        ->and($bookable)->toBe([true, false]);
});

it('reads loaded addons and options back to their item without a query', function () {
    $product = Product::create(['type' => 'vps', 'slug' => 'inv-'.uniqid(), 'name' => 'VPS', 'pricing_model' => 'fixed']);
    $price = Price::create(['product_id' => $product->id, 'currency' => 'EUR', 'amount_minor' => 1000, 'pricing_model' => 'fixed', 'interval' => 'month', 'interval_count' => 1]);
    $account = BillingAccount::create(['owner_type' => 'user', 'owner_id' => '1', 'currency' => 'EUR']);
    $booked = Meteric::subscribe()->account($account)->add($price, 1)->create()->items->first();
    foreach (['cores', 'memory'] as $key) {
        Meteric::addAddon($booked, $price);
        Meteric::setOption($booked, $key, '1', 'quantity', $price);
    }

    $item = SubscriptionItem::with(['price', 'addons', 'options.price', 'options.priceOverride'])->find($booked->id);

    DB::enableQueryLog();
    $amounts = $item->options->map(fn (ItemOption $option) => $option->amount()?->getMinorAmount()->toInt())->all();

    expect(DB::getQueryLog())->toBe([])
        ->and($amounts)->toBe([1000, 1000])
        ->and($item->addons->every(fn (Addon $addon) => $addon->relationLoaded('item') && $addon->item->is($item)))->toBeTrue();
});
