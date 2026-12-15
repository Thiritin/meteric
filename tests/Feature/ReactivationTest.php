<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Meteric\Enums\FirstPeriodPolicy;
use Meteric\Enums\ItemState;
use Meteric\Enums\SubscriptionState;
use Meteric\Events\SubscriptionReactivated;
use Meteric\Exceptions\NotReactivatable;
use Meteric\Facades\Meteric;
use Meteric\Models\BillingAccount;
use Meteric\Models\Charge;
use Meteric\Models\Invoice;
use Meteric\Models\Price;
use Meteric\Models\Product;
use Meteric\Models\Subscription;

uses(RefreshDatabase::class);

afterEach(fn () => Carbon::setTestNow());

function reaSub(int $minor = 3000): Subscription
{
    Carbon::setTestNow('2026-06-01T00:00:00Z');
    $product = Product::create(['type' => 'plan', 'slug' => 'rea-'.uniqid(), 'name' => 'Plan', 'pricing_model' => 'fixed']);
    $price = Price::create([
        'product_id' => $product->id, 'currency' => 'EUR', 'amount_minor' => $minor,
        'pricing_model' => 'fixed', 'interval' => 'month', 'interval_count' => 1,
    ]);
    $acc = BillingAccount::create(['owner_type' => 'user', 'owner_id' => '1', 'currency' => 'EUR']);
    $sub = Meteric::subscribe()->account($acc)
        ->firstPeriod(FirstPeriodPolicy::FullPeriod)
        ->at(CarbonImmutable::parse('2026-06-01T00:00:00Z'))
        ->add($price)
        ->create();
    Meteric::invoicePending($acc);

    return $sub;
}

function reaBilled(Subscription $sub): array
{
    return Charge::query()->where('line_group', $sub->items()->first()->id)->orderBy('created_at')->orderBy('id')
        ->get()->map(fn (Charge $c) => $c->covers->start->toDateString().'..'.$c->covers->end->toDateString().' '.$c->amount_minor)->all();
}

it('runs an immediately canceled subscription on in the period it had', function () {
    Event::fake([SubscriptionReactivated::class]);
    $sub = reaSub();

    Carbon::setTestNow('2026-06-16T00:00:00Z');
    Meteric::cancel($sub, 'now', meta: ['reason' => 'mistake']);
    $sub = Meteric::reactivate($sub->fresh());

    $item = $sub->items()->first();
    expect($sub->state)->toBe(SubscriptionState::Active)
        ->and($sub->canceled_at)->toBeNull()
        ->and($sub->metadata['cancellation'] ?? null)->toBeNull()
        ->and($item->state)->toBe(ItemState::Active)
        ->and($item->ends_at)->toBeNull()
        ->and($item->current_period->end->toDateString())->toBe('2026-07-01')
        ->and(reaBilled($sub))->toBe(['2026-06-01..2026-07-01 3000']);

    Event::assertDispatched(SubscriptionReactivated::class);
});

it('renews on from the old boundary after reactivation', function () {
    $sub = reaSub();

    Carbon::setTestNow('2026-06-16T00:00:00Z');
    Meteric::cancel($sub, 'now');
    Meteric::reactivate($sub->fresh());

    Meteric::renew($sub->fresh(), CarbonImmutable::parse('2026-07-01T00:00:00Z'));
    Meteric::renew($sub->fresh(), CarbonImmutable::parse('2026-07-01T00:00:00Z'));

    expect(reaBilled($sub))->toBe(['2026-06-01..2026-07-01 3000', '2026-07-01..2026-08-01 3000']);
});

it('catches up the periods that elapsed while canceled', function () {
    $sub = reaSub();

    Carbon::setTestNow('2026-06-16T00:00:00Z');
    Meteric::cancel($sub, 'now');

    Carbon::setTestNow('2026-07-10T00:00:00Z');
    Meteric::reactivate($sub->fresh());
    Meteric::renew($sub->fresh(), CarbonImmutable::parse('2026-07-10T00:00:00Z'));

    expect(reaBilled($sub))->toBe(['2026-06-01..2026-07-01 3000', '2026-07-01..2026-08-01 3000']);
});

it('bills again the time a credit note returned at the cancellation', function () {
    $sub = reaSub();
    $item = $sub->items()->first();

    Carbon::setTestNow('2026-06-16T00:00:00Z');
    $unused = Meteric::unusedCharges($item)[0];
    Meteric::creditNoteLines(Invoice::find($unused->invoiceId), [['invoice_line_id' => $unused->invoiceLineId, 'net_minor' => $unused->unusedMinor]]);
    Meteric::cancel($sub, 'now');

    Meteric::reactivate($sub->fresh());

    expect(reaBilled($sub))->toBe(['2026-06-01..2026-07-01 3000', '2026-06-16..2026-07-01 1500']);
});

it('leaves the time paid for after a partial credit', function () {
    $sub = reaSub();
    $item = $sub->items()->first();

    Carbon::setTestNow('2026-06-16T00:00:00Z');
    $unused = Meteric::unusedCharges($item)[0];
    Meteric::creditNoteLines(Invoice::find($unused->invoiceId), [['invoice_line_id' => $unused->invoiceLineId, 'net_minor' => 500]]);
    Meteric::cancel($sub, 'now');

    Meteric::reactivate($sub->fresh());

    expect(reaBilled($sub))->toBe(['2026-06-01..2026-07-01 3000']);
});

it('reactivates a scheduled cancellation once it was enacted', function () {
    $sub = reaSub();

    Meteric::cancel($sub, 'period_end');
    Meteric::processDueCancellations(CarbonImmutable::parse('2026-07-01T00:00:00Z'));
    expect($sub->fresh()->state)->toBe(SubscriptionState::Canceled);

    $sub = Meteric::reactivate($sub->fresh());

    expect($sub->state)->toBe(SubscriptionState::Active)
        ->and($sub->cancel_at)->toBeNull();
});

it('refuses a subscription that is not canceled', function () {
    $sub = reaSub();

    Meteric::reactivate($sub);
})->throws(NotReactivatable::class);
