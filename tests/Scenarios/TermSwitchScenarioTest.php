<?php

declare(strict_types=1);

use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Meteric\Enums\Aggregation;
use Meteric\Enums\BillingMode;
use Meteric\Enums\ChargeState;
use Meteric\Enums\DiscountsOnSwitch;
use Meteric\Enums\DiscountState;
use Meteric\Enums\DowngradePolicy;
use Meteric\Enums\InvoiceSchedule;
use Meteric\Enums\LineKind;
use Meteric\Enums\PricingModel;
use Meteric\Enums\UpgradePolicy;
use Meteric\Exceptions\TermNotSwitchable;
use Meteric\Facades\Meteric;
use Meteric\Models\BillingAccount;
use Meteric\Models\BillingPeriod;
use Meteric\Models\Charge;
use Meteric\Models\CreditNote;
use Meteric\Models\Invoice;
use Meteric\Models\InvoiceLine;
use Meteric\Models\MeterDimension;
use Meteric\Models\Price;
use Meteric\Models\SubscriptionItem;
use Meteric\Pricing\DiscountSpec;
use Meteric\Subscriptions\TermSwitchPreview;
use Meteric\Tests\Scenarios\Story;

uses(RefreshDatabase::class);

it('switches Server S to another term mid-period', function (
    array $from, array $to, string $start, string $switch, ?DowngradePolicy $policy, int $unused, string $openingEnd, array $lines,
) {
    Story::at($start);
    $acme = Story::acme();
    $current = Story::plan('Server S', $from[0], $from[1]);
    $target = Story::plan('Server S', $to[0], $to[1], product: $current->product);
    $sub = Meteric::subscribe()->account($acme)->add($current)->create();
    $item = $sub->items->first();
    expect(Meteric::invoicePending($acme)->total_minor)->toBe($from[0]);

    $at = Story::at($switch);
    $preview = Meteric::previewTermSwitch($item, $target, $at);

    expect($preview->closing->end->equalTo($at))->toBeTrue()
        ->and($preview->opening->start->equalTo($at))->toBeTrue()
        ->and($preview->opening->end->toDateString())->toBe($openingEnd)
        ->and($preview->unused->getMinorAmount()->toInt())->toBe($unused)
        ->and($preview->usage->getMinorAmount()->toInt())->toBe(0)
        ->and($preview->recurring->getMinorAmount()->toInt())->toBe($to[0])
        ->and($preview->total()->getMinorAmount()->toInt())->toBe($to[0] - $unused)
        ->and($preview->billing)->toBe(BillingMode::InAdvance)
        ->and($preview->settlement->getMinorAmount()->toInt())->toBe(0)
        ->and($preview->recurringBilledAt()->equalTo($at))->toBeTrue();

    $item = Meteric::switchTerm($item, $target, $at, $policy);
    $invoice = Meteric::invoicePending($acme);
    $total = array_sum(array_column($lines, 2));

    expect(Story::lines($invoice))->toBe($lines)
        ->and([$invoice->subtotal_minor, $invoice->tax_minor, $invoice->total_minor])->toBe([$total, 0, $total])
        ->and($preview->nowGross()->getMinorAmount()->toInt())->toBe($invoice->total_minor)
        ->and($item->price_id)->toBe($target->id)
        ->and($item->current_period->start->equalTo($at))->toBeTrue()
        ->and($item->current_period->end->toDateString())->toBe($openingEnd)
        ->and($sub->fresh()->current_period->end->toDateString())->toBe($openingEnd)
        ->and((int) CreditNote::sum('amount_minor'))->toBe($policy === DowngradePolicy::Refund ? $unused : 0);

    Meteric::renew($sub->fresh(), Story::at($openingEnd));
    expect(Story::lines(Meteric::invoicePending($acme)))->toBe([['Server S', 'recurring', $to[0]]]);
})->with([
    // 15 of 30 days unused: 5.00 back by credit note against April, the year billed whole.
    'monthly to yearly, refunded' => [[1000, 'month'], [10000, 'year'], '2026-04-01', '2026-04-16', DowngradePolicy::Refund, 500, '2027-04-16',
        [['Server S', 'recurring', 10000]]],
    'monthly to yearly, forfeited' => [[1000, 'month'], [10000, 'year'], '2026-04-01', '2026-04-16', DowngradePolicy::Discard, 500, '2027-04-16',
        [['Server S', 'recurring', 10000]]],
    // 183 of 365 days unused at 0.20 a day: 36.60, forfeited.
    'yearly to monthly, forfeited' => [[7300, 'year'], [1000, 'month'], '2026-01-01', '2026-07-02', DowngradePolicy::Discard, 3660, '2026-08-02',
        [['Server S', 'recurring', 1000]]],
]);

