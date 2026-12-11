<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Meteric\Enums\BuyerType;
use Meteric\Enums\ItemState;
use Meteric\Enums\SubscriptionState;
use Meteric\Events\SubscriptionCanceled;
use Meteric\Events\SubscriptionCancellationScheduled;
use Meteric\Facades\Meteric;
use Meteric\Models\BillingAccount;
use Meteric\Models\Price;
use Meteric\Models\Product;
use Meteric\Models\Subscription;
use Meteric\Subscriptions\SubscriptionManager;

uses(RefreshDatabase::class);

// Subscriptions here are anchored to 2026-06-01, but cancellationOptions()
// filters boundaries against the clock. Without a frozen now() those tests
// pass only during the anchored period and rot afterwards.
beforeEach(fn () => test()->travelTo(CarbonImmutable::parse('2026-06-01Z')));

function cncAccount(): BillingAccount
{
    return BillingAccount::create(['owner_type' => 'user', 'owner_id' => '1', 'currency' => 'EUR']);
}

function cncPlan(int $minor = 1000, int $noticeDays = 0): Price
{
    $product = Product::create([
        'type' => 'vps', 'slug' => 'cnc-'.uniqid(), 'name' => 'VPS', 'pricing_model' => 'fixed',
        'config' => ['cancel_notice_days' => $noticeDays],
    ]);

    return Price::create([
        'product_id' => $product->id, 'currency' => 'EUR', 'amount_minor' => $minor,
        'pricing_model' => 'fixed', 'interval' => 'month', 'interval_count' => 1,
    ]);
}

function cncSub(BillingAccount $acc, Price $price): Subscription
{
    return Meteric::subscribe()->account($acc)->at(CarbonImmutable::parse('2026-06-01Z'))->add($price, 1)->create();
}

it('schedules a period-end cancel and enacts it at the boundary', function () {
    $sub = cncSub(cncAccount(), cncPlan());

    Meteric::cancel($sub, 'period_end');
    expect($sub->fresh()->cancel_at->toDateString())->toBe('2026-07-01')
        ->and($sub->fresh()->state)->toBe(SubscriptionState::Active);

    // Before the boundary: nothing enacted.
    expect(Meteric::processDueCancellations(CarbonImmutable::parse('2026-06-20Z')))->toBe(0)
        ->and($sub->fresh()->state)->toBe(SubscriptionState::Active);

    // At the boundary: canceled, event fired, items closed.
    Event::fake([SubscriptionCanceled::class]);
    expect(Meteric::processDueCancellations(CarbonImmutable::parse('2026-07-01Z')))->toBe(1)
        ->and($sub->fresh()->state)->toBe(SubscriptionState::Canceled)
        ->and($sub->items()->where('state', ItemState::Active->value)->count())->toBe(0);
    Event::assertDispatched(SubscriptionCanceled::class);
});

it('stops billing at the cancellation boundary', function () {
    $sub = cncSub(cncAccount(), cncPlan());
    Meteric::cancel($sub, 'period_end'); // cancel_at = 2026-07-01

    // Renew far past the boundary: the July period and beyond are not billed.
    expect(Meteric::renew($sub->fresh(), CarbonImmutable::parse('2026-10-01Z')))->toHaveCount(0);
});

it('cancels to a specific later boundary and bills up to it', function () {
    $sub = cncSub(cncAccount(), cncPlan());

    $options = Meteric::cancellationOptions($sub, 3);
    expect($options)->toHaveCount(3)
        ->and($options[0]->toDateString())->toBe('2026-07-01')
        ->and($options[2]->toDateString())->toBe('2026-09-01');

    Meteric::cancel($sub, $options[2]); // cancel at 2026-09-01

    // Renew past it: bills July and August, then stops at the Sep boundary.
    expect(Meteric::renew($sub->fresh(), CarbonImmutable::parse('2026-10-01Z')))->toHaveCount(2)
        ->and(Meteric::processDueCancellations(CarbonImmutable::parse('2026-09-01Z')))->toBe(1);
});

it('fires a scheduled event when a future cancel is set, canceled at enactment', function () {
    Event::fake([SubscriptionCancellationScheduled::class, SubscriptionCanceled::class]);
    $sub = cncSub(cncAccount(), cncPlan());

    Meteric::cancel($sub, 'period_end', meta: ['reason' => 'moving']);

    Event::assertDispatched(SubscriptionCancellationScheduled::class, fn ($e) => $e->at->toDateString() === '2026-07-01' && $e->meta['reason'] === 'moving');
    Event::assertNotDispatched(SubscriptionCanceled::class);  // not terminated yet

    Meteric::processDueCancellations(CarbonImmutable::parse('2026-07-01Z'));
    Event::assertDispatched(SubscriptionCanceled::class);
});

