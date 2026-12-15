<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Meteric\Anchoring\PeriodPlanner;
use Meteric\Charges\ChargeAccruer;
use Meteric\Enums\AnchorMode;
use Meteric\Enums\ChargeState;
use Meteric\Enums\FirstPeriodPolicy;
use Meteric\Enums\SubscriptionState;
use Meteric\Facades\Meteric;
use Meteric\Models\BillingAccount;
use Meteric\Models\BillingPeriod;
use Meteric\Models\Charge;
use Meteric\Models\Price;
use Meteric\Models\Product;

uses(RefreshDatabase::class);

function vpsPrice(int $minor = 1000): Price
{
    $product = Product::create(['type' => 'vps', 'slug' => 'vps-'.uniqid(), 'name' => 'VPS', 'pricing_model' => 'fixed']);

    return Price::create([
        'product_id' => $product->id, 'currency' => 'EUR', 'amount_minor' => $minor,
        'pricing_model' => 'fixed', 'interval' => 'month', 'interval_count' => 1,
    ]);
}

function account(): BillingAccount
{
    return BillingAccount::create(['owner_type' => 'user', 'owner_id' => '1', 'currency' => 'EUR']);
}

it('creates a subscription and accrues the first cycle (prorate_plus_full)', function () {
    $sub = Meteric::subscribe()
        ->account(account())
        ->anchor(AnchorMode::FixedDay, 1)
        ->firstPeriod(FirstPeriodPolicy::ProratePlusFull)
        ->at(CarbonImmutable::parse('2026-06-25T00:00:00Z'))
        ->add(vpsPrice(1000), 1)
        ->create();

    expect($sub->state)->toBe(SubscriptionState::Active)
        ->and($sub->items)->toHaveCount(1);

    // stub (6/30 * 1000 = 200) + full month (1000) = two pending charges
    $charges = Charge::where('subscription_id', $sub->id)->orderBy('amount_minor')->get();
    expect($charges)->toHaveCount(2)
        ->and($charges[0]->amount_minor)->toBe(200)
        ->and($charges[1]->amount_minor)->toBe(1000)
        ->and($charges->pluck('state')->unique()->all())->toBe([ChargeState::Pending]);

    // both windows reserved in the guard table
    expect(BillingPeriod::where('item_id', $sub->items->first()->id)->count())->toBe(2);
});

it('bills the accrued charges into an invoice', function () {
    $acc = account();
    Meteric::subscribe()->account($acc)
        ->at(CarbonImmutable::parse('2026-06-01T00:00:00Z'))
        ->add(vpsPrice(1000), 1)
        ->create();

    $invoice = Meteric::invoicePending($acc);

    expect($invoice)->not->toBeNull()
        ->and($invoice->subtotal_minor)->toBe(1000);
});

it('defers billing during a trial', function () {
    $acc = account();
    $sub = Meteric::subscribe()->account($acc)
        ->trialDays(14)
        ->at(CarbonImmutable::parse('2026-06-01T00:00:00Z'))
        ->add(vpsPrice(1000), 1)
        ->create();

    expect($sub->state)->toBe(SubscriptionState::Trialing)
        ->and(Charge::where('subscription_id', $sub->id)->count())->toBe(0);
});

it('defers the trial then bills the first real cycle on renewal', function () {
    $acc = account();
    $sub = Meteric::subscribe()->account($acc)
        ->trialDays(14)
        ->at(CarbonImmutable::parse('2026-06-01T00:00:00Z'))
        ->add(vpsPrice(1000), 1)
        ->create();

    // Nothing billed during the trial (trial_end = 2026-06-15).
    expect(Charge::where('subscription_id', $sub->id)->count())->toBe(0);

    // The first paid cycle runs 06-15 → 07-15 and is due when the trial ends.
    $created = Meteric::renew($sub, CarbonImmutable::parse('2026-06-16T00:00:00Z'));

    $charge = Charge::where('subscription_id', $sub->id)->sole();
    expect($created)->toHaveCount(1)
        ->and($charge->amount_minor)->toBe(1000)
        ->and($charge->covers->start->toDateString())->toBe('2026-06-15')
        ->and($sub->fresh()->state)->toBe(SubscriptionState::Active);
});

it('is idempotent — re-accruing the same window bills nothing extra', function () {
    $acc = account();
    $price = vpsPrice(1000);
    $sub = Meteric::subscribe()->account($acc)
        ->at(CarbonImmutable::parse('2026-06-01T00:00:00Z'))
        ->add($price, 1)
        ->create();

    $item = $sub->items->first();
    $item->setRelation('subscription', $sub);
    $item->setRelation('price', $price);

    $planner = app(PeriodPlanner::class);
    $plan = $planner->plan(CarbonImmutable::parse('2026-06-01T00:00:00Z'), $price->recurrence());
    app(ChargeAccruer::class)->accrue($item, $plan);

    expect(Charge::where('subscription_id', $sub->id)->count())->toBe(1);
});

it('raises no charge when a free price renews', function () {
    $sub = Meteric::subscribe()->account(account())
        ->at(CarbonImmutable::parse('2026-06-01T00:00:00Z'))
        ->add(vpsPrice(0), 1)
        ->create();

    $created = Meteric::renew($sub, CarbonImmutable::parse('2026-08-02T00:00:00Z'));

    expect($created)->toBe([])
        ->and(Charge::where('subscription_id', $sub->id)->count())->toBe(0);
});

it('opens a period paid elsewhere without charging it and bills from its end', function () {
    $sub = Meteric::subscribe()
        ->account(account())
        ->at(CarbonImmutable::parse('2026-06-05T00:00:00Z'))
        ->paidThrough(CarbonImmutable::parse('2026-07-20T00:00:00Z'))
        ->add(vpsPrice(1000), 1)
        ->create();

    $item = $sub->items()->first();
    expect(Charge::count())->toBe(0)
        ->and($item->current_period->end->toDateString())->toBe('2026-07-20')
        ->and($sub->current_period->end->toDateString())->toBe('2026-07-20')
        ->and(BillingPeriod::count())->toBe(1);

    $charges = Meteric::renew($sub->fresh(), CarbonImmutable::parse('2026-07-20T00:00:00Z'));

    expect($charges)->toHaveCount(1)
        ->and($charges[0]->amount_minor)->toBe(1000)
        ->and($item->fresh()->current_period->end->toDateString())->toBe('2026-08-20');
});

it('refuses a paid period that ends before it starts', function () {
    Meteric::subscribe()
        ->account(account())
        ->at(CarbonImmutable::parse('2026-06-05T00:00:00Z'))
        ->paidThrough(CarbonImmutable::parse('2026-06-05T00:00:00Z'))
        ->add(vpsPrice(), 1)
        ->create();
})->throws(InvalidArgumentException::class);
