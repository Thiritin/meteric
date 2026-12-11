<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Meteric\Enums\DowngradePolicy;
use Meteric\Enums\FirstPeriodPolicy;
use Meteric\Enums\UpgradePolicy;
use Meteric\Facades\Meteric;
use Meteric\Models\BillingAccount;
use Meteric\Models\Invoice;
use Meteric\Models\Price;
use Meteric\Models\Product;
use Meteric\Models\SubscriptionItem;

uses(RefreshDatabase::class);

afterEach(fn () => Carbon::setTestNow());

function ucPrice(int $minor, string $type = 'plan'): Price
{
    $product = Product::create(['type' => $type, 'slug' => 'uc-'.uniqid(), 'name' => 'Plan '.$minor, 'pricing_model' => 'fixed']);

    return Price::create([
        'product_id' => $product->id, 'currency' => 'EUR', 'amount_minor' => $minor,
        'pricing_model' => 'fixed', 'interval' => 'month', 'interval_count' => 1,
    ]);
}

function ucItem(Price $price): SubscriptionItem
{
    Carbon::setTestNow('2026-06-01T00:00:00Z');
    $acc = BillingAccount::create(['owner_type' => 'user', 'owner_id' => '1', 'currency' => 'EUR']);

    $item = Meteric::subscribe()->account($acc)
        ->firstPeriod(FirstPeriodPolicy::FullPeriod)
        ->at(CarbonImmutable::parse('2026-06-01T00:00:00Z'))
        ->add($price)
        ->create()->items->first();

    Meteric::invoicePending($acc);

    return $item;
}

it('lists the invoiced period with the part after the instant', function () {
    $item = ucItem(ucPrice(3000));

    $unused = Meteric::unusedCharges($item, CarbonImmutable::parse('2026-06-16T00:00:00Z'));

    expect($unused)->toHaveCount(1)
        ->and($unused[0]->billedMinor)->toBe(3000)
        ->and($unused[0]->unusedMinor)->toBe(1500)
        ->and($unused[0]->originType)->toBe('subscription_item');
});

it('starts a proration at the change that raised it', function () {
    $item = ucItem(ucPrice(3000));

    Carbon::setTestNow('2026-06-11T00:00:00Z');
    $item = Meteric::changePlan($item, ucPrice(6000), DowngradePolicy::Discard, UpgradePolicy::Prorate);
    Meteric::invoicePending($item->subscription->account);

    $unused = collect(Meteric::unusedCharges($item, CarbonImmutable::parse('2026-06-21T00:00:00Z')));

    // 30 days; the base has 10 of 30 left, the 3000 difference billed for the
    // last 20 days has 10 of those 20 left.
    expect($unused)->toHaveCount(2)
        ->and($unused->pluck('unusedMinor')->all())->toBe([1000, 1000])
        ->and($unused->pluck('invoiceId')->unique())->toHaveCount(2);
});

it('leaves out what a credit note already returned', function () {
    $item = ucItem(ucPrice(3000));
    $at = CarbonImmutable::parse('2026-06-16T00:00:00Z');
    $first = Meteric::unusedCharges($item, $at)[0];

    $invoice = Invoice::find($first->invoiceId);
    Meteric::creditNoteLines($invoice, [['invoice_line_id' => $first->invoiceLineId, 'net_minor' => 1000]]);

    expect(Meteric::unusedCharges($item, $at)[0]->unusedMinor)->toBe(500);

    Meteric::creditNoteLines($invoice, [['invoice_line_id' => $first->invoiceLineId, 'net_minor' => 500]]);

    expect(Meteric::unusedCharges($item, $at))->toBe([]);
});

it('lists nothing that has not been invoiced', function () {
    Carbon::setTestNow('2026-06-01T00:00:00Z');
    $acc = BillingAccount::create(['owner_type' => 'user', 'owner_id' => '1', 'currency' => 'EUR']);
    $item = Meteric::subscribe()->account($acc)
        ->firstPeriod(FirstPeriodPolicy::FullPeriod)
        ->at(CarbonImmutable::parse('2026-06-01T00:00:00Z'))
        ->add(ucPrice(3000))
        ->create()->items->first();

    expect(Meteric::unusedCharges($item, CarbonImmutable::parse('2026-06-16T00:00:00Z')))->toBe([]);
});