it('refuses a term switch Server S cannot make', function (string $case) {
    Story::at('2026-04-01');
    $acme = Story::acme();
    $monthly = Story::plan('Server S', 1000);
    $sub = Meteric::subscribe()->account($acme)->add($monthly)->create();
    $item = $sub->items->first();

    [$price, $at] = match ($case) {
        'one-off' => [Story::plan('Server S', 5000, attributes: ['interval' => null, 'pricing_model' => PricingModel::OneOff], product: $monthly->product), Story::at('2026-04-16')],
        // A switch after the period first renews into the period it falls in, so the one
        // with no running period to settle is a switch before the period starts.
        'before the period' => [Story::plan('Server S', 10000, 'year', product: $monthly->product), CarbonImmutable::parse('2026-03-20Z')],
    };

    expect(fn () => Meteric::previewTermSwitch($item, $price, $at))->toThrow(TermNotSwitchable::class)
        ->and(fn () => Meteric::switchTerm($item, $price, $at))->toThrow(TermNotSwitchable::class)
        ->and($item->fresh()->price_id)->toBe($monthly->id)
        ->and(Meteric::invoicePending($acme)->total_minor)->toBe(1000);
})->with(['one-off', 'before the period']);

it('refuses to defer a term switch', function () {
    Story::at('2026-04-01');
    $monthly = Story::plan('Server S', 1000);
    $sub = Meteric::subscribe()->account(Story::acme())->add($monthly)->create();

    expect(fn () => Meteric::switchTerm($sub->items->first(), Story::plan('Server S', 10000, 'year', product: $monthly->product), downgrade: DowngradePolicy::Defer))
        ->toThrow(InvalidArgumentException::class);
});

// A deferred change onto another cycle moves no money inside the period. The renewal
// bills the period that ran at the old term (postpaid) and opens the next one on the new
// term, billed in full at its start (prepaid) or its end (postpaid).
it('moves Server S onto another term at the renewal', function (
    array $from, array $to, BillingMode $mode, string $start, string $change, string $boundary, array $atBoundary, string $nextEnd, array $atNextEnd,
) {
    Story::at($start);
    $acme = Story::acme();
    $current = Story::plan('Server S', $from[0], $from[1], mode: $mode);
    $target = Story::plan('Server S', $to[0], $to[1], mode: $mode, product: $current->product);
    $sub = Meteric::subscribe()->account($acme)->add($current)->create();
    Meteric::invoicePending($acme);

    $item = Meteric::changePlan($sub->items->first(), $target, DowngradePolicy::Defer, UpgradePolicy::Defer, Story::at($change));

    expect($item->price_id)->toBe($current->id)
        ->and($item->hasPendingChange())->toBeTrue()
        ->and(Meteric::invoicePending($acme))->toBeNull();

    Meteric::renew($sub->fresh(), Story::at($boundary));
    $renewed = Meteric::invoicePending($acme);
    $item = $item->fresh();

    expect($renewed === null ? [] : Story::lines($renewed))->toBe($atBoundary)
        ->and($item->price_id)->toBe($target->id)
        ->and($item->hasPendingChange())->toBeFalse()
        ->and($item->current_period->start->toDateString())->toBe($boundary)
        ->and($item->current_period->end->toDateString())->toBe($nextEnd);

    Meteric::renew($sub->fresh(), Story::at($nextEnd));
    expect(Story::lines(Meteric::invoicePending($acme)))->toBe($atNextEnd);
})->with([
    // April billed at 10.00 on Apr 1; May 1 bills the year from May 1 at 100.00.
    'monthly to yearly, prepaid' => [[1000, 'month'], [10000, 'year'], BillingMode::InAdvance, '2026-04-01', '2026-04-16', '2026-05-01',
        [['Server S', 'recurring', 10000]], '2027-05-01', [['Server S', 'recurring', 10000]]],
    // 2026 billed at 73.00 on Jan 1; Jan 1 2027 bills January at 10.00.
    'yearly to monthly, prepaid' => [[7300, 'year'], [1000, 'month'], BillingMode::InAdvance, '2026-01-01', '2026-07-02', '2027-01-01',
        [['Server S', 'recurring', 1000]], '2027-02-01', [['Server S', 'recurring', 1000]]],
    // May 1 bills April at 10.00; the year from May 1 is billed at its end, 100.00.
    'monthly to yearly, postpaid' => [[1000, 'month'], [10000, 'year'], BillingMode::InArrears, '2026-04-01', '2026-04-16', '2026-05-01',
        [['Server S', 'recurring', 1000]], '2027-05-01', [['Server S', 'recurring', 10000]]],
    // Jan 1 2027 bills 2026 at 73.00; January is billed on Feb 1 at 10.00.
    'yearly to monthly, postpaid' => [[7300, 'year'], [1000, 'month'], BillingMode::InArrears, '2026-01-01', '2026-07-02', '2027-01-01',
        [['Server S', 'recurring', 7300]], '2027-02-01', [['Server S', 'recurring', 1000]]],
]);

it('refuses Server S another term unless the change waits', function (?UpgradePolicy $upgrade) {
    Story::at('2026-04-01');
    $acme = Story::acme();
    $monthly = Story::plan('Server S', 1000);
    $sub = Meteric::subscribe()->account($acme)->add($monthly)->create();
    Meteric::invoicePending($acme);

    expect(fn () => Meteric::changePlan($sub->items->first(), Story::plan('Server S', 10000, 'year', product: $monthly->product), upgrade: $upgrade, at: Story::at('2026-04-16')))
        ->toThrow(InvalidArgumentException::class, 'switchTerm')
        ->and($sub->items->first()->fresh()->hasPendingChange())->toBeFalse()
        ->and(Meteric::invoicePending($acme))->toBeNull();
})->with([
    'prorate' => [UpgradePolicy::Prorate],
    'discard' => [UpgradePolicy::Discard],
    'no policy' => [null],
]);

