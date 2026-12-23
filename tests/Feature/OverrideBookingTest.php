<?php

declare(strict_types=1);

use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Meteric\Enums\DowngradePolicy;
use Meteric\Enums\FirstPeriodPolicy;
use Meteric\Enums\LineKind;
use Meteric\Enums\OptionType;
use Meteric\Enums\UpgradePolicy;
use Meteric\Facades\Meteric;
use Meteric\Models\Addon;
use Meteric\Models\BillingAccount;
use Meteric\Models\Charge;
use Meteric\Models\MeterDimension;
use Meteric\Models\Price;
use Meteric\Models\Product;
use Meteric\Models\ProductAddon;
use Meteric\Models\ProductOption;
use Meteric\Models\ProductOptionValue;
use Meteric\Models\Subscription;
use Meteric\Models\SubscriptionItem;
use Meteric\Support\Period;

uses(RefreshDatabase::class);

function obAccount(): BillingAccount
{
    return BillingAccount::create(['owner_type' => 'user', 'owner_id' => '1', 'currency' => 'EUR']);
}

function obPrice(int $minor, ?string $productId = null, string $purpose = 'recurring'): Price
{
    $productId ??= Product::create(['type' => 'vps', 'slug' => 'ob-'.uniqid(), 'name' => 'VPS '.$minor, 'pricing_model' => 'fixed'])->id;

    return Price::create([
        'product_id' => $productId, 'currency' => 'EUR', 'amount_minor' => $minor, 'purpose' => $purpose,
        'pricing_model' => 'fixed', 'interval' => 'month', 'interval_count' => 1, 'billing_mode' => 'in_advance',
    ]);
}

function obItem(Price $base): SubscriptionItem
{
    $subscription = Meteric::subscribe()->account(obAccount())->at(CarbonImmutable::parse('2026-06-01Z'))
        ->add($base, 1, null, label: 'web1.example')->create();

    return $subscription->items->first()->setRelation('subscription', $subscription);
}

function obJuly(SubscriptionItem $item, LineKind $kind): int
{
    Meteric::renew($item->subscription->fresh(), CarbonImmutable::parse('2026-07-02Z'));

    return (int) Charge::where('subscription_id', $item->subscription_id)
        ->whereRaw("lower(covers) = '2026-07-01 00:00:00+00'")
        ->where('kind', $kind->value)
        ->sum('amount_minor');
}

function obOptionValue(Price $base, int $minor): ProductOptionValue
{
    $option = ProductOption::create(['product_id' => $base->product_id, 'key' => 'ips', 'type' => OptionType::Quantity->value, 'min_qty' => 0, 'max_qty' => 8]);

    return ProductOptionValue::create(['option_id' => $option->id, 'value' => 'ipv4', 'price_id' => obPrice($minor, $base->product_id, 'option')->id]);
}

it('keeps the metadata of the price an override replaces', function () {
    $price = obPrice(1000);
    $price->update(['metadata' => ['mode' => 'contract']]);

    $override = $price->asOverride(1300, usagePercent: '80')->fresh();
    $again = $override->asOverride(1500)->fresh();

    expect($override->metadata)->toEqual(['mode' => 'contract', 'overrides_price_id' => $price->id, 'usage_percent' => '80'])
        ->and($again->metadata)->toEqual(['mode' => 'contract', 'overrides_price_id' => $price->id]);
});

it('books an addon at an override price and renews it there', function () {
    $item = obItem(obPrice(1000));
    $ram = obPrice(400, null, 'addon');

    $addon = Meteric::addAddon($item, $ram->override(250), 'ram', 2, CarbonImmutable::parse('2026-06-01Z'));

    expect($addon->price_id)->toBe($ram->id)
        ->and($addon->fresh()->hasPriceOverride())->toBeTrue()
        ->and(obJuly($item, LineKind::Addon))->toBe(500);
});

it('chooses an option at an override amount and renews it there', function () {
    $base = obPrice(1000);
    $item = obItem($base);

    Meteric::chooseOption($item, obOptionValue($base, 300), 2, CarbonImmutable::parse('2026-06-01Z'), overrideMinor: 200);

    expect(obJuly($item, LineKind::Option))->toBe(400);
});

it('changes plan onto an override and keeps billing it', function () {
    $item = obItem(obPrice(1000));
    $bigger = obPrice(3000);

    Meteric::changePlan($item->fresh()->setRelation('subscription', $item->subscription), $bigger->override(2000),
        upgrade: UpgradePolicy::Prorate, at: CarbonImmutable::parse('2026-06-16Z'));

    $prorated = Charge::where('subscription_id', $item->subscription_id)->where('kind', LineKind::Prorated->value)->sum('amount_minor');

    // Half of June left: half of 2000 - 1000, not of 3000 - 1000.
    expect((int) $prorated)->toBe(500)
        ->and($item->fresh()->price_id)->toBe($bigger->id)
        ->and(obJuly($item, LineKind::Recurring))->toBe(2000);
});

it('lands a deferred change from one override onto another on the new term', function () {
    $item = obItem($monthly = obPrice(1000));
    Meteric::changePlan($item->fresh()->setRelation('subscription', $item->subscription), $monthly->override(800),
        downgrade: DowngradePolicy::Discard, at: CarbonImmutable::parse('2026-06-16Z'));
    $yearly = Price::create([
        'product_id' => $monthly->product_id, 'currency' => 'EUR', 'amount_minor' => 10000, 'purpose' => 'recurring',
        'pricing_model' => 'fixed', 'interval' => 'year', 'interval_count' => 1, 'billing_mode' => 'in_advance',
    ]);

    Meteric::changePlan($item->fresh()->setRelation('subscription', $item->subscription), $yearly->override(8000),
        DowngradePolicy::Defer, UpgradePolicy::Defer, CarbonImmutable::parse('2026-06-20Z'));

    expect(obJuly($item, LineKind::Recurring))->toBe(8000)
        ->and($item->fresh()->current_period->end->toDateString())->toBe('2027-07-01');
});

