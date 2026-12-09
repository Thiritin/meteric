<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Meteric\Enums\BillingMode;
use Meteric\Enums\DowngradePolicy;
use Meteric\Enums\PricingModel;
use Meteric\Enums\UpgradePolicy;
use Meteric\Events\InvoiceIssued;
use Meteric\Events\SubscriptionRenewed;
use Meteric\Facades\Meteric;
use Meteric\Models\CreditNote;
use Meteric\Models\MeterDimension;
use Meteric\Models\Price;
use Meteric\Support\Period;
use Meteric\Tests\Scenarios\Story;

uses(RefreshDatabase::class);

/** A postpaid server billed per hour at $rate euros, in arrears. */
function upgradeHourly(string $name, string $rate): Price
{
    $price = Story::plan($name, 0, mode: BillingMode::InArrears, attributes: ['pricing_model' => PricingModel::Hourly]);
    MeterDimension::create([
        'product_id' => $price->product_id, 'key' => 'hours', 'unit' => 'h', 'aggregation' => 'sum',
        'rate' => $rate, 'currency' => 'EUR', 'included_qty' => 0,
    ]);

    return $price;
}

it('upgrades a prepaid Server S to Server M mid-period', function (
    UpgradePolicy $policy, string $interval, int $s, int $m, string $start, string $switch, string $renewal, array $midLines,
) {
    Event::fake([InvoiceIssued::class, SubscriptionRenewed::class]);
    Story::at($start);
    $acme = Story::acme();
    $serverS = Story::plan('Server S', $s, $interval);
    $serverM = Story::plan('Server M', $m, $interval);
    $sub = Meteric::subscribe()->account($acme)->add($serverS)->create();
    $item = $sub->items->first();
    $periodEnd = $item->current_period->end;
    expect(Meteric::invoicePending($acme)->total_minor)->toBe($s);

    $item = Meteric::changePlan($item, $serverM, upgrade: $policy, at: Story::at($switch));
    $mid = Meteric::invoicePending($acme);

    expect($mid === null ? [] : Story::lines($mid))->toBe($midLines)
        ->and($item->current_period->end->equalTo($periodEnd))->toBeTrue();

    if ($policy === UpgradePolicy::Defer) {
        expect($item->price_id)->toBe($serverS->id)
            ->and($item->pending_change['price_id'])->toBe($serverM->id)
            ->and($item->pending_change['apply_at'])->toBe($periodEnd->toIso8601String());
    } else {
        expect($item->price_id)->toBe($serverM->id)
            ->and($item->product_id)->toBe($serverM->product_id)
            ->and($item->hasPendingChange())->toBeFalse();
    }

    Meteric::renew($sub->fresh(), Story::at($renewal));
    $next = Meteric::invoicePending($acme);

    expect(Story::lines($next))->toBe([['Server M', 'recurring', $m]])
        ->and([$next->subtotal_minor, $next->tax_minor, $next->total_minor])->toBe([$m, 0, $m])
        ->and($item->fresh()->hasPendingChange())->toBeFalse();
    Event::assertDispatched(SubscriptionRenewed::class);
    Event::assertDispatchedTimes(InvoiceIssued::class, $mid === null ? 2 : 3);
})->with([
    // 15 of 30 days left: half the 10.00 difference.
    'prorate prepaid monthly' => [UpgradePolicy::Prorate, 'month', 1000, 2000, '2026-04-01', '2026-04-16', '2026-05-01', [['Server S', 'prorated', 500]]],
    // 183 of 365 days left of a 73.00 difference: 0.20 a day.
    'prorate prepaid yearly' => [UpgradePolicy::Prorate, 'year', 7300, 14600, '2026-01-01', '2026-07-02', '2027-01-01', [['Server S', 'prorated', 3660]]],
    'defer prepaid monthly' => [UpgradePolicy::Defer, 'month', 1000, 2000, '2026-04-01', '2026-04-16', '2026-05-01', []],
    'defer prepaid yearly' => [UpgradePolicy::Defer, 'year', 7300, 14600, '2026-01-01', '2026-07-02', '2027-01-01', []],
    'discard prepaid monthly' => [UpgradePolicy::Discard, 'month', 1000, 2000, '2026-04-01', '2026-04-16', '2026-05-01', []],
    'discard prepaid yearly' => [UpgradePolicy::Discard, 'year', 7300, 14600, '2026-01-01', '2026-07-02', '2027-01-01', []],
]);

