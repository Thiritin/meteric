<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Meteric\Enums\DowngradePolicy;
use Meteric\Enums\SubscriptionState;
use Meteric\Exceptions\WithinMinimumTerm;
use Meteric\Facades\Meteric;
use Meteric\Models\BillingAccount;
use Meteric\Models\Price;
use Meteric\Models\Product;
use Meteric\Models\Subscription;
use Meteric\Support\Period;

uses(RefreshDatabase::class);

beforeEach(fn () => test()->travelTo(CarbonImmutable::parse('2026-06-01Z')));

function minTermAccount(): BillingAccount
{
    return BillingAccount::create(['owner_type' => 'user', 'owner_id' => '1', 'currency' => 'EUR']);
}

function minTermProduct(int $termPeriods = 0, int $noticeDays = 0): Product
{
    return Product::create([
        'type' => 'colocation', 'slug' => 'term-'.uniqid(), 'name' => 'Rack', 'pricing_model' => 'fixed',
        'config' => array_filter([
            'cancel_notice_days' => $noticeDays,
            'minimum_term_periods' => $termPeriods,
        ]),
    ]);
}

function minTermPrice(Product $product, int $minor = 1000, ?int $override = null, string $interval = 'month', int $count = 1): Price
{
    return Price::create([
        'product_id' => $product->id, 'currency' => 'EUR', 'amount_minor' => $minor,
        'pricing_model' => 'fixed', 'interval' => $interval, 'interval_count' => $count,
        'minimum_term_periods' => $override,
    ]);
}

function minTermSub(BillingAccount $acc, Price $price): Subscription
{
    return Meteric::subscribe()->account($acc)->at(CarbonImmutable::parse('2026-06-01Z'))->add($price, 1)->create();
}

it('takes the term from the product and overrides it on the price', function () {
    $product = minTermProduct(12);
    $inherited = minTermPrice($product);
    $yearly = minTermPrice($product, 10000, override: 1, interval: 'year');

    expect($inherited->minimumTerm())->toBe(12)
        ->and($yearly->minimumTerm())->toBe(1)
        ->and($inherited->minimumTermEnd(CarbonImmutable::parse('2026-06-01Z'))->toDateString())->toBe('2027-06-01')
        ->and($yearly->minimumTermEnd(CarbonImmutable::parse('2026-06-01Z'))->toDateString())->toBe('2027-06-01');
});

it('ends a term on a boundary the ladder actually reaches', function () {
    $monthly = minTermPrice(minTermProduct(12));

    // The ladder clamps at February and returns to its own day.
    expect($monthly->minimumTermEnd(CarbonImmutable::parse('2026-11-30Z'))->toDateString())->toBe('2027-11-30');

    $quarterly = minTermPrice(minTermProduct(4), interval: 'month', count: 3);

    expect($quarterly->minimumTermEnd(CarbonImmutable::parse('2026-08-31Z'))->toDateString())->toBe('2027-08-30');
});

it('refuses a negative term on the product config', function () {
    expect(fn () => Product::create([
        'type' => 'vps', 'slug' => 'term-bad-'.uniqid(), 'name' => 'VPS', 'pricing_model' => 'fixed',
        'config' => ['minimum_term_periods' => -1],
    ]))->toThrow(InvalidArgumentException::class);
});

it('freezes the agreed term onto the item at signup', function () {
    $sub = minTermSub(minTermAccount(), minTermPrice(minTermProduct(12)));
    $item = $sub->items()->first();

    expect($item->minimum_term_periods)->toBe(12)
        ->and($item->committed_until->toDateString())->toBe('2027-06-01')
        ->and(Meteric::committedUntil($sub)->toDateString())->toBe('2027-06-01');
});

it('leaves an item sold without a term uncommitted', function () {
    $sub = minTermSub(minTermAccount(), minTermPrice(minTermProduct()));

    expect($sub->items()->first()->committed_until)->toBeNull()
        ->and(Meteric::committedUntil($sub))->toBeNull();
});

