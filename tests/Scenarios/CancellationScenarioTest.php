<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Meteric\Enums\Aggregation;
use Meteric\Enums\BillingMode;
use Meteric\Enums\ItemState;
use Meteric\Enums\PricingModel;
use Meteric\Enums\SubscriptionState;
use Meteric\Events\SubscriptionCanceled;
use Meteric\Events\SubscriptionCancellationScheduled;
use Meteric\Events\SubscriptionPaused;
use Meteric\Events\SubscriptionResumed;
use Meteric\Exceptions\WithinMinimumTerm;
use Meteric\Facades\Meteric;
use Meteric\Models\CreditNote;
use Meteric\Models\Invoice;
use Meteric\Models\MeterDimension;
use Meteric\Models\Price;
use Meteric\Models\Subscription;
use Meteric\Tests\Scenarios\Story;

uses(RefreshDatabase::class);

/** Server S at 10.00 a month, prepaid or postpaid, or Storage GB postpaid at 0.05 per GB. */
function cancellationPlan(string $kind): Price
{
    if ($kind === 'prepaid') {
        return Story::plan('Server S', 1000);
    }
    if ($kind === 'postpaid flat') {
        return Story::plan('Server S', 1000, mode: BillingMode::InArrears);
    }

    $price = Story::plan('Storage GB', 0, mode: BillingMode::InArrears, attributes: ['pricing_model' => PricingModel::Metered]);
    MeterDimension::create([
        'product_id' => $price->product_id, 'key' => 'storage', 'unit' => 'GB',
        'aggregation' => Aggregation::Sum, 'rate' => '0.05000000', 'currency' => 'EUR', 'included_qty' => 0,
    ]);

    return $price;
}

function cancellationSubscribe(string $kind, array $attrs = []): Subscription
{
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $price = cancellationPlan($kind);
    $price->forceFill($attrs)->save();
    $sub = Meteric::subscribe()->account($acme)->add($price)->create();
    Meteric::invoicePending($acme);

    if ($kind === 'postpaid') {
        Meteric::recordUsage($sub->items->first(), 'storage', 120, CarbonImmutable::parse('2026-03-15'), 'storage-0315');
    }

    return $sub;
}

function cancellationInvoices(): array
{
    return Invoice::query()->orderBy('id')->get()->map(fn (Invoice $i) => Story::lines($i))->all();
}

it('cancels at period end, bills up to the boundary and nothing after', function (string $kind, array $invoices) {
    Event::fake([SubscriptionCancellationScheduled::class, SubscriptionCanceled::class]);
    $sub = cancellationSubscribe($kind);

    Story::at('2026-03-25 10:00');
    Meteric::cancel($sub, 'period_end', meta: ['reason' => 'moving away']);
    if ($kind === 'postpaid') {
        Meteric::recordUsage($sub->items->first(), 'storage', 80, CarbonImmutable::parse('2026-04-01'), 'storage-0401');
    }

    Story::at('2026-04-10 12:00');
    $this->artisan('meteric:run')->assertSuccessful();
    Story::at('2026-05-10 12:00');
    $this->artisan('meteric:run')->assertSuccessful();

    $sub->refresh();
    expect(cancellationInvoices())->toBe($invoices)
        ->and($sub->state)->toBe(SubscriptionState::Canceled)
        ->and($sub->canceled_at->toDateTimeString())->toBe('2026-04-10 12:00:00')
        ->and($sub->metadata['cancellation'])->toBe(['reason' => 'moving away'])
        ->and($sub->items->first()->state)->toBe(ItemState::Canceled);
    Event::assertDispatched(SubscriptionCancellationScheduled::class, fn ($e) => $e->at->toDateTimeString() === '2026-04-10 12:00:00' && $e->meta === ['reason' => 'moving away']);
    Event::assertDispatchedTimes(SubscriptionCanceled::class, 1);
})->with([
    'prepaid' => ['prepaid', [[['Server S', 'recurring', 1000]]]],
    'postpaid flat' => ['postpaid flat', [[['Server S', 'recurring', 1000]]]],
    'postpaid' => ['postpaid', [[['Storage GB', 'usage', (120 + 80) * 5]]]],
]);

it('cancels now without a refund', function (string $kind, array $invoices) {
    Event::fake([SubscriptionCanceled::class]);
    $sub = cancellationSubscribe($kind);

    Story::at('2026-03-25 10:00');
    Meteric::cancel($sub, 'now');
    Meteric::invoicePending($sub->account);
    Story::at('2026-04-10 12:00');
    $this->artisan('meteric:run')->assertSuccessful();

    expect(cancellationInvoices())->toBe($invoices)
        ->and(CreditNote::count())->toBe(0)
        ->and($sub->fresh()->state)->toBe(SubscriptionState::Canceled)
        ->and($sub->fresh()->canceled_at->toDateTimeString())->toBe('2026-03-25 10:00:00');
    Event::assertDispatchedTimes(SubscriptionCanceled::class, 1);
})->with([
    'prepaid' => ['prepaid', [[['Server S', 'recurring', 1000]]]],
    // 358 of the 744 hours from 03-10 12:00 ran: 1000 less the 519 left.
    'postpaid flat' => ['postpaid flat', [[['Server S', 'prorated', 1000 - 519]]]],
    'postpaid' => ['postpaid', [[['Storage GB', 'usage', 120 * 5]]]],
]);