// The deferred year never lands: dropped, cancelled with the subscription, or replaced
// by an immediate change. Server L 30.00 from Apr 16 prorates 20.00 for 15 of 30 days.
it('lands no deferred term on Server S when something comes first', function (string $case, array $lines, string $price) {
    Story::at('2026-04-01');
    $acme = Story::acme();
    $monthly = Story::plan('Server S', 1000);
    $yearly = Story::plan('Server S', 10000, 'year', product: $monthly->product);
    $serverL = Story::plan('Server L', 3000);
    $sub = Meteric::subscribe()->account($acme)->add($monthly)->create();
    Meteric::invoicePending($acme);
    $item = Meteric::changePlan($sub->items->first(), $yearly, upgrade: UpgradePolicy::Defer, at: Story::at('2026-04-10'));

    match ($case) {
        'pending change dropped' => Meteric::cancelPendingChange($item),
        'cancelled at the period end' => Meteric::cancel($sub->fresh(), 'period_end', Story::at('2026-04-16')),
        'immediate change after it' => Meteric::changePlan($item->fresh(), $serverL, upgrade: UpgradePolicy::Prorate, at: Story::at('2026-04-16')),
    };
    $mid = Meteric::invoicePending($acme);

    // A cancellation leaves the queued change in place; the renewal that would apply it never runs.
    expect($item->fresh()->hasPendingChange())->toBe($case === 'cancelled at the period end')
        ->and($mid === null ? [] : Story::lines($mid))->toBe($case === 'immediate change after it' ? [['Server S', 'prorated', 1000]] : []);

    Meteric::renew($sub->fresh(), Story::at('2026-05-01'));
    $may = Meteric::invoicePending($acme);

    expect($may === null ? [] : Story::lines($may))->toBe($lines)
        ->and($item->fresh()->price_id)->toBe(['monthly' => $monthly->id, 'Server L' => $serverL->id][$price]);
})->with([
    ['pending change dropped', [['Server S', 'recurring', 1000]], 'monthly'],
    ['cancelled at the period end', [], 'monthly'],
    ['immediate change after it', [['Server L', 'recurring', 3000]], 'Server L'],
]);

it('switches a postpaid Server S from monthly to yearly, billing the month it ran', function () {
    Story::at('2026-04-01');
    $acme = Story::acme();
    $monthly = Story::plan('Server S', 1000, mode: BillingMode::InArrears);
    $yearly = Story::plan('Server S', 10000, 'year', mode: BillingMode::InArrears, product: $monthly->product);
    $sub = Meteric::subscribe()->account($acme)->add($monthly)->create();

    Story::at('2026-04-16');
    $item = Meteric::switchTerm($sub->items->first(), $yearly, downgrade: DowngradePolicy::Refund);
    $switched = Meteric::invoicePending($acme);

    Story::at('2027-04-16');
    Meteric::renew($sub->fresh());
    $year = Meteric::invoicePending($acme);

    expect(array_map(fn ($l) => [$l[1], $l[2]], Story::lines($switched)))->toBe([['prorated', 1000 * 15 / 30]])
        ->and($item->current_period->end->toDateString())->toBe('2027-04-16')
        ->and(Story::lines($year))->toBe([['Server S', 'recurring', 10000]])
        ->and(CreditNote::count())->toBe(0);
});

// What comes back is the rest of April at the plan the item is on, out of what April's
// invoices still hold. Server L 30.00, Server M 10.00, both monthly, April 30 days.
it('refunds the unused rest of a month from what its invoices still hold', function (string $case, int $refunded) {
    Story::at('2026-04-01');
    $acme = Story::acme();
    $serverL = Story::plan('Server L', 3000);
    $serverM = Story::plan('Server M', 1000);
    $start = $case === 'after an upgrade' ? $serverM : $serverL;
    $sub = Meteric::subscribe()->account($acme)->add($start)->create();
    $april = Meteric::invoicePending($acme);
    $item = $sub->items->first();

    $switch = match ($case) {
        // Refund down to M on Apr 16 returns 10.00. On Apr 23 12:00 a quarter of April is
        // left at M: 2.50, out of the 20.00 the invoice still holds.
        'after a refund downgrade' => (function () use (&$item, $serverM) {
            $item = Meteric::changePlan($item, $serverM, DowngradePolicy::Refund, at: Story::at('2026-04-16'));

            return '2026-04-23 12:00';
        })(),
        // April credited in full: nothing is left to return.
        'after a full note' => (function () use ($april) {
            Meteric::creditNote($april, Money::ofMinor(3000, 'EUR'), 'Goodwill');

            return '2026-04-16';
        })(),
        // Up to L on Apr 10 bills 14.00 for 21 of 30 days. On Apr 18 12:00 there are 12.5
        // of 30 days left at L: 12.50.
        'after an upgrade' => (function () use (&$item, $serverL, $acme) {
            $item = Meteric::changePlan($item, $serverL, at: Story::at('2026-04-10'));
            expect(Meteric::invoicePending($acme)->total_minor)->toBe(1400);

            return '2026-04-18 12:00';
        })(),
    };

    $yearly = Story::plan('Server Y', 10000, 'year');
    $at = Story::at($switch);
    expect(Meteric::previewTermSwitch($item, $yearly, $at)->unused->getMinorAmount()->toInt())->toBe($refunded);

    Meteric::switchTerm($item, $yearly, $at, DowngradePolicy::Refund);

    expect((int) CreditNote::query()->where('reason', 'like', 'Unused%')->sum('amount_minor'))->toBe($refunded);
})->with([
    ['after a refund downgrade', 250],
    ['after a full note', 0],
    ['after an upgrade', 1250],
]);