it('renews on Server S when the deferred upgrade is canceled', function () {
    Story::at('2026-04-01');
    $acme = Story::acme();
    $serverS = Story::plan('Server S', 1000);
    $serverM = Story::plan('Server M', 2000);
    $sub = Meteric::subscribe()->account($acme)->add($serverS)->create();
    Meteric::invoicePending($acme);

    $item = Meteric::changePlan($sub->items->first(), $serverM, upgrade: UpgradePolicy::Defer, at: Story::at('2026-04-16'));
    expect($item->hasPendingChange())->toBeTrue();

    Meteric::cancelPendingChange($item);
    Meteric::renew($sub->fresh(), Story::at('2026-05-01'));
    $next = Meteric::invoicePending($acme);

    expect(Story::lines($next))->toBe([['Server S', 'recurring', 1000]])
        ->and($item->fresh()->price_id)->toBe($serverS->id);
});

it('lists the unused half of Server S before the upgrade', function () {
    Story::at('2026-04-01');
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 1000))->create();
    $invoice = Meteric::invoicePending($acme);

    $unused = Meteric::unusedCharges($sub->items->first(), Story::at('2026-04-16'));

    expect($unused)->toHaveCount(1)
        ->and($unused[0]->invoiceId)->toBe($invoice->id)
        ->and($unused[0]->originType)->toBe('subscription_item')
        ->and($unused[0]->unusedMinor)->toBe(500);
});

it('moves a postpaid hourly Server S to Server M at once, whatever the policy', function (UpgradePolicy $policy) {
    Story::at('2026-04-01');
    $acme = Story::acme();
    $serverS = upgradeHourly('Server S', '0.020000');
    $serverM = upgradeHourly('Server M', '0.040000');
    $sub = Meteric::subscribe()->account($acme)->add($serverS)->create();
    $item = $sub->items->first();

    Meteric::recordUsage($item, 'hours', 360, Story::at('2026-04-15'), key: 'before');
    $item = Meteric::changePlan($item, $serverM, upgrade: $policy, at: Story::at('2026-04-16'));
    expect($item->price_id)->toBe($serverM->id)
        ->and($item->hasPendingChange())->toBeFalse();

    Meteric::recordUsage($item, 'hours', 360, Story::at('2026-04-30'), key: 'after');
    $april = new Period(CarbonImmutable::parse('2026-04-01Z'), Story::at('2026-05-01'));
    Meteric::rollupUsage($item, $april);
    $invoice = Meteric::invoicePending($acme);

    // 360 h at 0.02, then 360 h at 0.04.
    expect(array_map(fn ($l) => [$l[1], $l[2]], Story::lines($invoice)))->toBe([['usage', 720], ['usage', 1440]])
        ->and($invoice->total_minor)->toBe(2160);
})->with([
    'prorate postpaid' => [UpgradePolicy::Prorate],
    'defer postpaid' => [UpgradePolicy::Defer],
    'discard postpaid' => [UpgradePolicy::Discard],
]);

it('titles the hours run before a postpaid upgrade with Server S', function () {
    Story::at('2026-04-01');
    $acme = Story::acme();
    $serverS = upgradeHourly('Server S', '0.020000');
    $serverM = upgradeHourly('Server M', '0.040000');
    $sub = Meteric::subscribe()->account($acme)->add($serverS)->create();
    $item = $sub->items->first();
    $item->forceFill(['label' => 'vps01'])->save();

    Meteric::recordUsage($item, 'hours', 360, Story::at('2026-04-15'), key: 'before');
    $item = Meteric::changePlan($item, $serverM, upgrade: UpgradePolicy::Prorate, at: Story::at('2026-04-16'));
    Meteric::recordUsage($item, 'hours', 360, Story::at('2026-04-30'), key: 'after');
    Meteric::rollupUsage($item, new Period(CarbonImmutable::parse('2026-04-01Z'), Story::at('2026-05-01')));

    // 360 h x 0.02 = 7.20 under Server S, 360 h x 0.04 = 14.40 under Server M.
    expect(Story::lines(Meteric::invoicePending($acme)))->toBe([
        ['Server S - vps01', 'usage', 720],
        ['Server M - vps01', 'usage', 1440],
    ]);
});