it('does not move a contract already sold when the product is edited', function () {
    $product = minTermProduct();
    $sub = minTermSub(minTermAccount(), minTermPrice($product));

    $product->forceFill(['config' => ['minimum_term_periods' => 12]])->save();

    expect(Meteric::committedUntil($sub->fresh()))->toBeNull();
    expect(Meteric::cancellationOptions($sub->fresh(), 1)[0]->toDateString())->toBe('2026-07-01');
});

it('offers no boundary inside the term', function () {
    $sub = minTermSub(minTermAccount(), minTermPrice(minTermProduct(12)));

    $options = Meteric::cancellationOptions($sub, 3);

    expect($options)->toHaveCount(3)
        ->and($options[0]->toDateString())->toBe('2027-06-01')
        ->and($options[1]->toDateString())->toBe('2027-07-01');
});

it('applies the notice period to the first offered boundary, not to the term start', function () {
    // 30 days notice on a term ending 2027-06-01: on 2026-06-01 the cutoff for
    // that boundary is 2027-05-02, which is still ahead, so it is offered.
    $sub = minTermSub(minTermAccount(), minTermPrice(minTermProduct(12, noticeDays: 30)));

    expect(Meteric::cancellationOptions($sub, 1)[0]->toDateString())->toBe('2027-06-01');

    // Standing inside the notice window of the term end pushes it one period on.
    test()->travelTo(CarbonImmutable::parse('2027-05-20Z'));
    expect(Meteric::cancellationOptions($sub->fresh(), 1)[0]->toDateString())->toBe('2027-07-01');
});

it('refuses a cancellation inside the term and names the earliest date allowed', function () {
    $sub = minTermSub(minTermAccount(), minTermPrice(minTermProduct(12)));

    expect(fn () => Meteric::cancel($sub, 'period_end'))
        ->toThrow(WithinMinimumTerm::class, 'The earliest date allowed is 2027-06-01.');

    expect($sub->fresh()->cancel_at)->toBeNull();
});

it('allows a cancellation to the term boundary', function () {
    $sub = minTermSub(minTermAccount(), minTermPrice(minTermProduct(12)));

    Meteric::cancel($sub, Meteric::cancellationOptions($sub, 1)[0]);

    expect($sub->fresh()->cancel_at->toDateString())->toBe('2027-06-01');
});

it('allows a cancellation to the day the term ends, whatever time of day it started', function () {
    test()->travelTo(CarbonImmutable::parse('2026-06-01T14:32:00Z'));
    $sub = minTermSub(minTermAccount(), minTermPrice(minTermProduct(12)));

    Meteric::cancel($sub, CarbonImmutable::parse('2027-06-01T00:00:00Z'));

    expect($sub->fresh()->cancel_at->toDateString())->toBe('2027-06-01');
});

it('still terminates immediately inside the term', function () {
    $sub = minTermSub(minTermAccount(), minTermPrice(minTermProduct(12)));

    Meteric::cancel($sub, 'now');

    expect($sub->fresh()->state)->toBe(SubscriptionState::Canceled);
});

it('compares a plan change only between prices on the same cycle', function () {
    // `amountFor()` is one period's amount and normalises nothing, so a yearly
    // price is a bigger number than a monthly one whatever it costs to run for
    // a year. A plan change therefore refuses another cycle outright rather
    // than reading the figures as a direction; that move is switchTerm().
    $product = minTermProduct(12);
    $yearly = minTermPrice($product, 20000, interval: 'year');
    $sub = minTermSub(minTermAccount(), $yearly);
    $item = $sub->items()->first();

    $monthly = minTermPrice(minTermProduct(), 2000);

    expect(fn () => Meteric::changePlan($item, $monthly))->toThrow(InvalidArgumentException::class);
    expect($item->fresh()->price_id)->toBe($yearly->id)
        ->and($item->fresh()->committed_until->toDateString())->toBe('2038-06-01');
});

it('lets a cycle switch upwards through switchTerm and keeps the commitment', function () {
    $product = minTermProduct(12);
    $sub = minTermSub(minTermAccount(), minTermPrice($product, 2000));
    $item = $sub->items()->first();

    $yearly = minTermPrice(minTermProduct(), 20000, interval: 'year');

    Meteric::switchTerm($item, $yearly, CarbonImmutable::parse('2026-06-16Z'));

    expect($item->fresh()->price_id)->toBe($yearly->id)
        ->and($item->fresh()->committed_until->toDateString())->toBe('2027-06-01');
});

