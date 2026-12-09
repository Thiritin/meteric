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

function addonQtyPrice(int $minor, string $model): Price
{
    $product = Product::create(['type' => 'addon', 'slug' => 'aq-'.uniqid(), 'name' => 'Volume', 'pricing_model' => $model]);

    return Price::create([
        'product_id' => $product->id, 'currency' => 'EUR', 'amount_minor' => $minor,
        'pricing_model' => $model, 'interval' => 'month', 'interval_count' => 1,
        'percent' => $model === 'relative' ? 20 : null,
    ]);
}

function addonQtyItem(): SubscriptionItem
{
    $acc = BillingAccount::create(['owner_type' => 'user', 'owner_id' => '1', 'currency' => 'EUR']);
    $sub = Meteric::subscribe()->account($acc)
        ->at(CarbonImmutable::parse('2026-06-01T00:00:00Z'))
        ->add(addonQtyPrice(3000, 'fixed'), 1)
        ->create();

    return $sub->items->first();
}

function addonQtyAt(): CarbonImmutable
{
    return CarbonImmutable::parse('2026-06-16T00:00:00Z'); // 15/30 days left
}

it('charges the prorated difference when an addon grows', function () {
    $addon = Meteric::addAddon(addonQtyItem(), addonQtyPrice(10, 'per_unit'), qty: 100, at: addonQtyAt());

    $grown = Meteric::setAddonQuantity($addon, 160, addonQtyAt());

    $charges = Charge::where('origin_type', 'addon')->where('origin_id', $addon->id)->orderBy('created_at')->get();
    expect($grown->quantity)->toBe(160.0)
        ->and($charges)->toHaveCount(2)
        ->and($charges[1]->kind)->toBe(LineKind::Addon)
        ->and($charges[1]->amount_minor)->toBe(300); // 60 units at 10, half the period
});

it('credits the prorated difference when an addon shrinks', function () {
    $item = addonQtyItem();
    $addon = Meteric::addAddon($item, addonQtyPrice(10, 'per_unit'), qty: 100, at: addonQtyAt());
    $invoice = Meteric::invoicePending($item->subscription->account);

    Meteric::setAddonQuantity($addon, 40, addonQtyAt(), DowngradePolicy::Refund);

    $note = $invoice->fresh()->creditNotes()->sole();
    expect($note->amount_minor)->toBe(300) // 60 units at 10, half the period
        ->and((int) $note->lines()->sum('net_minor'))->toBe(300)
        ->and(Charge::where('kind', LineKind::Credit->value)->count())->toBe(0)
        ->and($addon->fresh()->quantity)->toBe(40.0);
});

it('renews at the new quantity', function () {
    $item = addonQtyItem();
    $addon = Meteric::addAddon($item, addonQtyPrice(10, 'per_unit'), qty: 100, at: addonQtyAt());
    Meteric::setAddonQuantity($addon, 160, addonQtyAt());

    expect(Addon::findOrFail($addon->id)->price->amountForQuantity(Addon::findOrFail($addon->id)->quantity)->getMinorAmount()->toInt())->toBe(1600);
});

it('changes only the row for a relative addon', function () {
    $addon = Meteric::addAddon(addonQtyItem(), addonQtyPrice(0, 'relative'), qty: 1, at: addonQtyAt());

    Meteric::setAddonQuantity($addon, 3, addonQtyAt());

    expect(Charge::where('origin_id', $addon->id)->count())->toBe(1)
        ->and($addon->fresh()->quantity)->toBe(3.0);
});

it('refuses a removed addon', function () {
    $addon = Meteric::addAddon(addonQtyItem(), addonQtyPrice(10, 'per_unit'), qty: 100, at: addonQtyAt());
    Meteric::removeAddon($addon, addonQtyAt());

    expect(fn () => Meteric::setAddonQuantity($addon->fresh(), 200, addonQtyAt()))
        ->toThrow(InvalidArgumentException::class);
    expect($addon->fresh()->state)->toBe(ItemState::Canceled);
});