it('lists an addon on its own line', function () {
    $item = ucItem(ucPrice(3000));
    Meteric::addAddon($item, ucPrice(1000, 'addon'), at: CarbonImmutable::parse('2026-06-01T00:00:00Z'));
    Meteric::invoicePending($item->subscription->account);

    $unused = collect(Meteric::unusedCharges($item, CarbonImmutable::parse('2026-06-16T00:00:00Z')));

    expect($unused->sum('unusedMinor'))->toBe(2000)
        ->and($unused->pluck('originType')->all())->toContain('addon');
});

it('starts a mid-period addon or option charge at the change that raised it', function () {
    $item = ucItem(ucPrice(3000));

    Carbon::setTestNow('2026-06-11T00:00:00Z');
    Meteric::addAddon($item, ucPrice(3000, 'addon'));
    Meteric::setOption($item, 'location', 'fra', 'choice', ucPrice(3000, 'option'));
    Meteric::invoicePending($item->subscription->account);

    $unused = collect(Meteric::unusedCharges($item, CarbonImmutable::parse('2026-06-21T00:00:00Z')))
        ->whereIn('originType', ['addon', 'item_option']);

    // Each billed 2000 for the last 20 of 30 days, with 10 of those 20 left.
    expect($unused->pluck('billedMinor')->all())->toBe([2000, 2000])
        ->and($unused->pluck('unusedMinor')->all())->toBe([1000, 1000]);
});

it('forgets what a downgrade under Discard gave up', function () {
    $item = ucItem(ucPrice(3000));
    $at = CarbonImmutable::parse('2026-06-16T00:00:00Z');
    $small = ucPrice(1000);

    expect(Meteric::forfeits($item, 'subscription_item', $item->id, $small->amountFor(1), $at)->getMinorAmount()->toInt())->toBe(1000);

    $item = Meteric::changePlan($item, $small, DowngradePolicy::Discard, at: $at);

    expect(Meteric::unusedCharges($item, $at)[0]->unusedMinor)->toBe(500)
        ->and(Meteric::unusedCharges($item, $at->addDays(5))[0]->unusedMinor)->toBe(333)
        ->and(Meteric::forfeits($item, 'subscription_item', $item->id, null, $at)->getMinorAmount()->toInt())->toBe(500);
});

it('counts every period paid ahead', function () {
    $item = ucItem(ucPrice(3000));
    Meteric::renew($item->subscription, $item->current_period->end);
    Meteric::invoicePending($item->subscription->account);

    $at = CarbonImmutable::parse('2026-06-16T00:00:00Z');

    // Half of June and all of July.
    expect(Meteric::forfeits($item->refresh(), 'subscription_item', $item->id, ucPrice(1000)->amountFor(1), $at)->getMinorAmount()->toInt())
        ->toBe(1000 + 2000);
});

it('leaves nothing of an option or addon removed under Discard', function () {
    $item = ucItem(ucPrice(3000));
    $start = CarbonImmutable::parse('2026-06-01T00:00:00Z');
    $at = CarbonImmutable::parse('2026-06-16T00:00:00Z');

    Meteric::setOption($item, 'ram', '2', 'quantity', qty: 2, price: ucPrice(600, 'option'), at: $start);
    Meteric::addAddon($item, ucPrice(1200, 'addon'), 'backups', at: $start);
    Meteric::invoicePending($item->subscription->account);

    // A cheaper member keeps its own value on the charge of the one it replaces.
    $weekly = Meteric::addAddon($item, ucPrice(400, 'addon'), 'backups', at: $at, downgrade: DowngradePolicy::Discard);
    $left = fn (): array => collect(Meteric::unusedCharges($item->refresh(), $at))->pluck('unusedMinor', 'originType')->all();

    expect($left())->toBe(['subscription_item' => 1500, 'item_option' => 600, 'addon' => 200]);

    Meteric::removeAddon($weekly, $at, DowngradePolicy::Discard);
    Meteric::removeOption($item, 'ram', $at, DowngradePolicy::Discard);

    expect($left())->toBe(['subscription_item' => 1500]);
});