it('cancels to a boundary picked from the offered options', function () {
    $sub = cancellationSubscribe('prepaid');

    Story::at('2026-03-25 10:00');
    $options = Meteric::cancellationOptions($sub, 3);
    Meteric::cancel($sub, $options[1]);

    foreach (['2026-04-10 12:00', '2026-05-10 12:00', '2026-06-10 12:00'] as $tick) {
        Story::at($tick);
        $this->artisan('meteric:run')->assertSuccessful();
    }

    expect(array_map(fn ($d) => $d->toDateString(), $options))->toBe(['2026-04-10', '2026-05-10', '2026-06-10'])
        ->and(cancellationInvoices())->toBe([[['Server S', 'recurring', 1000]], [['Server S', 'recurring', 1000]]])
        ->and($sub->fresh()->canceled_at->toDateString())->toBe('2026-05-10');
});

it('holds a cancellation to the minimum term', function (array $attrs, ?string $committed, string $firstOption) {
    $sub = cancellationSubscribe('prepaid', $attrs);

    Story::at('2026-03-25 10:00');
    $options = Meteric::cancellationOptions($sub, 3);
    $refused = null;
    try {
        Meteric::cancel($sub, 'period_end');
    } catch (WithinMinimumTerm $e) {
        $refused = $e->earliest()->toDateString();
    }

    expect(Meteric::committedUntil($sub)?->toDateString())->toBe($committed)
        ->and($options[0]->toDateString())->toBe($firstOption)
        ->and($refused)->toBe($committed === null ? null : $firstOption)
        ->and($sub->fresh()->cancel_at?->toDateString())->toBe($committed === null ? '2026-04-10' : null)
        ->and(Meteric::cancel($sub->fresh(), 'now')->state)->toBe(SubscriptionState::Canceled);
})->with([
    'without minimum term' => [[], null, '2026-04-10'],
    'with a 12 month minimum term' => [['minimum_term_periods' => 12], '2027-03-10', '2027-03-10'],
]);

it('refuses a cancellation inside the notice window', function () {
    $sub = cancellationSubscribe('prepaid', ['cancel_notice_days' => 30]);

    Story::at('2026-03-25 10:00');
    $options = Meteric::cancellationOptions($sub, 2);

    expect(fn () => Meteric::cancel($sub, 'period_end'))->toThrow(InvalidArgumentException::class)
        ->and(array_map(fn ($d) => $d->toDateString(), $options))->toBe(['2026-05-10', '2026-06-10'])
        ->and(Meteric::cancel($sub->fresh(), $options[0])->cancel_at->toDateString())->toBe('2026-05-10');
});

it('stops billing while paused and starts a fresh cycle on resume', function () {
    Event::fake([SubscriptionPaused::class, SubscriptionResumed::class]);
    $sub = cancellationSubscribe('prepaid');

    Story::at('2026-03-25 10:00');
    Meteric::pause($sub);
    Story::at('2026-04-10 12:00');
    $this->artisan('meteric:run')->assertSuccessful();
    $whilePaused = Invoice::count();

    Story::at('2026-05-05 09:00');
    Meteric::resume($sub->fresh());
    $resumed = Meteric::invoicePending($sub->account);

    expect($whilePaused)->toBe(1)
        ->and(Story::lines($resumed))->toBe([['Server S', 'recurring', 1000]])
        ->and($resumed->total_minor)->toBe(1000)
        ->and($sub->fresh()->state)->toBe(SubscriptionState::Active)
        ->and($sub->fresh()->current_period->end->toDateTimeString())->toBe('2026-06-05 09:00:00');
    Event::assertDispatched(SubscriptionPaused::class);
    Event::assertDispatched(SubscriptionResumed::class);
});

// Server S 30.00 a month, April paid. Paused Apr 10, resumed Apr 20: the new cycle runs
// Apr 20 to May 20, April is paid to May 1, so May 1 to May 20 bills: 19 of 30 days, 19.00.
it('bills the part of the resumed cycle that the paid period does not cover', function () {
    Story::at('2026-04-01');
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 3000))->create();
    Meteric::invoicePending($acme);

    Story::at('2026-04-10');
    Meteric::pause($sub->fresh());
    Meteric::resume($sub->fresh(), Story::at('2026-04-20'));
    $resumed = Meteric::invoicePending($acme);

    Meteric::renew($sub->fresh(), Story::at('2026-05-20'));

    expect(Story::lines($resumed))->toBe([['Server S', 'prorated', 1900]])
        ->and($resumed->lines()->first()->charge->covers->label())->toBe('2026-05-01 to 2026-05-19')
        ->and(Story::lines(Meteric::invoicePending($acme)))->toBe([['Server S', 'recurring', 3000]]);
});

// Server S 31.00 a month. A cancellation for May 16 bills May only to then: 15 of 31 days, 15.00.
it('bills a period that a scheduled cancellation cuts short only up to the cancel date', function () {
    Story::at('2026-04-01');
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 3100))->create();
    Meteric::invoicePending($acme);
    Meteric::cancel($sub, CarbonImmutable::parse('2026-05-16Z'), Story::at('2026-04-10'));

    Story::at('2026-05-01');
    $this->artisan('meteric:run')->assertSuccessful();
    $may = Invoice::query()->latest('id')->first();
    Story::at('2026-05-16');
    $this->artisan('meteric:run')->assertSuccessful();

    expect(Story::lines($may))->toBe([['Server S', 'prorated', 1500]])
        ->and($may->lines()->first()->charge->covers->label())->toBe('2026-05-01 to 2026-05-15')
        ->and(Invoice::count())->toBe(2)
        ->and($sub->fresh()->state)->toBe(SubscriptionState::Canceled)
        ->and($sub->fresh()->canceled_at->toDateString())->toBe('2026-05-16');
});
