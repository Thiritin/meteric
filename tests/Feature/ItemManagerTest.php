<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Meteric\Enums\DowngradePolicy;
use Meteric\Enums\ItemState;
use Meteric\Enums\LineKind;
use Meteric\Facades\Meteric;
use Meteric\Models\Addon;
use Meteric\Models\BillingAccount;
use Meteric\Models\Charge;
use Meteric\Models\Price;
use Meteric\Models\Product;
use Meteric\Models\SubscriptionItem;

uses(RefreshDatabase::class);

function priced(int $minor, string $model = 'fixed'): Price
{
    $product = Product::create(['type' => 'vps', 'slug' => 's-'.uniqid(), 'name' => 'P', 'pricing_model' => $model]);

    return Price::create([
        'product_id' => $product->id, 'currency' => 'EUR', 'amount_minor' => $minor,
        'pricing_model' => $model, 'interval' => 'month', 'interval_count' => 1,
    ]);
}

/** Active item mid-June (15 of 30 days remaining). */
function midCycleItem(): SubscriptionItem
{
    $acc = BillingAccount::create(['owner_type' => 'user', 'owner_id' => '1', 'currency' => 'EUR']);
    $sub = Meteric::subscribe()->account($acc)
        ->at(CarbonImmutable::parse('2026-06-01T00:00:00Z'))
        ->add(priced(3000), 1)
        ->create();
    $item = $sub->items->first();
    $item->setRelation('subscription', $sub);

    return $item;
}

function changeAt(): CarbonImmutable
{
    return CarbonImmutable::parse('2026-06-16T00:00:00Z'); // 15/30 days left
}

it('prorates an addon booked mid-cycle', function () {
    $item = midCycleItem();
    $ram = priced(1000);

    Meteric::addAddon($item, $ram, group: 'ram', qty: 1, at: changeAt());

    $addonCharge = Charge::where('origin_type', 'addon')->where('kind', LineKind::Addon->value)->first();
    expect($addonCharge->amount_minor)->toBe(500); // 1000 * 15/30
});

it('swaps an addon within a group (credit old + charge new)', function () {
    $item = midCycleItem();
    Meteric::addAddon($item, priced(1000), group: 'ram', qty: 1, at: changeAt());
    $invoice = Meteric::invoicePending($item->subscription->account);
    $new = Meteric::addAddon($item, priced(2000), group: 'ram', qty: 1, at: changeAt(), downgrade: DowngradePolicy::Refund);

    // only one active addon in the group
    expect(Addon::where('item_id', $item->id)->where('state', ItemState::Active->value)->count())->toBe(1);
    // credit note for the removed +1000 (500) and charge for the new +2000 (1000)
    expect($invoice->fresh()->creditNotes()->sole()->amount_minor)->toBe(500)
        ->and(Charge::where('origin_id', $new->id)->sole()->amount_minor)->toBe(1000);
});

it('prorates a configurable option (per-unit slots)', function () {
    $item = midCycleItem();
    $slot = priced(30, 'per_unit'); // €0.30/slot

    Meteric::setOption($item, 'slots', '8', 'quantity', price: $slot, qty: 8, at: changeAt());

    // 8 × €0.30 = €2.40, prorated 15/30 = €1.20
    $optCharge = Charge::where('origin_type', 'item_option')->first();
    expect($optCharge->amount_minor)->toBe(120);
});

it('prorates a base quantity increase', function () {
    $item = midCycleItem();

    Meteric::setQuantity($item, 3, changeAt()); // +2 × €30 = €60, prorated €30

    $qtyCharge = Charge::where('description', 'Quantity change')->first();
    expect($qtyCharge->amount_minor)->toBe(3000)
        ->and($item->fresh()->quantity)->toBe(3.0);
});
