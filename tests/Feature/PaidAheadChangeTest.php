<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Meteric\Charges\ChargeAccruer;
use Meteric\Charges\WindowAmount;
use Meteric\Enums\ChargeState;
use Meteric\Enums\DowngradePolicy;
use Meteric\Enums\FirstPeriodPolicy;
use Meteric\Enums\UpgradePolicy;
use Meteric\Facades\Meteric;
use Meteric\Models\BillingAccount;
use Meteric\Models\BillingPeriod;
use Meteric\Models\Charge;
use Meteric\Models\Price;
use Meteric\Models\Product;
use Meteric\Models\SubscriptionItem;
use Meteric\Pricing\DiscountSpec;

uses(RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-06-01T00:00:00Z'));
afterEach(fn () => Carbon::setTestNow());

function paPrice(int $minor, string $type = 'plan'): Price
{
    $product = Product::create(['type' => $type, 'slug' => 'pa-'.uniqid(), 'name' => 'Plan '.$minor, 'pricing_model' => 'fixed']);

    return Price::create([
        'product_id' => $product->id, 'currency' => 'EUR', 'amount_minor' => $minor,
        'pricing_model' => 'fixed', 'interval' => 'month', 'interval_count' => 1,
    ]);
}

/** June, July and August paid. */
function paItem(Price $price, ?DiscountSpec $discount = null): SubscriptionItem
{
    $item = Meteric::subscribe()
        ->account(BillingAccount::create(['owner_type' => 'user', 'owner_id' => '1', 'currency' => 'EUR']))
        ->firstPeriod(FirstPeriodPolicy::FullPeriod)
        ->at(CarbonImmutable::parse('2026-06-01T00:00:00Z'))
        ->add($price)
        ->create()->items->first();

    foreach (['2026-07-01', '2026-08-01'] as $i => $start) {
        if ($i === 1 && $discount !== null) {
            Meteric::applyDiscount($item, $discount);
        }
        Meteric::renew($item->subscription->fresh(), CarbonImmutable::parse($start.'T00:00:00Z'));
    }
    Meteric::invoicePending($item->subscription->account);

    return $item->refresh();
}

/** @return list<array{string, int}> start of the period and amount of every charge not yet invoiced */
function paPending(): array
{
    return Charge::where('state', ChargeState::Pending->value)->get()
        ->sortBy(fn (Charge $charge): string => $charge->covers->start->toDateString().($charge->amount_minor < 0 ? 'b' : 'a'))
        ->map(fn (Charge $charge): array => [$charge->covers->start->toDateString(), $charge->amount_minor])
        ->values()->all();
}

it('charges a change for every period already paid', function (Closure $change) {
    $item = paItem(paPrice(3000));
    $at = CarbonImmutable::parse('2026-06-16T00:00:00Z');

    $preview = Meteric::previewChange($item, paPrice(1000)->amountFor(1), $at);
    $change($item, $at);

    expect(paPending())->toBe([['2026-06-01', 500], ['2026-07-01', 1000], ['2026-08-01', 1000]])
        ->and(array_map(fn (WindowAmount $w): array => [$w->covers->start->toDateString(), $w->amount->getMinorAmount()->toInt()], $preview))
        ->toBe(paPending());
})->with([
    'plan' => [fn (SubscriptionItem $item, CarbonImmutable $at) => Meteric::changePlan($item, paPrice(4000), upgrade: UpgradePolicy::Prorate, at: $at)],
    'option' => [fn (SubscriptionItem $item, CarbonImmutable $at) => Meteric::setOption($item, 'ram', '2', 'quantity', paPrice(1000, 'option'), at: $at)],
    'addon' => [fn (SubscriptionItem $item, CarbonImmutable $at) => Meteric::addAddon($item, paPrice(1000, 'addon'), at: $at)],
]);

it('charges a quantity raised for every period already paid', function () {
    $at = CarbonImmutable::parse('2026-07-01T00:00:00Z');
    Meteric::setQuantity(paItem(paPrice(1000)), 2, $at);

    expect(paPending())->toBe([['2026-07-01', 1000], ['2026-08-01', 1000]]);
});

it('charges a grown addon and a group swap only their difference', function () {
    $item = paItem(paPrice(3000));
    $at = CarbonImmutable::parse('2026-08-01T00:00:00Z');
    $june = CarbonImmutable::parse('2026-06-16T00:00:00Z');

    $addon = Meteric::addAddon($item, paPrice(400, 'addon'), 'backups', at: $at);
    Meteric::invoicePending($item->subscription->account);

    Meteric::setAddonQuantity($addon, 2, $june);
    expect(paPending())->toBe([['2026-06-01', 200], ['2026-07-01', 400], ['2026-08-01', 400]]);
    Meteric::invoicePending($item->subscription->account);

    Meteric::addAddon($item, paPrice(1200, 'addon'), 'backups', at: $june, downgrade: DowngradePolicy::Discard);
    expect(paPending())->toBe([['2026-06-01', 200], ['2026-07-01', 400], ['2026-08-01', 400]]);
});

it('discounts each period by what reduced that period', function () {
    $item = paItem(paPrice(3000), DiscountSpec::percent('50', 'HALF'));
    $at = CarbonImmutable::parse('2026-06-16T00:00:00Z');

    $lines = app(ChargeAccruer::class)->changeLines($item, Meteric::previewChange($item, paPrice(1000)->amountFor(1), $at));
    Meteric::addAddon($item, paPrice(1000, 'addon'), at: $at);

    expect(paPending())->toBe([['2026-06-01', 500], ['2026-07-01', 1000], ['2026-08-01', 1000], ['2026-08-01', -500]])
        ->and(array_map(fn (array $line): int => $line['amount']->getMinorAmount()->toInt(), $lines))->toBe([500, 1000, 1000, -500]);
});

it('gives up the later periods of a change too', function () {
    $item = paItem(paPrice(3000));
    $at = CarbonImmutable::parse('2026-06-16T00:00:00Z');
    $addon = Meteric::addAddon($item, paPrice(1000, 'addon'), at: $at);
    Meteric::invoicePending($item->subscription->account);

    expect(Meteric::forfeits($item->refresh(), 'addon', $addon->id, at: $at)->getMinorAmount()->toInt())->toBe(2500);
});

it('bills the running period when no row reserves it', function (bool $charged) {
    $item = paItem(paPrice(3000));
    $rows = BillingPeriod::where('item_id', $item->id);
    if ($charged) {
        $rows->whereRaw("lower(covers) < '2026-07-01T00:00:00Z'")->delete();
    } else {
        $rows->delete();
        Charge::where('origin_id', $item->id)->delete();
    }

    Meteric::addAddon($item, paPrice(1000, 'addon'), at: CarbonImmutable::parse('2026-06-16T00:00:00Z'));

    expect(paPending())->toBe([['2026-06-01', 500], ['2026-07-01', 1000], ['2026-08-01', 1000]]);
})->with(['charged' => true, 'imported' => false]);

it('measures a period on another term against the price of the new one', function (bool $reserved) {
    $monthly = paPrice(3000);
    $yearly = paPrice(36500);
    $yearly->update(['interval' => 'year']);
    $item = Meteric::subscribe()
        ->account(BillingAccount::create(['owner_type' => 'user', 'owner_id' => '1', 'currency' => 'EUR']))
        ->firstPeriod(FirstPeriodPolicy::FullPeriod)
        ->at(CarbonImmutable::parse('2026-06-01T00:00:00Z'))
        ->add($monthly)
        ->create()->items->first();
    $item->update(['price_id' => $yearly->id]);
    Meteric::renew($item->subscription->fresh(), CarbonImmutable::parse('2026-07-01T00:00:00Z'));
    if (! $reserved) {
        BillingPeriod::where('item_id', $item->id)->delete();
    }

    $windows = Meteric::previewChange($item->fresh(), $yearly->amountFor(1), CarbonImmutable::parse('2026-06-16T00:00:00Z'));

    expect(array_map(fn (WindowAmount $w): array => [$w->covers->start->toDateString(), $w->amount->getMinorAmount()->toInt()], $windows))
        ->toBe([['2026-06-01', 1500], ['2026-07-01', 36500]]);
})->with([true, false]);