// Postpaid term switches, followed through every document they produce. Acme is a
// German consumer, so every line carries 19% VAT. Server S runs 30.00 a month or
// 300.00 a year unless a story says otherwise, each billed when its period has run.

/** @return array{0: BillingAccount, 1: Price, 2: Price} */
function tsPostpaid(string $start, int $monthly = 3000, int $yearly = 30000): array
{
    Story::at($start);
    $month = Story::plan('Server S', $monthly, mode: BillingMode::InArrears);
    $year = Story::plan('Server S', $yearly, 'year', mode: BillingMode::InArrears, product: $month->product);

    return [Story::acme('DE'), $month, $year];
}

function tsStorage(Price $price): void
{
    MeterDimension::create([
        'product_id' => $price->product_id, 'key' => 'storage', 'unit' => 'GB',
        'aggregation' => Aggregation::Sum, 'rate' => '0.02000000', 'currency' => 'EUR', 'included_qty' => 0,
    ]);
}

/**
 * Preview the switch, make it as the panel does and invoice what it left pending.
 *
 * @return array{0: SubscriptionItem, 1: TermSwitchPreview}
 */
function tsSwitch(SubscriptionItem $item, Price $to, string $at, ?DiscountsOnSwitch $discounts = null): array
{
    $at = Story::at($at);
    $preview = Meteric::previewTermSwitch($item, $to, $at, $discounts);
    $item = Meteric::switchTerm($item, $to, $at, DowngradePolicy::Discard, $discounts);
    Meteric::invoiceAllPending($item->subscription->account);

    return [$item, $preview];
}

/** The preview as [[net, tax, gross] billed now, [billed on, net, tax, gross] of the new period]. */
function tsPreview(TermSwitchPreview $p): array
{
    $minor = fn ($m): int => $m->getMinorAmount()->toInt();

    return [
        [$minor($p->now()), $minor($p->nowTax), $minor($p->nowGross())],
        [$p->recurringBilledAt()->toDateString(), $minor($p->recurring), $minor($p->recurringTax), $minor($p->recurringGross())],
    ];
}

function tsRun(string $at): void
{
    Story::at($at);
    test()->artisan('meteric:run')->assertSuccessful();
}

/** Every invoice Acme holds, oldest first, as [issued on, lines, net, tax, gross]. */
function tsInvoices(BillingAccount $acme): array
{
    return Invoice::query()->where('account_id', $acme->id)->orderBy('issued_at')->orderBy('id')->get()
        ->map(fn (Invoice $i) => [$i->issued_at->toDateString(), Story::lines($i), (int) $i->subtotal_minor, (int) $i->tax_minor, (int) $i->total_minor])
        ->all();
}

/**
 * The ledger once a story has run: what was invoiced comes to $net, the delivered
 * days at each price. The item's billed windows run end to end from $from to $to,
 * so no day is billed twice or left out. Nothing waits without a document, no
 * credit note was needed, and no line but a discount is negative.
 */
function tsLedger(BillingAccount $acme, SubscriptionItem $item, int $net, string $from, string $to): void
{
    $windows = Charge::query()->where('origin_type', 'subscription_item')->where('origin_id', $item->id)
        ->whereIn('kind', [LineKind::Recurring->value, LineKind::Prorated->value])
        ->where('state', '<>', ChargeState::Void->value)->get()
        ->map(fn (Charge $c) => $c->covers)->sortBy(fn ($p) => $p->start->getTimestamp())->values();

    $cursor = CarbonImmutable::parse($from, 'UTC');
    foreach ($windows as $window) {
        expect($window->start->toIso8601String())->toBe($cursor->toIso8601String());
        $cursor = $window->end;
    }

    expect($cursor->toDateString())->toBe($to)
        ->and((int) Invoice::query()->where('account_id', $acme->id)->sum('subtotal_minor'))->toBe($net)
        ->and(Charge::query()->where('account_id', $acme->id)->where('state', ChargeState::Pending->value)->count())->toBe(0)
        ->and(CreditNote::count())->toBe(0)
        ->and(InvoiceLine::query()->where('amount_minor', '<', 0)->where('kind', '<>', LineKind::Discount->value)->count())->toBe(0);
}

