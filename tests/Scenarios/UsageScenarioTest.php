<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Meteric\Enums\Aggregation;
use Meteric\Enums\BillingMode;
use Meteric\Enums\PricingModel;
use Meteric\Facades\Meteric;
use Meteric\Models\Invoice;
use Meteric\Models\MeterDimension;
use Meteric\Models\Price;
use Meteric\Models\SubscriptionItem;
use Meteric\Models\UsageRecord;
use Meteric\Support\Period;
use Meteric\Tests\Scenarios\Story;

uses(RefreshDatabase::class);

function usageMetered(string $name = 'Storage GB'): Price
{
    return Story::plan($name, 0, mode: BillingMode::InArrears, attributes: ['pricing_model' => PricingModel::Metered]);
}

function usageDimension(Price $price, array $attrs = []): MeterDimension
{
    return MeterDimension::create($attrs + [
        'product_id' => $price->product_id, 'key' => 'storage', 'unit' => 'GB',
        'aggregation' => Aggregation::Sum, 'rate' => '0.02000000', 'currency' => 'EUR', 'included_qty' => 100,
    ]);
}

/** Subscribes Acme on 2026-03-10 12:00 and returns the single item. */
function usageSubscribe(Price $price): SubscriptionItem
{
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)->add($price)->create();
    Meteric::invoicePending($acme);

    return $sub->items->first();
}

/** @param array<string, float> $readings occurred_at => quantity */
function usageRecord(SubscriptionItem $item, array $readings): void
{
    foreach ($readings as $at => $quantity) {
        Meteric::recordUsage($item, 'storage', $quantity, CarbonImmutable::parse($at), "storage-{$item->id}-{$at}");
    }
}

function usageInvoices(): array
{
    return Invoice::query()->orderBy('id')->get()->map(fn (Invoice $i) => Story::lines($i))->all();
}

it('bills the closed window by the pricing shape', function (string $shape, array $invoices) {
    $price = $shape === 'usage' ? usageMetered() : Story::plan('Server S', 1000);
    if ($shape !== 'flat') {
        usageDimension($price);
    }
    $item = usageSubscribe($price);
    if ($shape !== 'flat') {
        usageRecord($item, ['2026-03-15' => 150, '2026-04-02' => 90, '2026-04-12' => 30]);
    }

    Story::at('2026-04-10 12:00');
    $this->artisan('meteric:run')->assertSuccessful();

    $last = Invoice::query()->latest('id')->first();
    expect(usageInvoices())->toBe($invoices)
        ->and([$last->subtotal_minor, $last->tax_minor, $last->total_minor])->toBe([$last->subtotal_minor, 0, $last->subtotal_minor]);
})->with([
    // 150 + 90 = 240 GB in the window, 100 included, 140 x 0.02 = 2.80. The 04-12 reading is next window's.
    'flat' => ['flat', [[['Server S', 'recurring', 1000]], [['Server S', 'recurring', 1000]]]],
    'usage-rated' => ['usage', [[['Storage GB', 'usage', 280]]]],
    'flat plus usage' => ['both', [[['Server S', 'recurring', 1000]], [['Server S', 'recurring', 1000], ['Server S', 'usage', 280]]]],
]);

it('combines a window by the dimension aggregation', function (Aggregation $aggregation, int $minor) {
    $price = usageMetered();
    usageDimension($price, ['aggregation' => $aggregation, 'rate' => '0.10000000', 'included_qty' => 0]);
    $item = usageSubscribe($price);
    usageRecord($item, ['2026-03-12' => 40, '2026-03-20' => 70, '2026-04-05' => 55]);

    Story::at('2026-04-10 12:00');
    $charges = Meteric::rollupUsage($item, $item->current_period);

    expect($charges)->toHaveCount(1)
        ->and(Story::lines(Meteric::invoicePending($item->subscription->account)))->toBe([['Storage GB', 'usage', $minor]]);
})->with([
    'delta, summed' => [Aggregation::Sum, (40 + 70 + 55) * 10],
    'peak, max' => [Aggregation::Max, 70 * 10],
    'gauge, last reading' => [Aggregation::Last, 55 * 10],
]);

it('applies the allowance, blocks and cap', function (array $attrs, int $minor) {
    $price = usageMetered();
    usageDimension($price, $attrs + ['rate' => '0.05000000']);
    $item = usageSubscribe($price);
    usageRecord($item, ['2026-03-15' => 240]);

    Story::at('2026-04-10 12:00');
    Meteric::rollupUsage($item, $item->current_period);

    expect(Story::lines(Meteric::invoicePending($item->subscription->account)))->toBe([['Storage GB', 'usage', $minor]]);
})->with([
    'per unit over the allowance' => [['included_qty' => 100], 140 * 5],
    'per started 50 GB block' => [['included_qty' => 100, 'block_size' => 50, 'rate' => '5.00000000'], 3 * 500],
    'capped' => [['included_qty' => 0, 'cap_minor' => 1000], 1000],
    'within the allowance' => [['included_qty' => 300], 0],
]);