it('refuses a cheaper plan inside the term and allows a dearer one', function () {
    $product = minTermProduct(12);
    $sub = minTermSub(minTermAccount(), minTermPrice($product, 2000));
    $item = $sub->items()->first();

    $cheaper = minTermPrice(minTermProduct(), 1000);
    $dearer = minTermPrice(minTermProduct(), 5000);

    expect(fn () => Meteric::changePlan($item, $cheaper))->toThrow(WithinMinimumTerm::class);

    Meteric::changePlan($item->fresh(), $dearer);

    expect($item->fresh()->price_id)->toBe($dearer->id)
        ->and($item->fresh()->committed_until->toDateString())->toBe('2027-06-01');
});

it('starts the new price term at the renewal when a deferred change recommits', function () {
    $product = minTermProduct();
    $sub = minTermSub(minTermAccount(), minTermPrice($product, 2000, 6));
    $item = $sub->items()->first();
    $longer = minTermPrice($product, 1800, 12);

    Meteric::changePlan($item, $longer, DowngradePolicy::Defer, at: CarbonImmutable::parse('2026-06-10Z'), recommit: true);

    expect($item->fresh()->pending_change['recommit'])->toBeTrue()
        ->and($item->fresh()->minimum_term_periods)->toBe(6)
        ->and($item->fresh()->committed_until->toDateString())->toBe('2026-12-01');

    Meteric::renew($sub->fresh(), CarbonImmutable::parse('2026-07-01Z'));

    expect($item->fresh()->price_id)->toBe($longer->id)
        ->and($item->fresh()->minimum_term_periods)->toBe(12)
        ->and($item->fresh()->committed_until->toDateString())->toBe('2027-07-01');
});

it('defers a recommitment on a postpaid item to the renewal', function () {
    $product = minTermProduct();
    $six = minTermPrice($product, 2000, 6);
    $six->forceFill(['billing_mode' => 'in_arrears'])->save();
    $longer = minTermPrice($product, 1800, 12);
    $longer->forceFill(['billing_mode' => 'in_arrears'])->save();
    $sub = minTermSub(minTermAccount(), $six);
    $item = $sub->items()->first();

    Meteric::changePlan($item, $longer, DowngradePolicy::Defer, at: CarbonImmutable::parse('2026-06-10Z'), recommit: true);

    expect($item->fresh()->price_id)->toBe($six->id)
        ->and($item->fresh()->pending_change['recommit'])->toBeTrue();

    Meteric::renew($sub->fresh(), CarbonImmutable::parse('2026-07-01Z'));

    expect($item->fresh()->price_id)->toBe($longer->id)
        ->and($item->fresh()->minimum_term_periods)->toBe(12)
        ->and($item->fresh()->committed_until->toDateString())->toBe('2027-07-01');
});

it('keeps the commitment when a deferred change does not recommit', function () {
    $product = minTermProduct();
    $sub = minTermSub(minTermAccount(), minTermPrice($product, 2000));
    $item = $sub->items()->first();
    $longer = minTermPrice($product, 1800, 12);

    Meteric::changePlan($item, $longer, DowngradePolicy::Defer);
    Meteric::renew($sub->fresh(), CarbonImmutable::parse('2026-07-01Z'));

    expect($item->fresh()->price_id)->toBe($longer->id)
        ->and($item->fresh()->minimum_term_periods)->toBeNull()
        ->and($item->fresh()->committed_until)->toBeNull();
});

it('refuses a recommitment that would end before the current term', function () {
    $product = minTermProduct();
    $sub = minTermSub(minTermAccount(), minTermPrice($product, 2000, 12));
    $item = $sub->items()->first();

    expect(fn () => Meteric::changePlan($item, minTermPrice($product, 1800, 3), DowngradePolicy::Defer, recommit: true))
        ->toThrow(WithinMinimumTerm::class);
});

it('refuses a recommitment on a change that applies now', function () {
    $product = minTermProduct();
    $sub = minTermSub(minTermAccount(), minTermPrice($product, 2000, 6));
    $item = $sub->items()->first();

    expect(fn () => Meteric::changePlan($item, minTermPrice($product, 2400, 12), recommit: true))
        ->toThrow(InvalidArgumentException::class);
    expect($item->fresh()->pending_change)->toBeNull();
});