it('switches postpaid Server S from monthly to yearly on day 10 of a 30-day month', function () {
    [$acme, $month, $year] = tsPostpaid('2026-04-01');
    $sub = Meteric::subscribe()->account($acme)->add($month)->create();

    [$item, $preview] = tsSwitch($sub->items->first(), $year, '2026-04-11');
    tsRun('2027-04-11');

    // Apr 1 to 10 is 10 of 30 days at 30.00: 10.00. The year from Apr 11 bills 300.00 once it has run.
    expect(tsInvoices($acme))->toBe([
        ['2026-04-11', [['Server S', 'prorated', 1000]], 1000, 190, 1190],
        ['2027-04-11', [['Server S', 'recurring', 30000]], 30000, 5700, 35700],
    ]);
    tsLedger($acme, $item, 1000 + 30000, '2026-04-01', '2027-04-11');
    expect(tsPreview($preview))->toBe([[1000, 190, 1190], ['2027-04-11', 30000, 5700, 35700]]);
});

it('switches postpaid Server S from yearly to monthly in month 5', function () {
    [$acme, $month, $year] = tsPostpaid('2026-01-01', yearly: 36500);
    $sub = Meteric::subscribe()->account($acme)->add($year)->create();

    [$item, $preview] = tsSwitch($sub->items->first(), $month, '2026-05-16');
    tsRun('2026-06-16');
    tsRun('2026-07-16');

    // Jan 1 to May 15 is 135 of 365 days at 365.00: 135.00. Then two months at 30.00.
    expect(tsInvoices($acme))->toBe([
        ['2026-05-16', [['Server S', 'prorated', 13500]], 13500, 2565, 16065],
        ['2026-06-16', [['Server S', 'recurring', 3000]], 3000, 570, 3570],
        ['2026-07-16', [['Server S', 'recurring', 3000]], 3000, 570, 3570],
    ]);
    tsLedger($acme, $item, 13500 + 3000 + 3000, '2026-01-01', '2026-07-16');
    expect(tsPreview($preview))->toBe([[13500, 2565, 16065], ['2026-06-16', 3000, 570, 3570]]);
});

it('bills postpaid usage once on either side of a term switch', function () {
    [$acme, $month, $year] = tsPostpaid('2026-04-01');
    tsStorage($month);
    $sub = Meteric::subscribe()->account($acme)->add($month)->create();
    Meteric::recordUsage($sub->items->first(), 'storage', 200, Story::at('2026-04-05'), 'before');

    [$item, $preview] = tsSwitch($sub->items->first(), $year, '2026-04-11');
    Meteric::recordUsage($item, 'storage', 300, Story::at('2026-06-01'), 'after');
    tsRun('2027-04-11');

    // 200 GB at 0.02 before the switch, 300 GB after it on the year.
    expect(tsInvoices($acme))->toBe([
        ['2026-04-11', [['Server S', 'prorated', 1000], ['Server S', 'usage', 400]], 1400, 266, 1666],
        ['2027-04-11', [['Server S', 'recurring', 30000], ['Server S', 'usage', 600]], 30600, 5814, 36414],
    ]);
    tsLedger($acme, $item, 1000 + 400 + 30000 + 600, '2026-04-01', '2027-04-11');
    expect(tsPreview($preview))->toBe([[1400, 266, 1666], ['2027-04-11', 30000, 5700, 35700]])
        ->and($preview->usageLines)->toBe([['dimension' => 'storage', 'used' => 200.0, 'unit' => 'GB', 'amount_minor' => 400]]);
});

// March runs whole and is billed Apr 1, the switch on Apr 11 bills Apr 1 to 10, and the
// year bills on 2027-04-11. Each period a discount reduces spends one of its terms.
it('carries a running discount through a postpaid term switch', function (DiscountSpec $spec, array $march, array $april, array $year, int $net) {
    [$acme, $month, $yearly] = tsPostpaid('2026-03-01');
    $sub = Meteric::subscribe()->account($acme)->add($month)->create();
    Meteric::applyDiscount($sub->items->first(), $spec);

    tsRun('2026-04-01');
    [$item, $preview] = tsSwitch($sub->fresh()->items->first(), $yearly, '2026-04-11');
    tsRun('2027-04-11');

    expect(tsInvoices($acme))->toBe([['2026-04-01', ...$march], ['2026-04-11', ...$april], ['2027-04-11', ...$year]]);
    tsLedger($acme, $item, $net, '2026-03-01', '2027-04-11');
    expect(tsPreview($preview))->toBe([array_slice($april, 1), ['2027-04-11', ...array_slice($year, 1)]]);
})->with([
    // 20% off every period: 24.00, 8.00, 240.00.
    'percent, running' => [DiscountSpec::percent('20', 'TWENTY'),
        [[['Server S', 'recurring', 3000], ['Server S', 'discount', -600]], 2400, 456, 2856],
        [[['Server S', 'prorated', 1000], ['Server S', 'discount', -200]], 800, 152, 952],
        [[['Server S', 'recurring', 30000], ['Server S', 'discount', -6000]], 24000, 4560, 28560],
        2400 + 800 + 24000],
    // March spends the only term.
    'percent, one term' => [DiscountSpec::percent('20', 'TWENTY', terms: 1),
        [[['Server S', 'recurring', 3000], ['Server S', 'discount', -600]], 2400, 456, 2856],
        [[['Server S', 'prorated', 1000]], 1000, 190, 1190],
        [[['Server S', 'recurring', 30000]], 30000, 5700, 35700],
        2400 + 1000 + 30000],
    'fixed, one term' => [DiscountSpec::fixed(500, 'EUR', 'FIVE', terms: 1),
        [[['Server S', 'recurring', 3000], ['Server S', 'discount', -500]], 2500, 475, 2975],
        [[['Server S', 'prorated', 1000]], 1000, 190, 1190],
        [[['Server S', 'recurring', 30000]], 30000, 5700, 35700],
        2500 + 1000 + 30000],
    // 5.00 off a month: April ran 10 of its 30 days, so it takes 10/30 of 5.00, 1.67.
    'fixed, three terms' => [DiscountSpec::fixed(500, 'EUR', 'FIVE', terms: 3),
        [[['Server S', 'recurring', 3000], ['Server S', 'discount', -500]], 2500, 475, 2975],
        [[['Server S', 'prorated', 1000], ['Server S', 'discount', -167]], 833, 158, 991],
        [[['Server S', 'recurring', 30000], ['Server S', 'discount', -500]], 29500, 5605, 35105],
        2500 + 833 + 29500],
]);

