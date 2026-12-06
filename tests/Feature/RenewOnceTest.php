<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Meteric\Enums\FirstPeriodPolicy;
use Meteric\Enums\LineKind;
use Meteric\Exceptions\PeriodNotRenewable;
use Meteric\Facades\Meteric;
use Meteric\Models\BillingAccount;
use Meteric\Models\Charge;
use Meteric\Models\Price;
use Meteric\Models\Product;
use Meteric\Models\Subscription;

uses(RefreshDatabase::class);

function onceProduct(): Product
{
    return Product::create(['type' => 'vps', 'slug' => 'ro-'.uniqid(), 'name' => 'VPS', 'pricing_model' => 'fixed']);
}

function oncePrice(Product $product, int $minor, string $interval, string $currency = 'EUR'): Price
{
    return Price::create([
        'product_id' => $product->id, 'currency' => $currency, 'amount_minor' => $minor,
        'pricing_model' => 'fixed', 'interval' => $interval, 'interval_count' => 1,
    ]);
}

/** A monthly subscription billed whole for June 2026. */
function onceSub(Price $monthly): Subscription
{
    $acc = BillingAccount::create(['owner_type' => 'user', 'owner_id' => '1', 'currency' => 'EUR']);

    return Meteric::subscribe()->account($acc)
        ->firstPeriod(FirstPeriodPolicy::FullPeriod)
        ->at(CarbonImmutable::parse('2026-06-01T00:00:00Z'))
        ->add($monthly)
        ->create();
}

it('buys the next period once on another term and keeps the item on its own price', function () {
    $product = onceProduct();
    $monthly = oncePrice($product, 3000, 'month');
    $yearly = oncePrice($product, 30000, 'year');
    $item = onceSub($monthly)->items()->first();

    $charges = Meteric::renewOnce($item, $yearly);

    $item->refresh();

    expect($charges)->toHaveCount(1)
        ->and($charges[0]->amount_minor)->toBe(30000)
        ->and($charges[0]->kind)->toBe(LineKind::Recurring)
        ->and($charges[0]->covers->start->toIso8601String())->toBe('2026-07-01T00:00:00+00:00')
        ->and($charges[0]->covers->end->toIso8601String())->toBe('2027-07-01T00:00:00+00:00')
        ->and($item->price_id)->toBe($monthly->id)
        ->and($item->current_period->end->toIso8601String())->toBe('2027-07-01T00:00:00+00:00')
        ->and($item->subscription->fresh()->current_period->end->toIso8601String())->toBe('2027-07-01T00:00:00+00:00');
});

it('renews on the item own term again after the period bought once', function () {
    $product = onceProduct();
    $monthly = oncePrice($product, 3000, 'month');
    $yearly = oncePrice($product, 30000, 'year');
    $sub = onceSub($monthly);

    Meteric::renewOnce($sub->items()->first(), $yearly);

    $next = Meteric::renew($sub->fresh(), CarbonImmutable::parse('2027-07-01T00:00:00Z'));

    expect($next)->toHaveCount(1)
        ->and($next[0]->amount_minor)->toBe(3000)
        ->and($next[0]->covers->end->toIso8601String())->toBe('2027-08-01T00:00:00+00:00');
});

it('buys the period after the paid one, not one from today', function () {
    $product = onceProduct();
    $monthly = oncePrice($product, 3000, 'month');
    $item = onceSub($monthly)->items()->first();

    Meteric::renewOnce($item, $monthly);
    Meteric::renewOnce($item->refresh(), $monthly);

    expect($item->refresh()->current_period->end->toIso8601String())->toBe('2026-09-01T00:00:00+00:00')
        ->and((int) Charge::sum('amount_minor'))->toBe(3 * 3000);
});

it('prices a relative addon off the price bought, not the item own', function () {
    $product = onceProduct();
    $monthly = oncePrice($product, 3000, 'month');
    $yearly = oncePrice($product, 30000, 'year');
    $item = onceSub($monthly)->items()->first();

    $addonProduct = Product::create(['type' => 'backup', 'slug' => 'ro-b-'.uniqid(), 'name' => 'Backups', 'pricing_model' => 'fixed']);
    $relative = Price::create([
        'product_id' => $addonProduct->id, 'currency' => 'EUR', 'amount_minor' => 0, 'pricing_model' => 'relative',
        'percent' => 20, 'interval' => 'month', 'interval_count' => 1,
    ]);
    Meteric::addAddon($item, $relative);

    $charges = Meteric::renewOnce($item->refresh(), $yearly);
    $addon = collect($charges)->first(fn (Charge $c) => $c->kind === LineKind::Addon);

    expect($addon?->amount_minor)->toBe(6000);
});

it('refuses a price of another product, another currency or a pending change', function () {
    $product = onceProduct();
    $monthly = oncePrice($product, 3000, 'month');
    $item = onceSub($monthly)->items()->first();

    expect(fn () => Meteric::renewOnce($item, oncePrice(onceProduct(), 30000, 'year')))->toThrow(PeriodNotRenewable::class)
        ->and(fn () => Meteric::renewOnce($item, oncePrice($product, 30000, 'year', 'USD')))->toThrow(PeriodNotRenewable::class);

    $item->forceFill(['pending_change' => ['price_id' => oncePrice($product, 30000, 'year')->id]])->save();

    expect(fn () => Meteric::renewOnce($item->refresh(), $monthly))->toThrow(PeriodNotRenewable::class)
        ->and(Charge::count())->toBe(1);
});

it('accrues nothing past a scheduled cancellation', function () {
    $product = onceProduct();
    $monthly = oncePrice($product, 3000, 'month');
    $yearly = oncePrice($product, 30000, 'year');
    $sub = onceSub($monthly);
    $sub->forceFill(['cancel_at' => CarbonImmutable::parse('2026-07-01T00:00:00Z')])->save();

    expect(Meteric::renewOnce($sub->items()->first(), $yearly))->toBe([])
        ->and(Charge::count())->toBe(1);
});
