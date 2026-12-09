<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Meteric\Enums\BillingMode;
use Meteric\Enums\DowngradePolicy;
use Meteric\Enums\PricingModel;
use Meteric\Exceptions\TermNotSwitchable;
use Meteric\Facades\Meteric;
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
        ->and($sub->fresh()->current_period->end->toDateString())->toBe($openingEnd);

    Meteric::renew($sub->fresh(), Story::at($openingEnd));
    expect(Story::lines(Meteric::invoicePending($acme)))->toBe([['Server S', 'recurring', $to[0]]]);
})->with([
    // 15 of 30 days unused: 5.00 back against a 100.00 year.
    'monthly to yearly, credited' => [[1000, 'month'], [10000, 'year'], '2026-04-01', '2026-04-16', null, 500, '2027-04-16',
        [['Server S', 'recurring', 10000], ['Server S', 'credit', -500]]],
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
        'after the period' => [Story::plan('Server S', 10000, 'year', product: $monthly->product), Story::at('2026-05-05')],
    };

    expect(fn () => Meteric::previewTermSwitch($item, $price, $at))->toThrow(TermNotSwitchable::class)
        ->and(fn () => Meteric::switchTerm($item, $price, $at))->toThrow(TermNotSwitchable::class)
        ->and($item->fresh()->price_id)->toBe($monthly->id)
        ->and(Meteric::invoicePending($acme)->total_minor)->toBe(1000);
})->with(['one-off', 'after the period']);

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
    $item = Meteric::switchTerm($sub->items->first(), $yearly, downgrade: DowngradePolicy::Credit);
    $switched = Meteric::invoicePending($acme);

    Story::at('2027-04-16');
    Meteric::renew($sub->fresh());
    $year = Meteric::invoicePending($acme);

    expect(array_map(fn ($l) => [$l[1], $l[2]], Story::lines($switched)))->toBe([['prorated', 1000 * 15 / 30]])
        ->and($item->current_period->end->toDateString())->toBe('2027-04-16')
        ->and(Story::lines($year))->toBe([['Server S', 'recurring', 10000]]);
});
