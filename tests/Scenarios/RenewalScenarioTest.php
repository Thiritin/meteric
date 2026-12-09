<?php

declare(strict_types=1);

use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Meteric\Contracts\RenewalGate;
use Meteric\Enums\Aggregation;
use Meteric\Enums\BillingMode;
use Meteric\Enums\DowngradePolicy;
use Meteric\Enums\InvoiceSchedule;
use Meteric\Enums\LateRenewal;
use Meteric\Enums\SubscriptionState;
use Meteric\Enums\UpgradePolicy;
use Meteric\Events\InvoiceIssued;
use Meteric\Events\InvoiceOverdue;
use Meteric\Events\SubscriptionPastDue;
use Meteric\Events\SubscriptionRenewed;
use Meteric\Facades\Meteric;
use Meteric\Models\CreditNote;
use Meteric\Models\Invoice;
use Meteric\Models\MeterDimension;
use Meteric\Models\Subscription;
use Meteric\Models\SubscriptionItem;
use Meteric\Pricing\DiscountSpec;
use Meteric\Tests\Scenarios\Story;

uses(RefreshDatabase::class);

function renewalInvoices(): array
{
    return Invoice::query()->orderBy('id')->get()->map(fn (Invoice $i) => Story::lines($i))->all();
}

it('renews a prepaid plan on the boundary and invoices the coming period', function (string $interval, int $minor, string $boundary, string $nextEnd) {
    Event::fake([SubscriptionRenewed::class, InvoiceIssued::class]);
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)->add(Story::plan('Server S', $minor, $interval))->create();
    $signup = Meteric::invoicePending($acme);

    Story::at($boundary);
    $charges = Meteric::renew($sub);
    $renewal = Meteric::invoicePending($acme);

    expect($signup->total_minor)->toBe($minor)
        ->and($charges)->toHaveCount(1)
        ->and($charges[0]->covers->start->toDateTimeString())->toBe($boundary.':00')
        ->and($charges[0]->covers->end->toDateString())->toBe($nextEnd)
        ->and(Story::lines($renewal))->toBe([['Server S', 'recurring', $minor]])
        ->and([$renewal->subtotal_minor, $renewal->tax_minor, $renewal->total_minor])->toBe([$minor, 0, $minor])
        ->and($sub->fresh()->current_period->end->toDateString())->toBe($nextEnd);
    Event::assertDispatched(SubscriptionRenewed::class, fn ($e) => $e->subscription->is($sub) && count($e->charges) === 1);
    Event::assertDispatchedTimes(InvoiceIssued::class, 2);
})->with([
    'prepaid monthly' => ['month', 1000, '2026-04-10 12:00', '2026-05-10'],
    'prepaid yearly' => ['year', 1000 * 12, '2027-03-10 12:00', '2028-03-10'],
]);

it('bills a postpaid plan for the elapsed period at its end', function (string $interval, int $minor, string $boundary) {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)
        ->add(Story::plan('Server S', $minor, $interval, mode: BillingMode::InArrears))->create();
    $signup = Meteric::invoicePending($acme);

    Story::at($boundary);
    $charges = Meteric::renew($sub);

    expect($signup)->toBeNull()
        ->and($charges)->toHaveCount(1)
        ->and($charges[0]->covers->start->toDateTimeString())->toBe('2026-03-10 12:00:00')
        ->and(Meteric::invoicePending($acme)->total_minor)->toBe($minor);
})->with([
    'postpaid monthly' => ['month', 1000, '2026-04-10 12:00'],
    'postpaid yearly' => ['year', 1000 * 12, '2027-03-10 12:00'],
]);

it('bills a renewal once when it is retried', function () {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 1000))->create();
    Meteric::invoicePending($acme);

    Story::at('2026-04-10 12:00');
    $first = Meteric::renew($sub);
    $retry = Meteric::renew($sub->fresh());

    expect($first)->toHaveCount(1)
        ->and($retry)->toBe([])
        ->and(Meteric::invoicePending($acme)->total_minor)->toBe(1000)
        ->and(Meteric::invoicePending($acme))->toBeNull();
});

it('renews early when the boundary is passed ahead of time', function () {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 1000))->create();
    Meteric::invoicePending($acme);

    Story::at('2026-04-03 09:00');
    $early = Meteric::renew($sub, CarbonImmutable::parse('2026-04-10 12:00'));
    $invoice = Meteric::invoicePending($acme);

    Story::at('2026-04-10 12:00');
    $this->artisan('meteric:run')->assertSuccessful();

    expect($early)->toHaveCount(1)
        ->and($early[0]->covers->end->toDateString())->toBe('2026-05-10')
        ->and($invoice->issued_at->toDateString())->toBe('2026-04-03')
        ->and(Story::lines($invoice))->toBe([['Server S', 'recurring', 1000]])
        ->and(Invoice::count())->toBe(2);
});