it('bills an addon with the postpaid period on either side of a term switch', function () {
    [$acme, $month, $year] = tsPostpaid('2026-04-01');
    $sub = Meteric::subscribe()->account($acme)->add($month)->create();
    $ipv4 = Story::plan('Extra IPv4', 300, mode: BillingMode::InArrears, product: Story::product('Extra IPv4', attributes: ['type' => 'addon']));
    Meteric::addAddon($sub->items->first(), $ipv4);

    [$item, $preview] = tsSwitch($sub->items->first(), $year, '2026-04-11');
    tsRun('2027-04-11');

    // 3.00 a month: a third of it to Apr 11, then twelve months on the year.
    expect(tsInvoices($acme))->toBe([
        ['2026-04-11', [['Server S', 'prorated', 1000], ['Server S', 'addon', 100]], 1100, 209, 1309],
        ['2027-04-11', [['Server S', 'recurring', 30000], ['Server S', 'addon', 3600]], 33600, 6384, 39984],
    ]);
    tsLedger($acme, $item, 1000 + 100 + 30000 + 3600, '2026-04-01', '2027-04-11');
    expect(tsPreview($preview))->toBe([[1100, 209, 1309], ['2027-04-11', 33600, 6384, 39984]]);
});

it('switches postpaid Server S exactly at the renewal boundary', function () {
    [$acme, $month, $year] = tsPostpaid('2026-04-01');
    $sub = Meteric::subscribe()->account($acme)->add($month)->create();

    tsRun('2026-05-01');
    [$item, $preview] = tsSwitch($sub->fresh()->items->first(), $year, '2026-05-01');
    tsRun('2027-05-01');

    // April bills whole at the boundary, the switch adds nothing, and the year bills at its end.
    expect(tsInvoices($acme))->toBe([
        ['2026-05-01', [['Server S', 'recurring', 3000]], 3000, 570, 3570],
        ['2027-05-01', [['Server S', 'recurring', 30000]], 30000, 5700, 35700],
    ]);
    tsLedger($acme, $item, 3000 + 30000, '2026-04-01', '2027-05-01');
    expect(tsPreview($preview))->toBe([[0, 0, 0], ['2027-05-01', 30000, 5700, 35700]])
        ->and($preview->closing)->toBeNull();
});

it('bills the day the yearly term ran when it is cancelled the day after the switch', function () {
    [$acme, $month, $year] = tsPostpaid('2026-04-01', yearly: 36500);
    $sub = Meteric::subscribe()->account($acme)->add($month)->create();

    [$item, $preview] = tsSwitch($sub->items->first(), $year, '2026-04-11');
    Story::at('2026-04-12');
    Meteric::cancel($sub->fresh(), 'now');
    Meteric::invoiceAllPending($acme);

    // One day of the year at 365.00: 1.00.
    expect(tsInvoices($acme))->toBe([
        ['2026-04-11', [['Server S', 'prorated', 1000]], 1000, 190, 1190],
        ['2026-04-12', [['Server S', 'prorated', 100]], 100, 19, 119],
    ]);
    tsLedger($acme, $item, 1000 + 100, '2026-04-01', '2026-04-12');
    expect(tsPreview($preview))->toBe([[1000, 190, 1190], ['2027-04-11', 36500, 6935, 43435]]);
});

it('splits the new year at a plan change after a postpaid term switch', function () {
    [$acme, $month, $year] = tsPostpaid('2026-04-01', yearly: 36500);
    $serverL = Story::plan('Server L', 73000, 'year', mode: BillingMode::InArrears);
    $sub = Meteric::subscribe()->account($acme)->add($month)->create();

    [$item, $preview] = tsSwitch($sub->items->first(), $year, '2026-04-11');
    $item = Meteric::changePlan($item, $serverL, at: Story::at('2026-10-11'));
    Meteric::invoiceAllPending($acme);
    tsRun('2027-04-11');

    // 183 days at Server S 1.00 a day, then 182 days at Server L 2.00 a day.
    expect(tsInvoices($acme))->toBe([
        ['2026-04-11', [['Server S', 'prorated', 1000]], 1000, 190, 1190],
        ['2026-10-11', [['Server S', 'prorated', 18300]], 18300, 3477, 21777],
        ['2027-04-11', [['Server L', 'prorated', 36400]], 36400, 6916, 43316],
    ]);
    tsLedger($acme, $item, 1000 + 18300 + 36400, '2026-04-01', '2027-04-11');
    expect(tsPreview($preview))->toBe([[1000, 190, 1190], ['2027-04-11', 36500, 6935, 43435]]);
});

