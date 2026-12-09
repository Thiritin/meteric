<?php

declare(strict_types=1);

use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Meteric\Enums\AnchorMode;
use Meteric\Enums\FirstPeriodPolicy;
use Meteric\Enums\InvoiceState;
use Meteric\Enums\OrderState;
use Meteric\Enums\SubscriptionState;
use Meteric\Events\OrderCanceled;
use Meteric\Events\OrderConverted;
use Meteric\Events\OrderCreated;
use Meteric\Events\OrderExpired;
use Meteric\Events\OrderPaid;
use Meteric\Events\SubscriptionStarted;
use Meteric\Facades\Meteric;
use Meteric\Models\Charge;
use Meteric\Models\Invoice;
use Meteric\Models\Subscription;
use Meteric\Tax\TaxContext;
use Meteric\Tests\Scenarios\Story;

uses(RefreshDatabase::class);

it('quotes a stub plus a full period and issues exactly that at checkout', function (string $interval, int $minor, int $stub, int $tax, string $next) {
    $now = Story::at('2026-06-25 00:00');
    $acme = Story::acme('DE');
    $serverS = Story::plan('Server S', $minor, $interval);

    $quote = Meteric::quote()
        ->anchor(AnchorMode::FixedDay, 1)
        ->firstPeriod(FirstPeriodPolicy::ProratePlusFull)
        ->tax(new TaxContext(countryCode: 'DE', merchantCountry: 'DE'))
        ->at($now)
        ->add($serverS, 1, label: 'web1')
        ->build();

    expect($quote->dueNowSubtotal->getMinorAmount()->toInt())->toBe($stub + $minor)
        ->and($quote->dueNowTax->getMinorAmount()->toInt())->toBe($tax)
        ->and($quote->dueNowTotal->getMinorAmount()->toInt())->toBe($stub + $minor + $tax)
        ->and($quote->recurringTotal->getMinorAmount()->toInt())->toBe($minor)
        ->and($quote->nextChargeAt->toDateString())->toBe($next)
        ->and(Subscription::count())->toBe(0);

    $result = Meteric::subscribe()->account($acme)
        ->anchor(AnchorMode::FixedDay, 1)
        ->firstPeriod(FirstPeriodPolicy::ProratePlusFull)
        ->add($serverS, 1, label: 'web1')
        ->checkout();

    expect(Story::lines($result->invoice))->toBe([
        ['Server S - web1', 'prorated', $stub],
        ['Server S - web1', 'full_period', $minor],
    ])
        ->and($result->invoice->subtotal_minor)->toBe($stub + $minor)
        ->and($result->invoice->tax_minor)->toBe($tax)
        ->and($result->invoice->total_minor)->toBe($quote->dueNowTotal->getMinorAmount()->toInt())
        ->and($result->subscription->items->first()->current_period->end->toDateString())->toBe($next);
})->with([
    // 6 of June's 30 days: 1000 x 6 / 30. Tax 19% of 1200.
    'monthly' => ['month', 1000, 200, 228, '2026-08-01'],
    // 6 of 365 days: 10000 x 6 / 365 = 164.38. Tax 31 + 1900.
    'yearly' => ['year', 10000, 164, 1931, '2027-07-01'],
]);

it('holds the frozen price on a pending order and invoices it after the catalog moves', function () {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $serverS = Story::plan('Server S', 1000);

    $quote = Meteric::createOrder()->account($acme)->add($serverS, 1, label: 'web1')->quote();
    $order = Meteric::createOrder()->account($acme)->add($serverS, 1, label: 'web1')->create();
    $serverS->update(['amount_minor' => 1200]);

    expect($order->expires_at->toDateTimeString())->toBe('2026-03-11 12:00:00')
        ->and($quote->dueNowTotal->getMinorAmount()->toInt())->toBe(1000);

    expect(fn () => Meteric::payOrder($order, Money::ofMinor(1200, 'EUR')))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Meteric::payOrder($order, Money::ofMinor(1000, 'USD')))->toThrow(InvalidArgumentException::class)
        ->and(Subscription::count())->toBe(0);

    Story::at('2026-03-11 11:00');
    $invoice = Invoice::findOrFail(Meteric::payOrder($order->fresh(), Money::ofMinor(1000, 'EUR'))->invoice_id);

    expect(Story::lines($invoice))->toBe([['Server S - web1', 'recurring', 1000]])
        ->and($invoice->total_minor)->toBe(1000)
        ->and($invoice->state)->toBe(InvoiceState::Paid);
});

it('expires a stale pending order, which can then be neither paid nor canceled', function () {
    Event::fake([OrderExpired::class, OrderCanceled::class]);
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $serverS = Story::plan('Server S', 1000);
    $stale = Meteric::createOrder()->account($acme)->add($serverS)->create();
    $held = Meteric::createOrder()->account($acme)->expiresIn(0)->add($serverS)->create();

    expect(Meteric::expireOrders(CarbonImmutable::parse('2026-03-11 11:59')))->toBe(0);

    Story::at('2026-03-11 12:00');
    expect(Meteric::expireOrders())->toBe(1)
        ->and(Meteric::expireOrders())->toBe(0)
        ->and($stale->fresh()->state)->toBe(OrderState::Expired)
        ->and($held->fresh()->state)->toBe(OrderState::Pending)
        ->and($held->expires_at)->toBeNull();

    expect(fn () => Meteric::payOrder($stale->fresh(), Money::ofMinor(1000, 'EUR')))->toThrow(LogicException::class);
    expect(Meteric::cancelOrder($stale->fresh())->state)->toBe(OrderState::Expired)
        ->and(Charge::count())->toBe(0)
        ->and(Invoice::count())->toBe(0);

    Event::assertDispatched(OrderExpired::class, 1);
    Event::assertNotDispatched(OrderCanceled::class);
});