it('runs the billing tick on a schedule and catches up missed cycles', function () {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 1000))->create();
    Meteric::invoicePending($acme);

    Story::at('2026-03-25 00:00');
    $this->artisan('meteric:run')->assertSuccessful();
    $midCycle = Invoice::count();

    Story::at('2026-04-10 12:05');
    $this->artisan('meteric:run')->assertSuccessful();
    $this->artisan('meteric:run')->assertSuccessful();
    $afterBoundary = Invoice::count();

    // Two boundaries (05-10, 06-10) pass with no tick.
    Story::at('2026-06-15 08:00');
    $this->artisan('meteric:run')->assertSuccessful();

    $catchUp = Invoice::query()->latest('id')->first();
    expect($midCycle)->toBe(1)
        ->and($afterBoundary)->toBe(2)
        ->and(Invoice::count())->toBe(3)
        ->and(Story::lines($catchUp))->toBe([['Server S', 'recurring', 1000], ['Server S', 'recurring', 1000]])
        ->and($catchUp->total_minor)->toBe(1000 * 2);
});

it('invoices renewals per event or pooled on the collection day', function (InvoiceSchedule $schedule, array $invoicesByTick) {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme(attributes: ['invoice_schedule' => $schedule, 'invoice_day' => 1, 'collected_through' => '2026-03-01']);
    Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 1000))->create();
    Story::at('2026-03-20 12:00');
    Meteric::subscribe()->account($acme)->add(Story::plan('Server M', 2500))->create();
    Meteric::invoicePending($acme);

    $seen = [];
    foreach (['2026-03-25', '2026-04-01', '2026-04-10 12:00', '2026-04-20 12:00', '2026-05-01'] as $tick) {
        Story::at($tick);
        $this->artisan('meteric:run')->assertSuccessful();
        $seen[$tick] = Invoice::count();
    }

    expect($seen)->toBe($invoicesByTick)
        ->and(Invoice::query()->latest('id')->first()->total_minor)->toBe($schedule === InvoiceSchedule::Collective ? 1000 + 2500 : 2500);
})->with([
    'immediate' => [InvoiceSchedule::Immediate, ['2026-03-25' => 1, '2026-04-01' => 1, '2026-04-10 12:00' => 2, '2026-04-20 12:00' => 3, '2026-05-01' => 3]],
    'collective' => [InvoiceSchedule::Collective, ['2026-03-25' => 0, '2026-04-01' => 1, '2026-04-10 12:00' => 1, '2026-04-20 12:00' => 1, '2026-05-01' => 2]],
]);

it('bills the first period when the trial ends', function () {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 1000))->trialDays(14)->create();
    $duringTrial = Meteric::invoicePending($acme);

    Story::at('2026-03-24 12:00');
    $this->artisan('meteric:run')->assertSuccessful();
    $first = Invoice::query()->first();

    expect($duringTrial)->toBeNull()
        ->and($first)->not->toBeNull()
        ->and(Story::lines($first))->toBe([['Server S', 'recurring', 1000]])
        ->and($first->lines()->first()->charge->covers->start->toDateString())->toBe('2026-03-24')
        ->and($sub->fresh()->state)->toBe(SubscriptionState::Active)
        ->and($sub->fresh()->current_period->end->toDateString())->toBe('2026-04-24');
});

// A trial bills nothing, so a change inside it settles nothing: no proration for an
// upgrade, no note for a refunded downgrade. The first month bills the new plan whole.
it('changes plan during a trial without charging or refunding trial time', function (string $from, string $to, ?DowngradePolicy $downgrade, int $first) {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $plans = ['Server S' => Story::plan('Server S', 1000), 'Server L' => Story::plan('Server L', 3000)];
    $sub = Meteric::subscribe()->account($acme)->add($plans[$from])->trialDays(14)->create();

    Meteric::changePlan($sub->items->first(), $plans[$to], $downgrade, at: Story::at('2026-03-15 12:00'));
    $duringTrial = Meteric::invoicePending($acme);

    Story::at('2026-03-24 12:00');
    $this->artisan('meteric:run')->assertSuccessful();

    expect($duringTrial)->toBeNull()
        ->and(CreditNote::count())->toBe(0)
        ->and(Story::lines(Invoice::query()->sole()))->toBe([[$to, 'recurring', $first]]);
})->with([
    'upgrade' => ['Server S', 'Server L', null, 3000],
    'refunded downgrade' => ['Server L', 'Server S', DowngradePolicy::Refund, 1000],
]);

