<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Meteric\Enums\BillingMode;
use Meteric\Enums\DowngradePolicy;
use Meteric\Enums\PricingModel;
use Meteric\Events\CreditNoteIssued;
use Meteric\Facades\Meteric;
use Meteric\Models\CreditNote;
use Meteric\Models\MeterDimension;
use Meteric\Models\Price;
use Meteric\Support\Period;
use Meteric\Tests\Scenarios\Story;

uses(RefreshDatabase::class);

/** A postpaid server billed per hour at $rate euros, in arrears. */
function downgradeHourly(string $name, string $rate): Price
{
    $price = Story::plan($name, 0, mode: BillingMode::InArrears, attributes: ['pricing_model' => PricingModel::Hourly]);
    MeterDimension::create([
        'product_id' => $price->product_id, 'key' => 'hours', 'unit' => 'h', 'aggregation' => 'sum',
        'rate' => $rate, 'currency' => 'EUR', 'included_qty' => 0,
    ]);

    return $price;
}

// Server M 30.00 to Server S 10.00 with 6 of 30 days left: 6.00 unused less 2.00 owed, 4.00 net.
it('downgrades a prepaid Server M to Server S mid-period', function (DowngradePolicy $policy, bool $swapsNow, array $renewalLines, int $refunded) {
    Event::fake([CreditNoteIssued::class]);
    Story::at('2026-04-01');
    $acme = Story::acme();
    $serverM = Story::plan('Server M', 3000);
    $serverS = Story::plan('Server S', 1000);
    $sub = Meteric::subscribe()->account($acme)->add($serverM)->create();
    $first = Meteric::invoicePending($acme);
    expect($first->total_minor)->toBe(3000);

    $item = Meteric::changePlan($sub->items->first(), $serverS, $policy, at: Story::at('2026-04-25'));

    expect($item->price_id)->toBe($swapsNow ? $serverS->id : $serverM->id)
        ->and($item->hasPendingChange())->toBe(! $swapsNow)
        ->and($item->current_period->end->toDateString())->toBe('2026-05-01');

    Meteric::renew($sub->fresh(), Story::at('2026-05-01'));
    $next = Meteric::invoicePending($acme);
    $total = array_sum(array_column($renewalLines, 2));

    expect(Story::lines($next))->toBe($renewalLines)
        ->and([$next->subtotal_minor, $next->tax_minor, $next->total_minor])->toBe([$total, 0, $total])
        ->and((int) CreditNote::query()->where('invoice_id', $first->id)->sum('amount_minor'))->toBe($refunded);
    $refunded > 0 ? Event::assertDispatched(CreditNoteIssued::class) : Event::assertNotDispatched(CreditNoteIssued::class);
})->with([
    'defer prepaid' => [DowngradePolicy::Defer, false, [['Server S', 'recurring', 1000]], 0],
    'discard prepaid' => [DowngradePolicy::Discard, true, [['Server S', 'recurring', 1000]], 0],
    'credit prepaid' => [DowngradePolicy::Credit, true, [['Server S', 'recurring', 1000], ['Server M', 'credit', -400]], 0],
    'refund prepaid' => [DowngradePolicy::Refund, true, [['Server S', 'recurring', 1000]], 400],
]);

it('credits a refund downgrade on the next invoice when nothing was invoiced yet', function () {
    Event::fake([CreditNoteIssued::class]);
    Story::at('2026-04-01');
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)->add(Story::plan('Server M', 3000))->create();

    Meteric::changePlan($sub->items->first(), Story::plan('Server S', 1000), DowngradePolicy::Refund, at: Story::at('2026-04-25'));
    $invoice = Meteric::invoicePending($acme);

    expect(Story::lines($invoice))->toBe([['Server M', 'recurring', 3000], ['Server M', 'credit', -400]])
        ->and($invoice->total_minor)->toBe(2600);
    Event::assertNotDispatched(CreditNoteIssued::class);
});

it('moves a postpaid hourly Server M to Server S at once, whatever the policy', function (DowngradePolicy $policy) {
    Story::at('2026-04-01');
    $acme = Story::acme();
    $serverM = downgradeHourly('Server M', '0.040000');
    $serverS = downgradeHourly('Server S', '0.020000');
    $sub = Meteric::subscribe()->account($acme)->add($serverM)->create();
    $item = $sub->items->first();

    Meteric::recordUsage($item, 'hours', 360, Story::at('2026-04-15'), key: 'before');
    $item = Meteric::changePlan($item, $serverS, $policy, at: Story::at('2026-04-16'));
    expect($item->price_id)->toBe($serverS->id)
        ->and($item->hasPendingChange())->toBeFalse();

    Meteric::recordUsage($item, 'hours', 360, Story::at('2026-04-30'), key: 'after');
    Meteric::rollupUsage($item, new Period(CarbonImmutable::parse('2026-04-01Z'), Story::at('2026-05-01')));
    $invoice = Meteric::invoicePending($acme);

    // 360 h at 0.04, then 360 h at 0.02. Nothing is forfeited, credited or refunded.
    expect(array_map(fn ($l) => [$l[1], $l[2]], Story::lines($invoice)))->toBe([['usage', 1440], ['usage', 720]])
        ->and($invoice->total_minor)->toBe(2160)
        ->and(CreditNote::query()->count())->toBe(0);
})->with([
    'defer postpaid' => [DowngradePolicy::Defer],
    'discard postpaid' => [DowngradePolicy::Discard],
    'credit postpaid' => [DowngradePolicy::Credit],
    'refund postpaid' => [DowngradePolicy::Refund],
]);