it('changes a postpaid Server S plan mid-period, billing each price for the half it ran', function (int $from, int $to) {
    // April has 30 days; the change on Apr 16 splits it 15 and 15.
    Story::at('2026-04-01');
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)->add(Story::plan('Server S', $from, mode: BillingMode::InArrears))->create();
    $signup = Meteric::invoicePending($acme);

    Story::at('2026-04-16');
    Meteric::changePlan($sub->items->first(), Story::plan('Server M', $to, mode: BillingMode::InArrears));

    Story::at('2026-05-01');
    Meteric::renew($sub->fresh());
    $may = Meteric::invoicePending($acme);
    Story::at('2026-06-01');
    Meteric::renew($sub->fresh());
    $june = Meteric::invoicePending($acme);

    expect($signup)->toBeNull()
        ->and(array_map(fn ($l) => [$l[1], $l[2]], Story::lines($may)))->toEqualCanonicalizing([['prorated', $from * 15 / 30], ['prorated', $to * 15 / 30]])
        ->and($may->total_minor)->toBe(($from + $to) / 2)
        ->and(Story::lines($june))->toBe([['Server M', 'recurring', $to]]);
})->with([
    'upgrade' => [1000, 2000],
    'downgrade' => [2000, 1000],
]);

// Server M 20.00 deferred down to Server S, then upgraded to Server L 30.00 on Apr 16:
// the upgrade bills half of 10.00 and replaces the queued downgrade, so May renews on L.
it('drops a queued downgrade when Server M is upgraded at once', function () {
    Story::at('2026-04-01');
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)->add(Story::plan('Server M', 2000))->create();
    Meteric::invoicePending($acme);

    $item = Meteric::changePlan($sub->items->first(), Story::plan('Server S', 1000), DowngradePolicy::Defer, at: Story::at('2026-04-10'));
    expect($item->hasPendingChange())->toBeTrue();

    $item = Meteric::changePlan($item, Story::plan('Server L', 3000), upgrade: UpgradePolicy::Prorate, at: Story::at('2026-04-16'));
    $upgrade = Meteric::invoicePending($acme);
    Meteric::renew($sub->fresh(), Story::at('2026-05-01'));

    expect($item->hasPendingChange())->toBeFalse()
        ->and(Story::lines($upgrade))->toBe([['Server M', 'prorated', 500]])
        ->and(Story::lines(Meteric::invoicePending($acme)))->toBe([['Server L', 'recurring', 3000]]);
});

it('refuses a plan change onto another billing cycle', function (string $from, string $to) {
    Story::at('2026-01-01');
    $acme = Story::acme();
    $plans = ['month' => Story::plan('Server M', 2000), 'year' => Story::plan('Server M', 20000, 'year')];
    $sub = Meteric::subscribe()->account($acme)->add($plans[$from])->create();
    Meteric::invoicePending($acme);

    expect(fn () => Meteric::changePlan($sub->items->first(), $plans[$to], DowngradePolicy::Refund, at: Story::at('2026-01-16')))
        ->toThrow(InvalidArgumentException::class, 'switchTerm')
        ->and($sub->items->first()->fresh()->price_id)->toBe($plans[$from]->id)
        ->and(Meteric::invoicePending($acme))->toBeNull()
        ->and(CreditNote::count())->toBe(0);
})->with([
    'monthly to yearly' => ['month', 'year'],
    'yearly to monthly' => ['year', 'month'],
]);

// Nothing renewed Server M on May 1. An upgrade to Server L on May 11 first bills May at
// 20.00, then 10.00 for the 21 of 31 days left: 6.77.
it('renews a lagging Server M before prorating an upgrade from its own date', function () {
    Story::at('2026-04-01');
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)->add(Story::plan('Server M', 2000))->create();
    Meteric::invoicePending($acme);

    $item = Meteric::changePlan($sub->items->first(), Story::plan('Server L', 3000), at: Story::at('2026-05-11'));
    $invoice = Meteric::invoicePending($acme);

    expect(Story::lines($invoice))->toEqualCanonicalizing([['Server M', 'recurring', 2000], ['Server M', 'prorated', 677]])
        ->and($invoice->total_minor)->toBe(2677)
        ->and($item->current_period->label())->toBe('2026-05-01 to 2026-05-31');
});
