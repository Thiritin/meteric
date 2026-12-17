<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Meteric\Contracts\UsageAllowance;
use Meteric\Enums\FirstPeriodPolicy;
use Meteric\Enums\LineKind;
use Meteric\Facades\Meteric;
use Meteric\Models\BillingAccount;
use Meteric\Models\Charge;
use Meteric\Models\MeterDimension;
use Meteric\Models\Price;
use Meteric\Models\Product;
use Meteric\Models\SubscriptionItem;
use Meteric\Support\Period;
use Meteric\Usage\UsageRollup;

uses(RefreshDatabase::class);

/** A monthly item from 1 June 2026 with 60 GB included at 0.10 and 100 GB recorded on 5 June. */
function allowanceItem(): SubscriptionItem
{
    $product = Product::create(['type' => 'vps', 'slug' => 'allow-'.uniqid(), 'name' => 'VPS', 'pricing_model' => 'fixed']);
    MeterDimension::create([
        'product_id' => $product->id, 'key' => 'traffic', 'unit' => 'GB',
        'aggregation' => 'sum', 'rate' => '0.10000000', 'currency' => 'EUR', 'included_qty' => 60,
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

    Meteric::recordUsage($item, 'traffic', 100, CarbonImmutable::parse('2026-06-05T00:00:00Z'), 'allow-u1');

    return $item;
}

function bindUsageAllowance(float $extra): void
{
    app()->instance(UsageAllowance::class, new class($extra) implements UsageAllowance
    {
        public function __construct(private float $extra) {}

        public function includedFor(SubscriptionItem $item, MeterDimension $dimension): float
        {
            return $dimension->included_qty + $this->extra;
        }
    });
}

dataset('allowance paths', [
    'rollup' => [fn (SubscriptionItem $item) => Meteric::rollupUsage($item, new Period(CarbonImmutable::parse('2026-06-01Z'), CarbonImmutable::parse('2026-07-01Z')))],
    'cancel now' => [fn (SubscriptionItem $item) => Meteric::cancel($item->subscription, 'now', CarbonImmutable::parse('2026-06-16T00:00:00Z'))],
    'term switch' => [fn (SubscriptionItem $item) => Meteric::switchTerm($item, Price::where('product_id', $item->product_id)->where('interval', 'year')->firstOrFail(), CarbonImmutable::parse('2026-06-16T00:00:00Z'))],
]);

it('rates against the product allowance with nothing bound', function (Closure $path) {
    $item = allowanceItem();
    $path($item);

    expect((int) Charge::where('kind', LineKind::Usage->value)->sum('amount_minor'))->toBe(400);
})->with('allowance paths');

it('charges overage only beyond the allowance bound for the item', function (Closure $path) {
    bindUsageAllowance(30);
    $item = allowanceItem();
    $path($item);

    $charge = Charge::where('kind', LineKind::Usage->value)->sole();

    expect($charge->amount_minor)->toBe(100)
        ->and((float) $charge->quantity)->toBe(10.0)
        ->and($charge->metadata['included'])->toEqual(90)
        ->and($charge->metadata['overage'])->toEqual(10);
})->with('allowance paths');

it('raises no charge when the bound allowance covers the usage and leaves the dimension as stored', function () {
    bindUsageAllowance(40);
    $item = allowanceItem();
    $june = new Period(CarbonImmutable::parse('2026-06-01Z'), CarbonImmutable::parse('2026-07-01Z'));

    $rated = app(UsageRollup::class)->rate($item, $june);
    Meteric::rollupUsage($item, $june);

    expect($rated[0]['amount']->getMinorAmount()->toInt())->toBe(0)
        ->and((int) Charge::where('kind', LineKind::Usage->value)->sum('amount_minor'))->toBe(0)
        ->and(MeterDimension::where('product_id', $item->product_id)->sole()->included_qty)->toBe(60.0);
});
