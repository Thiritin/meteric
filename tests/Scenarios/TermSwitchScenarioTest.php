<?php

declare(strict_types=1);

use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Meteric\Enums\BillingMode;
use Meteric\Enums\DowngradePolicy;
use Meteric\Enums\PricingModel;
use Meteric\Enums\UpgradePolicy;
use Meteric\Exceptions\TermNotSwitchable;
use Meteric\Facades\Meteric;
use Meteric\Models\CreditNote;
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
        ->and($preview->total()->getMinorAmount()->toInt())->toBe($to[0] - $unused);

    $item = Meteric::switchTerm($item, $target, $at, $policy);
    $invoice = Meteric::invoicePending($acme);
    $total = array_sum(array_column($lines, 2));

    expect(Story::lines($invoice))->toBe($lines)
        ->and([$invoice->subtotal_minor, $invoice->tax_minor, $invoice->total_minor])->toBe([$total, 0, $total])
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
