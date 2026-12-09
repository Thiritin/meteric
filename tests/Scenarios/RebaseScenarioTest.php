<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Meteric\Enums\BillingMode;
use Meteric\Enums\DowngradePolicy;
use Meteric\Enums\LineKind;
use Meteric\Exceptions\PeriodNotRebasable;
use Meteric\Facades\Meteric;
use Meteric\Models\CreditNote;
use Meteric\Tests\Scenarios\Story;

uses(RefreshDatabase::class);

// Server S at 30.00 a month. Each span is 15 days of a 30-day cycle: 15.00.
it('moves the paid-until date of Server S', function (
    string $start, string $at, string $newEnd, bool $prorate, ?DowngradePolicy $policy, ?LineKind $kind, array $lines,
) {
    Story::at($start);
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 3000))->create();
    $item = $sub->items->first();
    expect(Meteric::invoicePending($acme)->total_minor)->toBe(3000);

    $at = Story::at($at);
    $end = CarbonImmutable::parse($newEnd, 'UTC');
    $preview = Meteric::previewRebase($item, $end, $at);

    expect($preview->kind)->toBe($kind)
        ->and($preview->amount->getMinorAmount()->toInt())->toBe(1500)
        ->and($preview->period->start->toDateString())->toBe($start)
        ->and($preview->period->end->equalTo($end))->toBeTrue();

    $item = Meteric::rebasePeriod($item, $end, $prorate, $at, $policy);

    expect($item->current_period->end->equalTo($end))->toBeTrue()
        ->and($sub->fresh()->current_period->end->equalTo($end))->toBeTrue();

    Meteric::renew($sub->fresh(), Story::at($newEnd));
    $invoice = Meteric::invoicePending($acme);
    $total = array_sum(array_column($lines, 2));

    expect(Story::lines($invoice))->toBe($lines)
        ->and([$invoice->subtotal_minor, $invoice->tax_minor, $invoice->total_minor])->toBe([$total, 0, $total])
        ->and($item->fresh()->current_period->start->equalTo($end))->toBeTrue()
        ->and($item->fresh()->current_period->end->toDateString())->toBe('2026-05-16')
        // Shortened by half of April under Refund, 15.00 comes back by note against April.
        ->and((int) CreditNote::sum('amount_minor'))->toBe($prorate && $policy === DowngradePolicy::Refund ? 1500 : 0);
})->with([
    'extend, prorated' => ['2026-03-01', '2026-03-20', '2026-04-16', true, null, LineKind::Prorated, [['Server S', 'prorated', 1500], ['Server S', 'recurring', 3000]]],
    'extend, free' => ['2026-03-01', '2026-03-20', '2026-04-16', false, null, LineKind::Prorated, [['Server S', 'recurring', 3000]]],
    'shorten, refunded' => ['2026-04-01', '2026-04-10', '2026-04-16', true, DowngradePolicy::Refund, null, [['Server S', 'recurring', 3000]]],
    'shorten, forfeited' => ['2026-04-01', '2026-04-10', '2026-04-16', true, DowngradePolicy::Discard, null, [['Server S', 'recurring', 3000]]],
    'shorten, unprorated' => ['2026-04-01', '2026-04-10', '2026-04-16', false, null, null, [['Server S', 'recurring', 3000]]],
]);

it('refuses a rebase Server S cannot take', function (string $case) {
    Story::at('2026-04-01');
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 3000))->create();
    $item = $sub->items->first();
    $end = CarbonImmutable::parse('2026-04-01', 'UTC');

    if ($case === 'canceled') {
        Meteric::cancel($sub, 'now');
        $item = $item->fresh();
        $end = CarbonImmutable::parse('2026-05-16', 'UTC');
    }

    expect(fn () => Meteric::previewRebase($item, $end))->toThrow(PeriodNotRebasable::class)
        ->and(fn () => Meteric::rebasePeriod($item, $end, true))->toThrow(PeriodNotRebasable::class)
        ->and($item->fresh()->current_period->end->toDateString())->toBe('2026-05-01');
})->with(['end on the period start', 'canceled']);

it('moves the end of a postpaid Server S and bills what it ran when it ends', function () {
    Story::at('2026-04-01');
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 1000, mode: BillingMode::InArrears))->create();

    Story::at('2026-04-10');
    $preview = Meteric::previewRebase($sub->items->first(), CarbonImmutable::parse('2026-05-16'));
    Meteric::rebasePeriod($sub->items->first(), CarbonImmutable::parse('2026-05-16'), prorate: true);
    $atRebase = Meteric::invoicePending($acme);

    Story::at('2026-05-16');
    Meteric::renew($sub->fresh());
    $ran = Meteric::invoicePending($acme);

    // One whole month back from May 16, then 15 of the 31 days from Mar 16 to Apr 16: 484.
    expect($preview->kind)->toBeNull()
        ->and($atRebase)->toBeNull()
        ->and(array_map(fn ($l) => [$l[1], $l[2]], Story::lines($ran)))->toBe([['prorated', 1000 + 484]])
        ->and($sub->fresh()->current_period->end->toDateString())->toBe('2026-06-16');
});

// April was billed 30.00 whole. Cut to Apr 16 with the rest forfeited, then put back to
// May 1: the days Apr 16 to May 1 are already billed, so the extension bills nothing.
it('bills nothing to extend Server S back over days it already paid for', function () {
    Story::at('2026-04-01');
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 3000))->create();
    expect(Meteric::invoicePending($acme)->total_minor)->toBe(3000);

    $at = Story::at('2026-04-10');
    $item = Meteric::rebasePeriod($sub->items->first(), CarbonImmutable::parse('2026-04-16Z'), true, $at, DowngradePolicy::Discard);
    $preview = Meteric::previewRebase($item, CarbonImmutable::parse('2026-05-01Z'), $at);
    $item = Meteric::rebasePeriod($item, CarbonImmutable::parse('2026-05-01Z'), true, $at, DowngradePolicy::Discard);

    expect($preview->kind)->toBeNull()
        ->and($preview->amount->getMinorAmount()->toInt())->toBe(0)
        ->and(Meteric::invoicePending($acme))->toBeNull()
        ->and($item->current_period->end->toDateString())->toBe('2026-05-01');

    Meteric::renew($sub->fresh(), Story::at('2026-05-01'));
    expect(Story::lines(Meteric::invoicePending($acme)))->toBe([['Server S', 'recurring', 3000]]);
});