it('stores cancellation metadata and keeps it through enactment', function () {
    $sub = cncSub(cncAccount(), cncPlan());

    Meteric::cancel($sub, 'period_end', meta: ['reason' => 'moving away', 'survey' => 'price']);
    expect($sub->fresh()->metadata['cancellation']['reason'])->toBe('moving away');

    // The metadata survives the scheduled enactment.
    Meteric::processDueCancellations(CarbonImmutable::parse('2026-07-01Z'));
    expect($sub->fresh()->metadata['cancellation']['reason'])->toBe('moving away')
        ->and($sub->fresh()->state)->toBe(SubscriptionState::Canceled);
});

it('enforces a contract notice window', function () {
    $sub = cncSub(cncAccount(), cncPlan(1000, noticeDays: 14));

    // On the 20th, cancelling for the 2026-07-01 end is past the 14-day cutoff (06-17).
    expect(fn () => Meteric::cancel($sub, 'period_end', CarbonImmutable::parse('2026-06-20Z')))
        ->toThrow(InvalidArgumentException::class);

    // The options skip the too-soon boundary and offer the next valid ones.
    test()->travelTo(CarbonImmutable::parse('2026-06-20Z'));
    $options = Meteric::cancellationOptions($sub, 2);
    expect($options[0]->toDateString())->toBe('2026-08-01');  // 07-01 dropped (notice passed)
});

function cncBuyer(?BuyerType $type): BillingAccount
{
    return BillingAccount::create([
        'owner_type' => 'user', 'owner_id' => (string) random_int(1000, 999999),
        'currency' => 'EUR', 'buyer_type' => $type,
    ]);
}

it('holds a consumer to the capped notice and a business to the product\'s own', function () {
    config()->set('meteric.subscriptions.consumer_notice_cap', '1 month');

    $consumer = cncSub(cncBuyer(BuyerType::Consumer), cncPlan(1000, noticeDays: 90));
    $business = cncSub(cncBuyer(BuyerType::Business), cncPlan(1000, noticeDays: 90));

    // June has 30 days, so one month back from 2026-07-01 is 30 of them.
    expect(app(SubscriptionManager::class)->noticeDays($consumer))->toBe(30)
        ->and(app(SubscriptionManager::class)->noticeDays($business))->toBe(90);
});

it('caps nothing where no cap is configured', function () {
    $sub = cncSub(cncBuyer(BuyerType::Consumer), cncPlan(1000, noticeDays: 90));

    expect(app(SubscriptionManager::class)->noticeDays($sub))->toBe(90);
});

it('caps nothing for an account whose buyer type nobody has stated', function () {
    config()->set('meteric.subscriptions.consumer_notice_cap', '1 month');

    $sub = cncSub(cncBuyer(null), cncPlan(1000, noticeDays: 90));

    expect(app(SubscriptionManager::class)->noticeDays($sub))->toBe(90);
});

it('never leaves a product notice longer than the cap', function () {
    config()->set('meteric.subscriptions.consumer_notice_cap', '1 month');

    $sub = cncSub(cncBuyer(BuyerType::Consumer), cncPlan(1000, noticeDays: 7));

    expect(app(SubscriptionManager::class)->noticeDays($sub))->toBe(7);
});

it('offers a consumer the boundary a 90-day notice would have taken away, and accepts it', function () {
    config()->set('meteric.subscriptions.consumer_notice_cap', '1 month');

    $consumer = cncSub(cncBuyer(BuyerType::Consumer), cncPlan(1000, noticeDays: 90));
    $business = cncSub(cncBuyer(BuyerType::Business), cncPlan(1000, noticeDays: 90));

    // Today is 2026-06-01, exactly one month before the boundary: notice given
    // on the day still counts, and 90 days would have swallowed the next two
    // boundaries as well.
    expect(Meteric::cancellationOptions($consumer, 1)[0]->toDateString())->toBe('2026-07-01')
        ->and(Meteric::cancellationOptions($business, 1)[0]->toDateString())->toBe('2026-09-01');

    Meteric::cancel($consumer, CarbonImmutable::parse('2026-07-01Z'));

    expect($consumer->fresh()->cancel_at->toDateString())->toBe('2026-07-01')
        ->and(fn () => Meteric::cancel($business, CarbonImmutable::parse('2026-07-01Z')))
        ->toThrow(InvalidArgumentException::class);
});

