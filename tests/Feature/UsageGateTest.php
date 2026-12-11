<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Meteric\Contracts\UsageGate;
use Meteric\Enums\FirstPeriodPolicy;
use Meteric\Enums\LineKind;
use Meteric\Facades\Meteric;
use Meteric\Models\BillingAccount;
use Meteric\Models\Charge;
use Meteric\Models\MeterDimension;
use Meteric\Models\Price;
use Meteric\Models\Product;
use Meteric\Models\SubscriptionItem;
use Meteric\Models\UsageRecord;
use Meteric\Support\Period;
use Meteric\Usage\UsageRollup;

uses(RefreshDatabase::class);

/** A monthly item from 1 June 2026 with 100 GB of traffic at 0.10 recorded on 5 June. */
function gatedItem(): SubscriptionItem
{
    $product = Product::create(['type' => 'vps', 'slug' => 'gate-'.uniqid(), 'name' => 'VPS', 'pricing_model' => 'fixed']);
    MeterDimension::create([
        'product_id' => $product->id, 'key' => 'traffic', 'unit' => 'GB',
        'aggregation' => 'sum', 'rate' => '0.10000000', 'currency' => 'EUR', 'included_qty' => 0,
    ]);
    foreach (['month' => 3000, 'year' => 30000] as $interval => $minor) {
        Price::create([
            'product_id' => $product->id, 'currency' => 'EUR', 'amount_minor' => $minor,
            'pricing_model' => 'fixed', 'interval' => $interval, 'interval_count' => 1,
        ]);
    }
    $account = BillingAccount::create(['owner_type' => 'user', 'owner_id' => '1', 'currency' => 'EUR']);
    $item = Meteric::subscribe()->account($account)
        ->firstPeriod(FirstPeriodPolicy::FullPeriod)
        ->at(CarbonImmutable::parse('2026-06-01T00:00:00Z'))
        ->add($product->prices()->where('interval', 'month')->firstOrFail())
        ->create()->items()->firstOrFail();

    Meteric::recordUsage($item, 'traffic', 100, CarbonImmutable::parse('2026-06-05T00:00:00Z'), 'gate-u1');

    return $item;
}

function bindUsageGate(bool $bills): void
{
    app()->instance(UsageGate::class, new class($bills) implements UsageGate
    {
        public function __construct(private bool $bills) {}

        public function billsUsage(SubscriptionItem $item): bool
        {
            return $this->bills;
        }
    });
}

function yearlyOf(SubscriptionItem $item): Price
{
    return Price::where('product_id', $item->product_id)->where('interval', 'year')->firstOrFail();
}

dataset('charging paths', [
    'rollup' => [fn (SubscriptionItem $item) => Meteric::rollupUsage($item, new Period(CarbonImmutable::parse('2026-06-01Z'), CarbonImmutable::parse('2026-07-01Z')))],
    'cancel now' => [fn (SubscriptionItem $item) => Meteric::cancel($item->subscription, 'now', CarbonImmutable::parse('2026-06-16T00:00:00Z'))],
    'term switch' => [fn (SubscriptionItem $item) => Meteric::switchTerm($item, yearlyOf($item), CarbonImmutable::parse('2026-06-16T00:00:00Z'))],
    'catch-up' => [fn (SubscriptionItem $item) => Meteric::switchTerm($item, yearlyOf($item), CarbonImmutable::parse('2026-07-10T00:00:00Z'))],
]);

it('bills usage with no gate bound', function (Closure $path) {
    $item = gatedItem();
    $path($item);

    expect((int) Charge::where('kind', LineKind::Usage->value)->sum('amount_minor'))->toBe(1000);
})->with('charging paths');

it('bills usage the gate allows', function (Closure $path) {
    bindUsageGate(true);
    $item = gatedItem();
    $path($item);

    expect((int) Charge::where('kind', LineKind::Usage->value)->sum('amount_minor'))->toBe(1000);
})->with('charging paths');

it('raises no usage charge for an item the gate refuses and keeps its usage', function (Closure $path) {
    bindUsageGate(false);
    $item = gatedItem();
    $path($item);

    $june = new Period(CarbonImmutable::parse('2026-06-01Z'), CarbonImmutable::parse('2026-07-01Z'));
    $rated = app(UsageRollup::class)->rate($item, $june);

    expect(Charge::where('kind', LineKind::Usage->value)->count())->toBe(0)
        ->and(UsageRecord::where('item_id', $item->id)->whereNull('charge_id')->count())->toBe(1)
        ->and($rated[0]['used'])->toBe(100.0);
})->with('charging paths');

it('previews no usage for an item the gate refuses', function () {
    $item = gatedItem();
    $at = CarbonImmutable::parse('2026-07-10T00:00:00Z');

    expect(Meteric::previewTermSwitch($item, yearlyOf($item), $at)->usageLines)->toHaveCount(1);

    bindUsageGate(false);

    $preview = Meteric::previewTermSwitch($item, yearlyOf($item), $at);
    expect($preview->usageLines)->toBe([])
        ->and($preview->usage->getMinorAmount()->toInt())->toBe(0);
});
