<?php

declare(strict_types=1);

use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Meteric\Enums\BillingMode;
use Meteric\Enums\DowngradePolicy;
use Meteric\Enums\PricingModel;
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