it('cancels a pending order and refuses every way of converting it afterwards', function () {
    Event::fake([OrderCanceled::class, OrderConverted::class]);
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $serverS = Story::plan('Server S', 1000);
    $order = Meteric::createOrder()->account($acme)->add($serverS, 1, group: 'server')->create();

    $canceled = Meteric::cancelOrder($order);
    Meteric::cancelOrder($canceled);

    expect($canceled->state)->toBe(OrderState::Canceled)
        ->and($canceled->canceled_at->toDateTimeString())->toBe('2026-03-10 12:00:00');
    expect(fn () => Meteric::payOrder($canceled, Money::ofMinor(1000, 'EUR')))->toThrow(LogicException::class);
    expect(fn () => Meteric::confirmOrder($canceled))->toThrow(LogicException::class);
    expect(fn () => Meteric::completeOrder($canceled))->toThrow(LogicException::class);
    expect(fn () => Meteric::materializeLine($canceled, 'server', Subscription::create([
        'account_id' => $acme->id, 'customer_type' => 'customer', 'customer_id' => '1', 'currency' => 'EUR',
        'state' => SubscriptionState::Active, 'anchor_mode' => 'signup', 'first_period' => 'prorate_only',
    ])))->toThrow(LogicException::class);

    expect(Charge::count())->toBe(0)->and(Invoice::count())->toBe(0);
    Event::assertDispatched(OrderCanceled::class, 1);
    Event::assertNotDispatched(OrderConverted::class);
});

it('leaves a confirmed, unpaid order and its open invoice alone when canceled', function () {
    Event::fake([OrderCanceled::class]);
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $serverS = Story::plan('Server S', 1000);
    $confirmed = Meteric::confirmOrder(Meteric::createOrder()->account($acme)->add($serverS)->create());

    $after = Meteric::cancelOrder($confirmed);
    $invoice = Invoice::findOrFail($after->invoice_id);

    expect($after->state)->toBe(OrderState::Converted)
        ->and($invoice->state)->toBe(InvoiceState::Open)
        ->and($invoice->total_minor)->toBe(1000);
    Event::assertNotDispatched(OrderCanceled::class);
});

it('closes an approved plan-change order against the existing subscription without billing it', function () {
    Event::fake([OrderConverted::class, OrderPaid::class, SubscriptionStarted::class]);
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $serverS = Story::plan('Server S', 1000);
    $serverM = Story::plan('Server M', 2000);
    $sub = Meteric::subscribe()->account($acme)->add($serverS)->create();
    Meteric::invoicePending($acme);

    $order = Meteric::createOrder()->account($acme)->add($serverM, 1, group: 'server')->create();
    $charges = Charge::count();

    Story::at('2026-03-12 09:00');
    $done = Meteric::completeOrder($order, $sub, ['approved_by' => 'staff-7']);

    expect($done->state)->toBe(OrderState::Converted)
        ->and($done->subscription_id)->toBe($sub->id)
        ->and($done->invoice_id)->toBeNull()
        ->and($done->converted_at->toDateTimeString())->toBe('2026-03-12 09:00:00')
        ->and($done->metadata)->toMatchArray(['approved_by' => 'staff-7'])
        ->and(Charge::count())->toBe($charges)
        ->and(Subscription::count())->toBe(1)
        ->and(Invoice::count())->toBe(1);
    expect(fn () => Meteric::completeOrder($done))->toThrow(LogicException::class);

    Event::assertDispatched(OrderConverted::class, fn ($e) => $e->subscription?->is($sub));
    Event::assertNotDispatched(OrderPaid::class);
    Event::assertNotDispatched(SubscriptionStarted::class);
});

it('holds an order for approval and materializes it with the frozen money when approved', function () {
    Event::fake([OrderCreated::class, OrderConverted::class]);
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $serverS = Story::plan('Server S', 1000, attributes: ['setup_fee_minor' => 500]);
    $order = Meteric::createOrder()->account($acme)->expiresIn(0)->add($serverS, 1, label: 'web1', group: 'server')->create();
    $serverS->update(['amount_minor' => 1500, 'setup_fee_minor' => 900]);

    Story::at('2026-03-12 09:00');
    Meteric::expireOrders();
    $sub = Subscription::create([
        'account_id' => $acme->id, 'customer_type' => 'customer', 'customer_id' => '1', 'currency' => 'EUR',
        'state' => SubscriptionState::Active, 'anchor_mode' => 'signup', 'first_period' => 'prorate_only',
    ]);
    $item = Meteric::materializeLine($order->fresh(), 'server', $sub);
    $invoice = Meteric::invoicePending($acme);
    Meteric::completeOrder($order->fresh(), $sub);

    expect($item->current_period->start->toDateTimeString())->toBe('2026-03-12 09:00:00')
        ->and($item->current_period->end->toDateString())->toBe('2026-04-12')
        ->and(Story::lines($invoice))->toBe([
            ['Server S - web1', 'recurring', 1000],
            ['Server S - web1', 'setup', 500],
        ])
        ->and($invoice->total_minor)->toBe(1500)
        ->and($order->fresh()->state)->toBe(OrderState::Converted);

    Event::assertDispatched(OrderCreated::class, 1);
    Event::assertDispatched(OrderConverted::class, 1);
});