it('flags an unpaid renewal invoice overdue and the subscription past due', function () {
    Event::fake([SubscriptionPastDue::class, InvoiceOverdue::class]);
    config(['meteric.invoice.net_days' => 14]);
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 1000))->create();
    $invoice = Meteric::invoicePending($acme);

    Story::at('2026-03-24 11:00');
    $beforeDue = Meteric::markOverdue();

    Story::at('2026-03-24 13:00');
    $this->artisan('meteric:mark-overdue')->assertSuccessful();
    $this->artisan('meteric:mark-overdue')->assertSuccessful();

    Story::at('2026-04-10 12:00');
    $stillBilled = Meteric::renew($sub->fresh());

    expect($invoice->due_at->toDateTimeString())->toBe('2026-03-24 12:00:00')
        ->and($beforeDue)->toBe(0)
        ->and($sub->fresh()->state)->toBe(SubscriptionState::PastDue)
        ->and($stillBilled)->toHaveCount(1);
    Event::assertDispatchedTimes(SubscriptionPastDue::class, 1);
    Event::assertDispatched(SubscriptionPastDue::class, fn ($e) => $e->subscription->is($sub) && $e->invoice->is($invoice));
    Event::assertDispatchedTimes(InvoiceOverdue::class, 1);
});

it('does not bill a postpaid period again when it was charged at its start', function (string $via) {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $price = Story::plan('Server S', 1000);
    if ($via === 'order') {
        Meteric::payOrder(Meteric::createOrder()->account($acme)->add($price, 1)->create(), Money::ofMinor(1000, 'EUR'));
    } else {
        Meteric::subscribe()->account($acme)->add($price)->create();
        Meteric::invoicePending($acme);
    }
    // An item billed in advance before it moved to arrears: its running period is paid.
    SubscriptionItem::query()->sole()->forceFill(['billing_mode' => BillingMode::InArrears])->save();

    $totals = [];
    foreach (['2026-04-10 12:00', '2026-05-10 12:00'] as $tick) {
        Story::at($tick);
        $this->artisan('meteric:run')->assertSuccessful();
        $totals[$tick] = Invoice::query()->orderBy('id')->pluck('total_minor')->all();
    }

    expect($totals)->toBe([
        '2026-04-10 12:00' => [1000],
        '2026-05-10 12:00' => [1000, 1000],
    ]);
})->with(['subscribed' => 'subscribed', 'ordered' => 'order']);

// Server S, 10.00 a month prepaid, signed up Mar 10 12:00, paid to Apr 10 12:00. Renewed
// late under Restart, the new month runs from the moment of renewal and costs one month;
// the gap is never billed. On time it follows on from Apr 10 as before.
it('restarts a lapsed prepaid period at the moment it is renewed', function (string $at, string $start, string $end) {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 1000))->create();
    Meteric::invoicePending($acme);

    $charges = Meteric::renew($sub, Story::at($at), LateRenewal::Restart);
    $invoice = Meteric::invoicePending($acme);

    expect($charges)->toHaveCount(1)
        ->and($charges[0]->covers->start->toDateTimeString())->toBe($start)
        ->and($charges[0]->covers->end->toDateTimeString())->toBe($end)
        ->and(Story::lines($invoice))->toBe([['Server S', 'recurring', 1000]])
        ->and($invoice->total_minor)->toBe(1000)
        ->and($sub->fresh()->current_period->end->toDateTimeString())->toBe($end);
})->with([
    'on time' => ['2026-04-10 12:00', '2026-04-10 12:00:00', '2026-05-10 12:00:00'],
    'one day late' => ['2026-04-11 12:00', '2026-04-11 12:00:00', '2026-05-11 12:00:00'],
    'ten days late' => ['2026-04-20 12:00', '2026-04-20 12:00:00', '2026-05-20 12:00:00'],
    'two periods late' => ['2026-06-01 09:00', '2026-06-01 09:00:00', '2026-07-01 09:00:00'],
]);

// The same lapse under the default CatchUp bills the month that followed Apr 10.
it('catches up a lapsed prepaid period by default', function () {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 1000))->create();
    Meteric::invoicePending($acme);

    $charges = Meteric::renew($sub, Story::at('2026-04-20 12:00'));

    expect($charges)->toHaveCount(1)
        ->and($charges[0]->covers->toRange())->toBe('["2026-04-10T12:00:00+00:00","2026-05-10T12:00:00+00:00")');
});

// A restart is bought once: a retry, a later restart and the tick all find the period paid.
it('bills a restarted period once', function () {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 1000))->create();
    Meteric::invoicePending($acme);

    $first = Meteric::renew($sub, Story::at('2026-04-20 12:00'), LateRenewal::Restart);
    $retry = Meteric::renew($sub->fresh(), Story::at('2026-04-20 12:00'), LateRenewal::Restart);
    $later = Meteric::renew($sub->fresh(), Story::at('2026-04-21 12:00'), LateRenewal::Restart);
    Story::at('2026-04-25 12:00');
    $this->artisan('meteric:run')->assertSuccessful();
    Meteric::invoicePending($acme);

    expect($first)->toHaveCount(1)
        ->and($retry)->toBe([])
        ->and($later)->toBe([])
        ->and(renewalInvoices())->toBe([[['Server S', 'recurring', 1000]], [['Server S', 'recurring', 1000]]]);
});