it('measures the cap against the boundary rather than a fixed count of days', function () {
    config()->set('meteric.subscriptions.consumer_notice_cap', '1 month');

    $sub = cncSub(cncBuyer(BuyerType::Consumer), cncPlan(1000, noticeDays: 90));

    // One month before 2026-03-01 is 28 days, not 30: a day count would refuse
    // a cancellation the consumer's own law allows.
    expect(app(SubscriptionManager::class)->noticeDays($sub, CarbonImmutable::parse('2026-03-01Z')))->toBe(28)
        ->and(app(SubscriptionManager::class)->noticeDays($sub, CarbonImmutable::parse('2026-09-01Z')))->toBe(31);
});

it('refuses a consumer a boundary inside the capped notice', function () {
    config()->set('meteric.subscriptions.consumer_notice_cap', '1 month');

    $sub = cncSub(cncBuyer(BuyerType::Consumer), cncPlan(1000, noticeDays: 90));

    expect(fn () => Meteric::cancel($sub, 'period_end', CarbonImmutable::parse('2026-06-20Z')))
        ->toThrow(InvalidArgumentException::class);
});

it('refuses a notice cap nobody can parse rather than dropping it', function () {
    config()->set('meteric.subscriptions.consumer_notice_cap', 'one moon');

    $sub = cncSub(cncBuyer(BuyerType::Consumer), cncPlan(1000, noticeDays: 90));

    expect(fn () => app(SubscriptionManager::class)->noticeDays($sub))
        ->toThrow(InvalidArgumentException::class);
});

it('reads the notice from the price the item was sold on', function () {
    // The product asks 30 days; this term asks 90, and the term is what the
    // customer agreed to.
    $price = cncPlan(noticeDays: 30);
    $price->forceFill(['cancel_notice_days' => 90])->save();
    $sub = cncSub(cncAccount(), $price);

    expect(app(SubscriptionManager::class)->noticeDays($sub))->toBe(90);

    Meteric::cancel($sub, 'period_end');
})->throws(InvalidArgumentException::class);

it('takes the product notice where the price states none', function () {
    $sub = cncSub(cncAccount(), cncPlan(noticeDays: 14));

    expect(app(SubscriptionManager::class)->noticeDays($sub))->toBe(14);
});

it('lets a price sell one term with no notice at all', function () {
    $price = cncPlan(noticeDays: 30);
    $price->forceFill(['cancel_notice_days' => 0])->save();
    $sub = cncSub(cncAccount(), $price);

    expect(app(SubscriptionManager::class)->noticeDays($sub))->toBe(0);

    Meteric::cancel($sub, 'period_end');
    expect($sub->fresh()->cancel_at->toDateString())->toBe('2026-07-01');
});

it('takes the catalog default where neither the price nor the product states a notice', function () {
    config()->set('meteric.catalog.default_cancel_notice_days', 21);

    $product = Product::create([
        'type' => 'vps', 'slug' => 'cnc-'.uniqid(), 'name' => 'VPS', 'pricing_model' => 'fixed',
    ]);
    $price = Price::create([
        'product_id' => $product->id, 'currency' => 'EUR', 'amount_minor' => 1000,
        'pricing_model' => 'fixed', 'interval' => 'month', 'interval_count' => 1,
    ]);

    expect(app(SubscriptionManager::class)->noticeDays(cncSub(cncAccount(), $price)))->toBe(21);
});

it('lets a stored zero stop the catalog default', function () {
    config()->set('meteric.catalog.default_cancel_notice_days', 21);

    $sub = cncSub(cncAccount(), cncPlan(noticeDays: 0));

    expect(app(SubscriptionManager::class)->noticeDays($sub))->toBe(0);
});

it('caps a consumer notice stated on a price the same way it caps one stated on a product', function () {
    $price = cncPlan(noticeDays: 0);
    $price->forceFill(['cancel_notice_days' => 90])->save();

    $account = cncAccount();
    $account->forceFill(['buyer_type' => BuyerType::Consumer])->save();
    config()->set('meteric.subscriptions.consumer_notice_cap', '1 month');

    expect(app(SubscriptionManager::class)->noticeDays(cncSub($account, $price)))->toBe(30);
});

function cncYearly(BuyerType $type, ?int $termPeriods = null, string $productType = 'vps'): Subscription
{
    $product = Product::create([
        'type' => $productType, 'slug' => 'cnc-'.uniqid(), 'name' => 'VPS', 'pricing_model' => 'fixed',
        'config' => ['cancel_notice_days' => 90],
    ]);
    $price = Price::create([
        'product_id' => $product->id, 'currency' => 'EUR', 'amount_minor' => 12000,
        'pricing_model' => 'fixed', 'interval' => 'year', 'interval_count' => 1,
        'minimum_term_periods' => $termPeriods,
    ]);

    return Meteric::subscribe()->account(cncBuyer($type))->at(CarbonImmutable::parse('2026-06-01Z'))->add($price, 1)->create();
}