it('orders addons, options and the plan at overrides and materializes them', function () {
    $base = obPrice(1000);
    $ram = obPrice(400, null, 'addon');
    $value = obOptionValue($base, 300);

    test()->travelTo(CarbonImmutable::parse('2026-06-01T00:00:00Z'));
    $basket = fn () => Meteric::createOrder()->account(obAccount())->firstPeriod(FirstPeriodPolicy::FullPeriod)
        ->add($base, 1, label: 'web1.example')->overridePrice(800, usagePercent: '80')
        ->addon($ram->override(250), 'ram', 2)
        ->chooseOption($value, 2, 200);

    $quote = $basket()->quote();
    $order = $basket()->create();
    $paid = Meteric::payOrder($order, Money::ofMinor($order->total_minor, 'EUR'), 'pi_1');
    $subscription = Subscription::findOrFail($paid->subscription_id);
    $item = $subscription->items()->first()->setRelation('subscription', $subscription);

    expect($quote->dueNowSubtotal->getMinorAmount()->toInt())->toBe(800 + 500 + 400)
        ->and($item->price->usagePercent())->toBe('80')
        ->and($item->addons()->first()->hasPriceOverride())->toBeTrue()
        ->and($item->options()->first()->price_id)->toBe($value->price_id)
        ->and(obJuly($item, LineKind::Recurring))->toBe(800)
        ->and((int) Charge::where('kind', LineKind::Addon->value)->whereRaw("lower(covers) = '2026-07-01 00:00:00+00'")->sum('amount_minor'))->toBe(500)
        ->and((int) Charge::where('kind', LineKind::Option->value)->whereRaw("lower(covers) = '2026-07-01 00:00:00+00'")->sum('amount_minor'))->toBe(400);
});

it('books a catalog addon on an order at an override amount', function () {
    $base = obPrice(1000);
    $ram = obPrice(400, null, 'addon');
    $row = ProductAddon::create(['product_id' => $base->product_id, 'addon_product_id' => $ram->product_id, 'group_key' => 'ram']);

    test()->travelTo(CarbonImmutable::parse('2026-06-01T00:00:00Z'));
    $basket = fn () => Meteric::createOrder()->account(obAccount())->firstPeriod(FirstPeriodPolicy::FullPeriod)
        ->add($base)->bookAddon($row, 2, 250);
    $quote = $basket()->quote();
    $order = $basket()->create();
    $paid = Meteric::payOrder($order, Money::ofMinor($order->total_minor, 'EUR'), 'pi_1');
    $item = Subscription::findOrFail($paid->subscription_id)->items()->first();

    expect($quote->dueNowSubtotal->getMinorAmount()->toInt())->toBe(1000 + 500)
        ->and($item->addons()->first()->price->amount_minor)->toBe(250)
        ->and($item->addons()->first()->price_id)->toBe($ram->id);
});

it('rates usage at the share the override pays', function () {
    $base = obPrice(0);
    MeterDimension::create([
        'product_id' => $base->product_id, 'key' => 'traffic', 'unit' => 'GB',
        'aggregation' => 'sum', 'rate' => '0.500000', 'currency' => 'EUR', 'included_qty' => 0,
    ]);
    $item = obItem($base);
    Meteric::overridePrice($item, 0, usagePercent: '80');

    Meteric::recordUsage($item->fresh(), 'traffic', 25, CarbonImmutable::parse('2026-06-10Z'));
    $charges = Meteric::rollupUsage($item->fresh(), new Period(CarbonImmutable::parse('2026-06-01Z'), CarbonImmutable::parse('2026-07-01Z')));

    // 25 GB x 0.50 = 12.50, at 80 %.
    expect($charges[0]->amount_minor)->toBe(1000)
        ->and($charges[0]->unit_rate)->toBe('0.40000000');
});

it('overrides a booked addon and clears it back to the catalog', function () {
    $item = obItem(obPrice(1000));
    $addon = Meteric::addAddon($item, obPrice(400, null, 'addon'), 'ram', 2, CarbonImmutable::parse('2026-06-01Z'));

    $overridden = Meteric::overridePrice($addon, 150);

    expect($overridden)->toBeInstanceOf(Addon::class)
        ->and($overridden->price->amount_minor)->toBe(150)
        ->and(obJuly($item, LineKind::Addon))->toBe(300)
        ->and(Meteric::clearPriceOverride($overridden)->price->amount_minor)->toBe(400);
});

it('overrides a booked option until it is chosen again', function () {
    $base = obPrice(1000);
    $item = obItem($base);
    $value = obOptionValue($base, 300);
    $option = Meteric::chooseOption($item, $value, 2, CarbonImmutable::parse('2026-06-01Z'));

    Meteric::overridePrice($option, 100);

    expect(obJuly($item, LineKind::Option))->toBe(200);

    $rebooked = Meteric::chooseOption($item->fresh(), $value, 3, CarbonImmutable::parse('2026-07-02Z'));

    expect($rebooked->fresh()->hasPriceOverride())->toBeFalse()
        ->and($rebooked->fresh()->price->amount_minor)->toBe(300);
});
