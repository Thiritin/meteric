<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Meteric\Enums\ChargeState;
use Meteric\Enums\ItemState;
use Meteric\Exceptions\TermNotPriced;
use Meteric\Facades\Meteric;
use Meteric\Models\BillingAccount;
use Meteric\Models\Charge;
use Meteric\Models\Price;
use Meteric\Models\Product;
use Meteric\Models\SubscriptionItem;

uses(RefreshDatabase::class);

function periodsPrice(int $minor, array $extra = []): Price
{
    $product = Product::create(['type' => 'addon', 'slug' => 'ap-'.uniqid(), 'name' => 'Instalment', 'pricing_model' => 'fixed']);

    return Price::create([
        'product_id' => $product->id, 'currency' => 'EUR', 'amount_minor' => $minor,
        'pricing_model' => 'fixed', 'interval' => 'month', 'interval_count' => 1, ...$extra,
    ]);
}

function periodsItem(): SubscriptionItem
{
    $acc = BillingAccount::create(['owner_type' => 'user', 'owner_id' => '1', 'currency' => 'EUR']);

    return Meteric::subscribe()->account($acc)
        ->at(CarbonImmutable::parse('2026-06-01T00:00:00Z'))
        ->add(periodsPrice(4900), 1)
        ->create()->items->first();
}

function periodsRenew(SubscriptionItem $item, string $at): void
{
    Meteric::renew($item->subscription->refresh(), CarbonImmutable::parse($at));
}

it('bills the agreed number of periods and then ends', function () {
    $item = periodsItem();
    $addon = Meteric::addAddonForPeriods($item, periodsPrice(8000), 2, at: CarbonImmutable::parse('2026-06-16T00:00:00Z'));

    expect($addon->billedCharges()->count())->toBe(0)->and($addon->periodsLeft())->toBe(2);

    periodsRenew($item, '2026-07-01T00:00:00Z');
    periodsRenew($item, '2026-08-01T00:00:00Z');

    expect($addon->billedCharges()->sum('amount_minor'))->toEqual(16000)
        ->and($addon->periodsLeft())->toBe(0)
        ->and($addon->refresh()->state)->toBe(ItemState::Active);

    periodsRenew($item, '2026-09-01T00:00:00Z');

    expect($addon->billedCharges()->count())->toBe(2)
        ->and($addon->refresh()->state)->toBe(ItemState::Canceled)
        ->and(Charge::where('origin_id', $item->id)->count())->toBe(4);
});

it('bills a period in arrears whole and once when a change splits it', function () {
    $acc = BillingAccount::create(['owner_type' => 'user', 'owner_id' => '1', 'currency' => 'EUR']);
    $item = Meteric::subscribe()->account($acc)
        ->at(CarbonImmutable::parse('2026-06-01T00:00:00Z'))
        ->add(periodsPrice(4900, ['billing_mode' => 'in_arrears']), 1)
        ->create()->items->first();
    $addon = Meteric::addAddonForPeriods($item, periodsPrice(8000), 2, at: CarbonImmutable::parse('2026-06-11T00:00:00Z'));
    Meteric::addAddon($item->refresh(), periodsPrice(300), at: CarbonImmutable::parse('2026-06-16T00:00:00Z'));

    expect($addon->billedCharges()->count())->toBe(0);

    periodsRenew($item, '2026-07-01T00:00:00Z');

    expect($addon->billedCharges()->pluck('amount_minor')->all())->toBe([8000]);

    periodsRenew($item, '2026-08-01T00:00:00Z');
    periodsRenew($item, '2026-09-01T00:00:00Z');

    expect($addon->billedCharges()->pluck('amount_minor')->all())->toBe([8000, 8000]);
});

it('bills a voided period again', function () {
    $item = periodsItem();
    $addon = Meteric::addAddonForPeriods($item, periodsPrice(8000), 1, at: CarbonImmutable::parse('2026-06-16T00:00:00Z'));
    periodsRenew($item, '2026-07-01T00:00:00Z');
    $addon->billedCharges()->first()->forceFill(['state' => ChargeState::Void])->save();

    expect($addon->periodsLeft())->toBe(1);

    periodsRenew($item, '2026-08-01T00:00:00Z');

    expect($addon->billedCharges()->count())->toBe(1)->and($addon->periodsLeft())->toBe(0);
});

it('refuses a price it cannot bill whole periods of', function (array $extra) {
    Meteric::addAddonForPeriods(periodsItem(), periodsPrice(8000, $extra), 2, at: CarbonImmutable::parse('2026-06-16T00:00:00Z'));
})->with([
    'another term' => [['interval' => 'year']],
    'a setup fee' => [['setup_fee_minor' => 500]],
])->throws(InvalidArgumentException::class);

it('refuses another term while periods are left', function () {
    $item = periodsItem();
    Meteric::addAddonForPeriods($item, periodsPrice(8000), 2, at: CarbonImmutable::parse('2026-06-16T00:00:00Z'));
    $year = Price::create(['product_id' => $item->product_id, 'currency' => 'EUR', 'amount_minor' => 50000, 'pricing_model' => 'fixed', 'interval' => 'year', 'interval_count' => 1]);

    Meteric::switchTerm($item->refresh(), $year, CarbonImmutable::parse('2026-06-16T00:00:00Z'));
})->throws(TermNotPriced::class);