function termItem(string $signed, int $periods = 12, ?string $periodStart = null, ?string $periodEnd = null)
{
    test()->travelTo(CarbonImmutable::parse($signed.'Z'));
    $sub = Meteric::subscribe()->account(minTermAccount())->at(CarbonImmutable::parse($signed.'Z'))
        ->add(minTermPrice(minTermProduct($periods)), 1)->create();
    $item = $sub->items()->first();

    if ($periodStart !== null) {
        $item->forceFill(['current_period' => Period::of(CarbonImmutable::parse($periodStart.'Z'), CarbonImmutable::parse($periodEnd.'Z'))])->save();
    }

    return $item->fresh();
}

it('counts the whole periods a term still commits an item to', function (string $start, string $end, int $left) {
    $item = termItem('2026-06-01', 12, $start, $end);

    expect($item->committed_until->toDateString())->toBe('2027-06-01')
        ->and($item->periodsLeftInTerm())->toBe($left);
})->with([
    'first period' => ['2026-06-01', '2026-07-01', 11],
    'mid term' => ['2026-12-01', '2027-01-01', 5],
    'last period' => ['2027-05-01', '2027-06-01', 0],
    'past the term' => ['2027-06-01', '2027-07-01', 0],
]);

it('counts a term signed on the 31st on the clamped ladder', function () {
    $item = termItem('2026-01-31', 12);

    expect($item->periodsLeftInTerm())->toBe(11);

    $item->forceFill(['current_period' => Period::of(CarbonImmutable::parse('2026-02-28Z'), CarbonImmutable::parse('2026-03-28Z'))])->save();

    expect($item->fresh()->periodsLeftInTerm())->toBe(10);
});

it('has no periods left without a term or a recurring price', function () {
    expect(termItem('2026-06-01', 0)->periodsLeftInTerm())->toBe(0);

    $item = termItem('2026-06-01', 12);
    $item->forceFill(['committed_until' => null])->save();
    expect($item->fresh()->periodsLeftInTerm())->toBe(0);

    $item->forceFill(['committed_until' => CarbonImmutable::parse('2026-06-15Z')])->save();
    expect($item->fresh()->periodsLeftInTerm())->toBe(0);
});

it('renews an item signed on the 31st on the last day of every month', function () {
    $sub = Meteric::subscribe()->account(minTermAccount())->at(CarbonImmutable::parse('2027-01-31Z'))->add(minTermPrice(minTermProduct(12)), 1)->create();
    $item = $sub->items()->first();
    $ends = [$item->current_period->end->toDateString()];

    foreach (['2027-02-28', '2027-03-31', '2027-04-30'] as $day) {
        Meteric::renew($sub->refresh(), CarbonImmutable::parse($day.'Z'));
        $ends[] = $item->refresh()->current_period->end->toDateString();
    }

    expect($ends)->toBe(['2027-02-28', '2027-03-31', '2027-04-30', '2027-05-31'])
        ->and($sub->charges()->where('kind', 'recurring')->pluck('amount_minor')->unique()->count())->toBe(1)
        ->and($item->committed_until->toDateString())->toBe('2028-01-31')
        ->and($item->periodsLeftInTerm())->toBe(8);
});

it('states an upgrade on the invoice from the day it was made', function () {
    $sub = minTermSub(minTermAccount(), minTermPrice(minTermProduct(12)));
    $item = $sub->items()->first();
    Meteric::invoicePending($sub->account);
    Meteric::changePlan($item, minTermPrice(minTermProduct(12), 5000), at: CarbonImmutable::parse('2026-06-16Z'));

    $charge = $sub->charges()->where('kind', 'prorated')->sole();
    $line = Meteric::invoicePending($sub->account->refresh())->lines()->where('charge_id', $charge->id)->sole();

    expect($charge->covers->start->toDateString())->toBe('2026-06-01')
        ->and($line->covers->start->toDateString())->toBe('2026-06-16')
        ->and($line->covers->end->toDateString())->toBe('2026-07-01');
});