it('settles a lagging renewal before a postpaid term switch', function () {
    [$acme, $month, $year] = tsPostpaid('2026-03-01');
    tsStorage($month);
    $sub = Meteric::subscribe()->account($acme)->add($month)->create();
    Meteric::recordUsage($sub->items->first(), 'storage', 100, Story::at('2026-03-20'), 'march');
    Meteric::recordUsage($sub->items->first(), 'storage', 200, Story::at('2026-04-05'), 'april');

    // No billing run since March: the switch renews first.
    [$item, $preview] = tsSwitch($sub->items->first(), $year, '2026-04-11');
    tsRun('2027-04-11');

    expect(tsInvoices($acme))->toBe([
        ['2026-04-11', [
            ['Server S', 'recurring', 3000], ['Server S', 'usage', 200],
            ['Server S', 'usage', 400], ['Server S', 'prorated', 1000],
        ], 4600, 874, 5474],
        ['2027-04-11', [['Server S', 'recurring', 30000]], 30000, 5700, 35700],
    ]);
    tsLedger($acme, $item, 3000 + 200 + 1000 + 400 + 30000, '2026-03-01', '2027-04-11');
    expect(tsPreview($preview))->toBe([[4600, 874, 5474], ['2027-04-11', 30000, 5700, 35700]]);
});

it('puts a postpaid term switch on the collective invoice', function () {
    [$acme, $month, $year] = tsPostpaid('2026-04-01');
    Meteric::setInvoiceSchedule($acme, InvoiceSchedule::Collective, 1);
    $sub = Meteric::subscribe()->account($acme)->add($month)->create();

    [$item, $preview] = tsSwitch($sub->items->first(), $year, '2026-04-11');
    expect(Invoice::count())->toBe(0);
    tsRun('2026-05-01 06:00');
    tsRun('2027-04-01 06:00');
    tsRun('2027-04-11');
    tsRun('2027-05-01 06:00');

    expect(tsInvoices($acme))->toBe([
        ['2026-05-01', [['Server S', 'prorated', 1000]], 1000, 190, 1190],
        ['2027-05-01', [['Server S', 'recurring', 30000]], 30000, 5700, 35700],
    ]);
    tsLedger($acme, $item, 1000 + 30000, '2026-04-01', '2027-04-11');
    expect(tsPreview($preview))->toBe([[1000, 190, 1190], ['2027-04-11', 30000, 5700, 35700]]);
});

// The same postpaid story with the discounts ended at the switch: April 1 to 10 keeps its
// share, the year bills whole. With three terms the year would otherwise spend the third.
it('ends a running discount at a postpaid term switch', function (DiscountSpec $spec, array $march, array $april, int $net) {
    [$acme, $month, $yearly] = tsPostpaid('2026-03-01');
    $sub = Meteric::subscribe()->account($acme)->add($month)->create();
    $discount = Meteric::applyDiscount($sub->items->first(), $spec);

    tsRun('2026-04-01');
    [$item, $preview] = tsSwitch($sub->fresh()->items->first(), $yearly, '2026-04-11', DiscountsOnSwitch::End);
    tsRun('2027-04-11');

    $year = [[['Server S', 'recurring', 30000]], 30000, 5700, 35700];
    expect(tsInvoices($acme))->toBe([['2026-04-01', ...$march], ['2026-04-11', ...$april], ['2027-04-11', ...$year]])
        ->and($discount->fresh()->state)->toBe(DiscountState::Canceled);
    tsLedger($acme, $item, $net, '2026-03-01', '2027-04-11');
    expect(tsPreview($preview))->toBe([array_slice($april, 1), ['2027-04-11', 30000, 5700, 35700]]);
})->with([
    // 20% off March 30.00 and April 1 to 10 10.00.
    'percent, three terms' => [DiscountSpec::percent('20', 'TWENTY', terms: 3),
        [[['Server S', 'recurring', 3000], ['Server S', 'discount', -600]], 2400, 456, 2856],
        [[['Server S', 'prorated', 1000], ['Server S', 'discount', -200]], 800, 152, 952],
        2400 + 800 + 30000],
    // 5.00 off March, 10/30 of it off April 1 to 10: 1.67.
    'fixed, three terms' => [DiscountSpec::fixed(500, 'EUR', 'FIVE', terms: 3),
        [[['Server S', 'recurring', 3000], ['Server S', 'discount', -500]], 2500, 475, 2975],
        [[['Server S', 'prorated', 1000], ['Server S', 'discount', -167]], 833, 158, 991],
        2500 + 833 + 30000],
]);