// 20% off for three terms, applied after the signup was invoiced. Renewed ten days late,
// the fresh month spends the first: 8.00.
it('carries a discount with terms left onto a restarted period', function () {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 1000))->create();
    Meteric::invoicePending($acme);
    $discount = Meteric::applyDiscount($sub->items->first(), DiscountSpec::percent('20', 'TWENTY', terms: 3));
    Meteric::renew($sub->fresh(), Story::at('2026-04-20 12:00'), LateRenewal::Restart);

    expect(Story::lines(Meteric::invoicePending($acme)))->toBe([['Server S', 'recurring', 1000], ['Server S', 'discount', -200]])
        ->and($discount->fresh()->termsLeft())->toBe(2);
});

// A move to 100.00 a year deferred to the renewal lands on the restarted period:
// Apr 20 2026 to Apr 20 2027 at the yearly price.
it('lands a deferred term change on a restarted period', function () {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $month = Story::plan('Server S', 1000);
    $year = Story::plan('Server S', 10000, 'year', product: $month->product);
    $sub = Meteric::subscribe()->account($acme)->add($month)->create();
    Meteric::invoicePending($acme);
    Meteric::changePlan($sub->items->first(), $year, upgrade: UpgradePolicy::Defer, at: Story::at('2026-04-01'));

    $charges = Meteric::renew($sub->fresh(), Story::at('2026-04-20 12:00'), LateRenewal::Restart);

    expect($charges[0]->covers->toRange())->toBe('["2026-04-20T12:00:00+00:00","2027-04-20T12:00:00+00:00")')
        ->and(Story::lines(Meteric::invoicePending($acme)))->toBe([['Server S', 'recurring', 10000]]);
});

// Postpaid Server S, 10.00 a month plus storage at 0.02 a GB. 100 GB in the month that ran,
// 50 GB in the gap, 200 GB in the restarted month. The month that ran bills when the
// renewal settles it, its usage rolled up first as meteric:run does, the restarted one at
// its end, and the gap's 50 GB falls in no period, so it is never billed.
it('settles the period that ran and bills nothing for the gap when a postpaid item restarts', function () {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $plan = Story::plan('Server S', 1000, mode: BillingMode::InArrears);
    MeterDimension::create([
        'product_id' => $plan->product_id, 'key' => 'storage', 'unit' => 'GB',
        'aggregation' => Aggregation::Sum, 'rate' => '0.02000000', 'currency' => 'EUR', 'included_qty' => 0,
    ]);
    $sub = Meteric::subscribe()->account($acme)->add($plan)->create();
    $item = $sub->items->first();
    Meteric::recordUsage($item, 'storage', 100, Story::at('2026-03-20'), 'ran');
    Meteric::recordUsage($item, 'storage', 50, Story::at('2026-04-15'), 'gap');

    Story::at('2026-04-20 12:00');
    Meteric::rollupUsage($item, $item->current_period);
    Meteric::renew($sub, Story::at('2026-04-20 12:00'), LateRenewal::Restart);
    $ran = Meteric::invoicePending($acme);
    Meteric::recordUsage($item->fresh(), 'storage', 200, Story::at('2026-05-01'), 'restarted');
    Story::at('2026-05-20 12:00');
    $this->artisan('meteric:run')->assertSuccessful();

    expect(Story::lines($ran))->toBe([['Server S', 'recurring', 1000], ['Server S', 'usage', 200]])
        ->and(renewalInvoices())->toBe([
            [['Server S', 'recurring', 1000], ['Server S', 'usage', 200]],
            [['Server S', 'recurring', 1000], ['Server S', 'usage', 400]],
        ]);
});

// A host that renews some subscriptions itself keeps the tick off them.
it('leaves a subscription the renewal gate refuses to the host', function () {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $kept = Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 1000))->create();
    $left = Meteric::subscribe()->account($acme)->add(Story::plan('Server M', 2000))->create();
    Meteric::invoicePending($acme);
    app()->instance(RenewalGate::class, new class($left->id) implements RenewalGate
    {
        public function __construct(private string $refused) {}

        public function renewsOnTick(Subscription $subscription): bool
        {
            return $subscription->id !== $this->refused;
        }
    });

    Story::at('2026-04-10 12:00');
    $this->artisan('meteric:run')->assertSuccessful();

    expect($kept->fresh()->current_period->end->toDateString())->toBe('2026-05-10')
        ->and($left->fresh()->current_period->end->toDateString())->toBe('2026-04-10')
        ->and(Invoice::count())->toBe(2);
});