function cncDates(Subscription $sub, int $count = 3): array
{
    return array_map(fn ($d) => $d->toDateString(), Meteric::cancellationOptions($sub->fresh(), $count));
}

it('holds a consumer to the year end inside the first year', function () {
    config()->set('meteric.subscriptions.consumer_notice_cap', '1 month');
    config()->set('meteric.subscriptions.consumer_cancel_step', '1 month');

    expect(cncDates(cncYearly(BuyerType::Consumer)))->toBe(['2027-06-01', '2027-07-01', '2027-08-01']);
});

it('offers a consumer every month once the first year has renewed, and marks the cancel', function () {
    config()->set('meteric.subscriptions.consumer_notice_cap', '1 month');
    config()->set('meteric.subscriptions.consumer_cancel_step', '1 month');
    $sub = cncYearly(BuyerType::Consumer);

    test()->travelTo(CarbonImmutable::parse('2027-06-01Z'));
    Meteric::renew($sub->fresh());
    test()->travelTo(CarbonImmutable::parse('2027-08-15Z'));

    // One month of notice back from 2027-09-01 is 2027-08-01, already past.
    expect(cncDates($sub))->toBe(['2027-10-01', '2027-11-01', '2027-12-01']);
    expect(Meteric::cancelRefundsUnused($sub->fresh(), CarbonImmutable::parse('2027-10-01Z')))->toBeTrue();

    Meteric::cancel($sub->fresh(), CarbonImmutable::parse('2027-10-01Z'));

    expect($sub->fresh()->cancel_at->toDateString())->toBe('2027-10-01')
        ->and($sub->fresh()->metadata['cancel_refunds_unused'])->toBeTrue();
});

it('keeps a business on yearly boundaries after the first year', function () {
    config()->set('meteric.subscriptions.consumer_notice_cap', '1 month');
    config()->set('meteric.subscriptions.consumer_cancel_step', '1 month');
    $sub = cncYearly(BuyerType::Business);

    test()->travelTo(CarbonImmutable::parse('2027-06-01Z'));
    Meteric::renew($sub->fresh());
    test()->travelTo(CarbonImmutable::parse('2027-08-15Z'));

    expect(cncDates($sub, 2))->toBe(['2028-06-01', '2029-06-01']);
    expect(Meteric::cancelRefundsUnused($sub->fresh(), CarbonImmutable::parse('2028-06-01Z')))->toBeFalse();

    Meteric::cancel($sub->fresh(), 'period_end');
    expect($sub->fresh()->metadata)->not->toHaveKey('cancel_refunds_unused');
});

it('keeps an exempt product type on its period ends for a consumer', function () {
    config()->set('meteric.subscriptions.consumer_notice_cap', '1 month');
    config()->set('meteric.subscriptions.consumer_cancel_step', '1 month');
    config()->set('meteric.subscriptions.consumer_cancel_step_exempt', ['domain']);
    $sub = cncYearly(BuyerType::Consumer, productType: 'domain');

    test()->travelTo(CarbonImmutable::parse('2027-06-01Z'));
    Meteric::renew($sub->fresh());
    test()->travelTo(CarbonImmutable::parse('2027-08-15Z'));

    expect(cncDates($sub, 2))->toBe(['2028-06-01', '2029-06-01'])
        ->and(Meteric::cancelRefundsUnused($sub->fresh(), CarbonImmutable::parse('2028-06-01Z')))->toBeFalse();
});

it('opens no steps before a minimum term longer than the first period ends', function () {
    config()->set('meteric.subscriptions.consumer_cancel_step', '1 month');
    $sub = cncYearly(BuyerType::Consumer, termPeriods: 2);

    test()->travelTo(CarbonImmutable::parse('2027-06-01Z'));
    Meteric::renew($sub->fresh());

    expect(cncDates($sub, 2))->toBe(['2028-06-01', '2028-07-01']);
});

it('leaves a monthly price on its own boundaries', function () {
    config()->set('meteric.subscriptions.consumer_cancel_step', '1 month');
    $sub = cncSub(cncBuyer(BuyerType::Consumer), cncPlan());

    test()->travelTo(CarbonImmutable::parse('2026-07-01Z'));
    Meteric::renew($sub->fresh());

    expect(cncDates($sub, 2))->toBe(['2026-08-01', '2026-09-01']);
});

it('refuses a cancel step nobody can parse rather than dropping it', function () {
    config()->set('meteric.subscriptions.consumer_cancel_step', 'monthly');

    expect(fn () => Meteric::cancellationOptions(cncYearly(BuyerType::Consumer)))->toThrow(InvalidArgumentException::class);
});
