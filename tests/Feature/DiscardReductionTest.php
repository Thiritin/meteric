<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Meteric\Enums\DowngradePolicy;
use Meteric\Enums\FirstPeriodPolicy;
use Meteric\Enums\ItemState;
use Meteric\Enums\LineKind;
use Meteric\Enums\OptionType;
use Meteric\Facades\Meteric;
use Meteric\Models\BillingAccount;
use Meteric\Models\Charge;
use Meteric\Models\CreditNote;
use Meteric\Models\Price;
use Meteric\Models\Product;
use Meteric\Models\SubscriptionItem;

uses(RefreshDatabase::class);

function drPrice(int $minor, string $model = 'fixed', string $interval = 'month', ?Product $product = null): Price
{
    $product ??= Product::create(['type' => 'addon', 'slug' => 'dr-'.uniqid(), 'name' => 'Extra', 'pricing_model' => $model]);

    return Price::create([
        'product_id' => $product->id, 'currency' => 'EUR', 'amount_minor' => $minor,
        'pricing_model' => $model, 'interval' => $interval, 'interval_count' => 1,
    ]);
}

function drItem(?Price $price = null): SubscriptionItem
{
    $acc = BillingAccount::create(['owner_type' => 'user', 'owner_id' => '1', 'currency' => 'EUR']);

    return Meteric::subscribe()->account($acc)
        ->firstPeriod(FirstPeriodPolicy::FullPeriod)
        ->at(CarbonImmutable::parse('2026-06-01T00:00:00Z'))
        ->add($price ?? drPrice(3000))
        ->create()->items->first();
}

function drAt(): CarbonImmutable
{
    return CarbonImmutable::parse('2026-06-16T00:00:00Z');
}

function drCredits(): int
{
    return Charge::where('kind', LineKind::Credit->value)->count();
}

it('removes an addon without a credit under Discard', function () {
    $addon = Meteric::addAddon(drItem(), drPrice(1000), at: drAt());

    Meteric::removeAddon($addon, drAt(), DowngradePolicy::Discard);

    expect($addon->fresh()->state)->toBe(ItemState::Canceled)->and(drCredits())->toBe(0);
});

it('forfeits a removed addon by default', function () {
    $addon = Meteric::addAddon(drItem(), drPrice(1000), at: drAt());

    Meteric::removeAddon($addon, drAt());

    expect($addon->fresh()->state)->toBe(ItemState::Canceled)
        ->and(drCredits())->toBe(0)
        ->and(CreditNote::count())->toBe(0);
});

it('swaps a group addon without crediting the old one under Discard', function () {
    $item = drItem();
    Meteric::addAddon($item, drPrice(2000), group: 'tier', at: drAt());

    $before = (int) Charge::sum('amount_minor');

    Meteric::addAddon($item, drPrice(1000), group: 'tier', at: drAt(), downgrade: DowngradePolicy::Discard);

    expect(drCredits())->toBe(0)
        ->and((int) Charge::sum('amount_minor'))->toBe($before)
        ->and($item->addons()->where('state', ItemState::Active->value)->count())->toBe(1);
});

it('charges a group swap up only the difference under Discard', function () {
    $item = drItem();
    Meteric::addAddon($item, drPrice(1000), group: 'tier', at: drAt());
    $before = (int) Charge::sum('amount_minor');

    Meteric::addAddon($item, drPrice(3000), group: 'tier', at: drAt(), downgrade: DowngradePolicy::Discard);

    // Half of June left: half of 3000 - 1000.
    expect(drCredits())->toBe(0)
        ->and((int) Charge::sum('amount_minor') - $before)->toBe(1000);
});

it('shrinks an addon without a credit under Discard but still charges growth', function () {
    $addon = Meteric::addAddon(drItem(), drPrice(10, 'per_unit'), qty: 100, at: drAt());

    Meteric::setAddonQuantity($addon, 50, drAt(), DowngradePolicy::Discard);
    Meteric::setAddonQuantity($addon->fresh(), 80, drAt(), DowngradePolicy::Discard);

    expect(drCredits())->toBe(0)
        ->and(Charge::where('origin_id', $addon->id)->where('kind', LineKind::Addon->value)->count())->toBe(2)
        ->and($addon->fresh()->quantity)->toBe(80.0);
});

it('lowers an option without a credit under Discard', function () {
    $item = drItem();
    $price = drPrice(200, 'per_unit');
    Meteric::setOption($item, 'slots', '4', OptionType::Quantity->value, $price, 4, drAt());

    Meteric::setOption($item, 'slots', '2', OptionType::Quantity->value, $price, 2, drAt(), downgrade: DowngradePolicy::Discard);

    expect(drCredits())->toBe(0)->and($item->options()->first()->quantity)->toBe(2.0);
});

it('lowers the base quantity without a credit under Discard', function () {
    $item = drItem();

    Meteric::setQuantity($item, 0.5, drAt(), DowngradePolicy::Discard);

    expect(drCredits())->toBe(0)->and($item->fresh()->quantity)->toBe(0.5);
});

it('switches term without the unused credit under Discard', function () {
    $product = Product::create(['type' => 'vps', 'slug' => 'drt-'.uniqid(), 'name' => 'VPS', 'pricing_model' => 'fixed']);
    $item = drItem(drPrice(3000, product: $product));

    $item = Meteric::switchTerm($item, drPrice(30000, interval: 'year', product: $product), drAt(), DowngradePolicy::Discard);

    expect($item->current_period->start->toIso8601String())->toBe('2026-06-16T00:00:00+00:00')
        ->and(drCredits())->toBe(0)
        ->and((int) Charge::sum('amount_minor'))->toBe(3000 + 30000);
});

it('refuses a plan-change policy on an item change', function () {
    $addon = Meteric::addAddon(drItem(), drPrice(1000), at: drAt());

    Meteric::removeAddon($addon, drAt(), DowngradePolicy::Defer);
})->throws(InvalidArgumentException::class);

it('forfeits every unnamed reduction when the configured default is discard', function () {
    config(['meteric.proration.downgrade' => 'discard']);
    $product = Product::create(['type' => 'vps', 'slug' => 'drc-'.uniqid(), 'name' => 'VPS', 'pricing_model' => 'fixed']);
    $item = drItem(drPrice(3000, product: $product));
    $addon = Meteric::addAddon($item, drPrice(1000), at: drAt());

    Meteric::removeAddon($addon, drAt());
    Meteric::rebasePeriod($item->fresh(), CarbonImmutable::parse('2026-06-21T00:00:00Z'), prorate: true, at: drAt());
    Meteric::switchTerm($item->fresh(), drPrice(30000, interval: 'year', product: $product), drAt());

    expect(drCredits())->toBe(0);
});

it('forfeits a prorated shortening under Discard', function () {
    $item = drItem();

    Meteric::rebasePeriod($item, CarbonImmutable::parse('2026-06-21T00:00:00Z'), prorate: true, at: drAt(), downgrade: DowngradePolicy::Discard);

    expect(drCredits())->toBe(0)
        ->and($item->fresh()->current_period->end->toIso8601String())->toBe('2026-06-21T00:00:00+00:00');
});