// Prepaid Server S, 30.00 a month or 300.00 a year, signed up Mar 1. The discount starts
// with April, billed Apr 1; the switch on Apr 11 forfeits the rest of April and bills
// the year from Apr 11 without the discount, and so does its renewal.
it('ends a running discount at a prepaid term switch', function (DiscountSpec $spec, array $april, int $net) {
    Story::at('2026-03-01');
    $acme = Story::acme('DE');
    $month = Story::plan('Server S', 3000);
    $yearly = Story::plan('Server S', 30000, 'year', product: $month->product);
    $sub = Meteric::subscribe()->account($acme)->add($month)->create();
    Meteric::invoicePending($acme);
    $discount = Meteric::applyDiscount($sub->items->first(), $spec);

    tsRun('2026-04-01');
    [$item, $preview] = tsSwitch($sub->fresh()->items->first(), $yearly, '2026-04-11', DiscountsOnSwitch::End);
    tsRun('2027-04-11');

    $year = [[['Server S', 'recurring', 30000]], 30000, 5700, 35700];
    expect(tsInvoices($acme))->toBe([
        ['2026-03-01', [['Server S', 'recurring', 3000]], 3000, 570, 3570],
        ['2026-04-01', ...$april],
        ['2026-04-11', ...$year],
        ['2027-04-11', ...$year],
    ])->and($discount->fresh()->state)->toBe(DiscountState::Canceled);

    // The rest of April was forfeited, so its charge still covers to May 1; the
    // reservations, cut at the switch, are what run end to end.
    $cursor = '2026-03-01';
    foreach (BillingPeriod::query()->where('item_id', $item->id)->whereNull('dimension_id')->get()->sortBy(fn ($b) => $b->covers->start->getTimestamp()) as $reserved) {
        expect($reserved->covers->start->toDateString())->toBe($cursor);
        $cursor = $reserved->covers->end->toDateString();
    }
    expect($cursor)->toBe('2028-04-11')
        ->and((int) Invoice::query()->where('account_id', $acme->id)->sum('subtotal_minor'))->toBe($net)
        ->and(Charge::query()->where('account_id', $acme->id)->where('state', ChargeState::Pending->value)->count())->toBe(0)
        ->and(CreditNote::count())->toBe(0);
    expect(tsPreview($preview))->toBe([[30000, 5700, 35700], ['2026-04-11', 30000, 5700, 35700]]);
})->with([
    'percent, three terms' => [DiscountSpec::percent('20', 'TWENTY', terms: 3),
        [[['Server S', 'recurring', 3000], ['Server S', 'discount', -600]], 2400, 456, 2856],
        3000 + 2400 + 30000 + 30000],
    'fixed, three terms' => [DiscountSpec::fixed(500, 'EUR', 'FIVE', terms: 3),
        [[['Server S', 'recurring', 3000], ['Server S', 'discount', -500]], 2500, 475, 2975],
        3000 + 2500 + 30000 + 30000],
]);

// April was billed at 24.00 after 20% off. Refunded on Apr 11, the 20 of 30 days left
// return 16.00, the discount's share of them included; Apr 1 to 10 keeps its 2.00 off.
it('refunds the discounted rest of the month at a prepaid term switch that ends the discount', function () {
    Story::at('2026-03-01');
    $acme = Story::acme();
    $month = Story::plan('Server S', 3000);
    $yearly = Story::plan('Server S', 30000, 'year', product: $month->product);
    $sub = Meteric::subscribe()->account($acme)->add($month)->create();
    Meteric::applyDiscount($sub->items->first(), DiscountSpec::percent('20', 'TWENTY', terms: 3));
    Meteric::renew($sub->fresh(), Story::at('2026-04-01'));
    Meteric::invoiceAllPending($acme);

    $at = Story::at('2026-04-11');
    $preview = Meteric::previewTermSwitch($sub->fresh()->items->first(), $yearly, $at, DiscountsOnSwitch::End);
    $item = Meteric::switchTerm($sub->fresh()->items->first(), $yearly, $at, DowngradePolicy::Refund, DiscountsOnSwitch::End);

    expect($preview->unused->getMinorAmount()->toInt())->toBe(1600)
        ->and($preview->recurring->getMinorAmount()->toInt())->toBe(30000)
        ->and((int) CreditNote::sum('amount_minor'))->toBe(1600)
        ->and(Story::lines(Meteric::invoicePending($acme)))->toBe([['Server S', 'recurring', 30000]])
        ->and($item->current_period->end->toDateString())->toBe('2027-04-11');
});

// A term switch deferred to the renewal ends the discounts when it lands: April keeps
// 20% off, the year from May 1 is billed whole.
it('ends a running discount when a deferred term switch lands', function (?DiscountsOnSwitch $discounts, array $year) {
    Story::at('2026-04-01');
    $acme = Story::acme();
    $month = Story::plan('Server S', 3000);
    $yearly = Story::plan('Server S', 30000, 'year', product: $month->product);
    $sub = Meteric::subscribe()->account($acme)->add($month)->create();
    Meteric::invoicePending($acme);
    Meteric::applyDiscount($sub->items->first(), DiscountSpec::percent('20', 'TWENTY', terms: 3));

    Meteric::changePlan($sub->items->first(), $yearly, upgrade: UpgradePolicy::Defer, at: Story::at('2026-04-10'), discounts: $discounts);
    Meteric::renew($sub->fresh(), Story::at('2026-05-01'));

    expect(Story::lines(Meteric::invoicePending($acme)))->toBe($year);
})->with([
    'ended' => [DiscountsOnSwitch::End, [['Server S', 'recurring', 30000]]],
    'kept' => [null, [['Server S', 'recurring', 30000], ['Server S', 'discount', -6000]]],
]);