it('ignores a usage report repeated under the same key', function () {
    $price = usageMetered();
    usageDimension($price, ['included_qty' => 0]);
    $item = usageSubscribe($price);

    $first = Meteric::recordUsage($item, 'storage', 50, CarbonImmutable::parse('2026-03-15'), 'meter-reading-1');
    $retry = Meteric::recordUsage($item, 'storage', 50, CarbonImmutable::parse('2026-03-15'), 'meter-reading-1');
    $changed = Meteric::recordUsage($item, 'storage', 80, CarbonImmutable::parse('2026-03-16'), 'meter-reading-1');

    Story::at('2026-04-10 12:00');
    $this->artisan('meteric:run')->assertSuccessful();
    $this->artisan('meteric:run')->assertSuccessful();

    expect($retry->id)->toBe($first->id)
        ->and($changed->id)->toBe($first->id)
        ->and((float) $changed->quantity)->toBe(50.0)
        ->and(UsageRecord::count())->toBe(1)
        ->and(usageInvoices())->toBe([[['Storage GB', 'usage', 50 * 2]]]);
});

it('bills a cycle-to-date counter from the latest reading in the billing cycle', function () {
    $price = usageMetered();
    usageDimension($price, ['aggregation' => Aggregation::Last, 'included_qty' => 0]);
    $item = usageSubscribe($price);

    Story::at('2026-03-20 08:00');
    $cycle = Meteric::billingCycle($item);
    usageRecord($item, ['2026-03-20 08:00' => 30]);
    Story::at('2026-04-08 08:00');
    usageRecord($item, ['2026-04-08 08:00' => 75]);

    Story::at('2026-04-10 12:00');
    $this->artisan('meteric:run')->assertSuccessful();
    usageRecord($item->fresh(), ['2026-04-11 08:00' => 5]);

    expect([$cycle->start->toDateTimeString(), $cycle->end->toDateTimeString()])->toBe(['2026-03-10 12:00:00', '2026-04-10 12:00:00'])
        ->and(Meteric::billingCycle($item->fresh())->start->toDateTimeString())->toBe('2026-04-10 12:00:00')
        ->and(usageInvoices())->toBe([[['Storage GB', 'usage', 75 * 2]]]);
});

it('bills usage that arrives after its window was rolled up as a late charge', function () {
    $price = usageMetered();
    usageDimension($price, ['rate' => '0.10000000', 'included_qty' => 0, 'cap_minor' => 1000]);
    $item = usageSubscribe($price);
    $window = $item->current_period;
    usageRecord($item, ['2026-03-15' => 50]);

    Story::at('2026-04-10 12:00');
    Meteric::rollupUsage($item, $window);
    $account = $item->subscription->account;
    // 50 x 0.10 = 5.00
    expect(Story::lines(Meteric::invoicePending($account)))->toBe([['Storage GB', 'usage', 500]]);

    // Late 80 GB: 130 x 0.10 = 13.00 capped at 10.00, less the 5.00 billed = 5.00.
    usageRecord($item, ['2026-03-20' => 80]);
    Meteric::rollupUsage($item, $window);
    $retry = Meteric::rollupUsage($item, $window);
    expect($retry)->toBe([])
        ->and(Story::lines(Meteric::invoicePending($account)))->toBe([['Storage GB', 'usage', 500]]);

    // At the cap already: 10.00 less 10.00 billed leaves nothing, the record joins the charge.
    usageRecord($item, ['2026-03-25' => 10]);
    expect(Meteric::rollupUsage($item, $window))->toBe([])
        ->and(Meteric::invoicePending($account))->toBeNull()
        ->and(UsageRecord::query()->whereNull('charge_id')->count())->toBe(0);
});

it('spends the allowance once when the first reading and a late one share a window', function () {
    $price = usageMetered();
    usageDimension($price, ['rate' => '0.02000000', 'included_qty' => 100]);
    $item = usageSubscribe($price);
    $window = $item->current_period;
    usageRecord($item, ['2026-03-15' => 60]);

    Story::at('2026-04-10 12:00');
    Meteric::rollupUsage($item, $window);
    usageRecord($item, ['2026-03-20' => 70]);
    Meteric::rollupUsage($item, $window);

    // 60 is inside the 100 allowance and bills nothing. With the late 70, 130 - 100 = 30 x 0.02 = 0.60.
    expect(Story::lines(Meteric::invoicePending($item->subscription->account)))->toBe([['Storage GB', 'usage', 0], ['Storage GB', 'usage', 60]])
        ->and(UsageRecord::query()->whereNull('charge_id')->count())->toBe(0);
});

it('bills late usage of a canceled item on the next document', function () {
    $price = usageMetered();
    usageDimension($price, ['rate' => '0.10000000', 'included_qty' => 0]);
    $item = usageSubscribe($price);
    usageRecord($item, ['2026-03-15' => 50]);

    Story::at('2026-04-01 12:00');
    Meteric::cancel($item->subscription, 'now');
    $window = new Period($item->current_period->start, CarbonImmutable::parse('2026-04-01 12:00'));
    $account = $item->subscription->account;
    // 50 x 0.10 = 5.00 billed at the cancellation.
    expect(Story::lines(Meteric::invoicePending($account)))->toBe([['Storage GB', 'usage', 500]]);

    // A reading of 30 GB for 03-28 arrives later: 30 x 0.10 = 3.00.
    usageRecord($item, ['2026-03-28' => 30]);
    Meteric::rollupUsage($item->refresh(), $window);

    expect(Story::lines(Meteric::invoicePending($account)))->toBe([['Storage GB', 'usage', 300]]);
});
