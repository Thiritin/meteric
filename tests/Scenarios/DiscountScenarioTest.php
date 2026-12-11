<?php

declare(strict_types=1);

use Brick\Money\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Meteric\Charges\ChargeAccruer;
use Meteric\Enums\BillingMode;
use Meteric\Enums\DiscountState;
use Meteric\Enums\DiscountTarget;
use Meteric\Enums\LineKind;
use Meteric\Facades\Meteric;
use Meteric\Models\Charge;
use Meteric\Models\Discount;
use Meteric\Models\Invoice;
use Meteric\Pricing\DiscountSpec;
use Meteric\Tests\Scenarios\Story;

uses(RefreshDatabase::class);

/**
 * Invoice lines as [label, kind, amount_minor]. Every line carries the plan's
 * title, so extras and discounts are labelled by their description and the base
 * by its title.
 *
 * @return list<array{0: ?string, 1: string, 2: int}>
 */
function dsScenarioLines(Invoice $invoice): array
{
    return $invoice->lines()->orderBy('sort')->get()
        ->map(fn ($l) => [$l->kind === LineKind::Recurring ? $l->title : $l->description, $l->kind->value, (int) $l->amount_minor])
        ->all();
}

dataset('ds terms', [
    'prepaid monthly' => ['month', 1, ['2026-05-01', '2026-06-01', '2026-07-01']],
    'prepaid yearly' => ['year', 12, ['2027-04-01', '2028-04-01', '2029-04-01']],
]);

/** Each spec takes its "off" from a 1200 period (Server S 1000 plus Extra IPv4 200), times the term factor. */
dataset('ds specs', [
    '20% for two periods' => [fn (int $k) => DiscountSpec::percent('20', 'SPRING', terms: 2), 240],
    '3,00 off for two periods' => [fn (int $k) => DiscountSpec::fixed(300 * $k, 'EUR', 'SPRING', terms: 2), 300],
]);

it('takes a live discount off the next two renewals, addons included, then bills in full', function (
    string $interval, int $k, array $renewals, Closure $spec, int $off,
) {
    Story::at('2026-04-01');
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 1000 * $k, $interval))->create();
    $item = $sub->items->first();
    Meteric::addAddon($item, Story::plan('Extra IPv4', 200 * $k, $interval));
    expect(Meteric::invoicePending($acme)->total_minor)->toBe(1200 * $k);

    Story::at('2026-04-10');
    $discount = Meteric::applyDiscount($item, $spec($k));
    expect(Meteric::invoicePending($acme))->toBeNull();

    foreach ([$renewals[0], $renewals[1]] as $date) {
        Story::at($date);
        Meteric::renew($sub->fresh());
        $invoice = Meteric::invoicePending($acme);

        expect(dsScenarioLines($invoice))->toEqualCanonicalizing([
            ['Server S', 'recurring', 1000 * $k],
            ['Extra IPv4', 'addon', 200 * $k],
            ['SPRING', 'discount', -$off * $k],
        ])->and($invoice->total_minor)->toBe((1200 - $off) * $k);
    }

    expect($discount->fresh()->state)->toBe(DiscountState::Exhausted)
        ->and($discount->fresh()->terms_used)->toBe(2);

    Story::at($renewals[2]);
    Meteric::renew($sub->fresh());
    expect(Meteric::invoicePending($acme)->total_minor)->toBe(1200 * $k);
})->with('ds terms')->with('ds specs');

it('runs a forever discount until it is canceled, taxing the reduced amount', function () {
    Story::at('2026-04-01');
    $acme = Story::acme('DE');
    $sub = Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 1000))->create();
    Meteric::invoicePending($acme);
    $discount = Meteric::applyDiscount($sub->items->first(), DiscountSpec::percent('50', 'GOODWILL'));

    Story::at('2026-05-01');
    Meteric::renew($sub->fresh());
    $may = Meteric::invoicePending($acme);
    expect(dsScenarioLines($may))->toEqualCanonicalizing([['Server S', 'recurring', 1000], ['GOODWILL', 'discount', -500]])
        ->and([$may->subtotal_minor, $may->tax_minor, $may->total_minor])->toBe([500, 95, 595]);

    Story::at('2026-06-01');
    Meteric::renew($sub->fresh());
    expect(Meteric::invoicePending($acme)->total_minor)->toBe(595);

    Meteric::cancelDiscount($discount);
    Story::at('2026-07-01');
    Meteric::renew($sub->fresh());
    $july = Meteric::invoicePending($acme);

    expect(dsScenarioLines($july))->toBe([['Server S', 'recurring', 1000]])
        ->and([$july->subtotal_minor, $july->tax_minor, $july->total_minor])->toBe([1000, 190, 1190])
        ->and($may->fresh()->total_minor)->toBe(595)
        ->and($discount->fresh()->state)->toBe(DiscountState::Canceled)
        ->and($discount->fresh()->terms_used)->toBe(2)
        ->and($discount->fresh()->termsLeft())->toBeNull();
});

it('spends a checkout discount on the first period and the next renewal, and waives the setup fee once', function () {
    Story::at('2026-04-01');
    $acme = Story::acme();
    $plan = Story::plan('Server S', 1000, attributes: ['setup_fee_minor' => 1500]);

    $order = Meteric::createOrder()->account($acme)
        ->add($plan)
        ->discount(DiscountSpec::percent('100', 'NOSETUP', DiscountTarget::Setup, terms: 1))
        ->discount(DiscountSpec::percent('20', 'WELCOME20', terms: 2))
        ->create();
    // 1000 + 1500 setup, less the whole setup fee and 20% of the period.
    expect($order->total()->getMinorAmount()->toInt())->toBe(800);

    $order = Meteric::payOrder($order, $order->total());
    $sub = $order->subscription ?? $order->fresh()->subscription;
    expect($order->invoice->total_minor)->toBe(800)
        ->and(array_map(fn ($l) => [$l[1], $l[2]], dsScenarioLines($order->invoice)))->toEqualCanonicalizing([
            ['recurring', 1000], ['setup', 1500], ['discount', -1500], ['discount', -200],
        ]);

    Story::at('2026-05-01');
    Meteric::renew($sub->fresh());
    $may = Meteric::invoicePending($acme);
    expect(dsScenarioLines($may))->toEqualCanonicalizing([['Server S', 'recurring', 1000], ['WELCOME20', 'discount', -200]])
        ->and($may->total_minor)->toBe(800)
        ->and(Discount::where('label', 'WELCOME20')->first()->state)->toBe(DiscountState::Exhausted);

    Story::at('2026-06-01');
    Meteric::renew($sub->fresh());
    expect(dsScenarioLines(Meteric::invoicePending($acme)))->toBe([['Server S', 'recurring', 1000]]);
});

it('discounts the running period of a postpaid item, which has not been billed yet', function () {
    // Server S 1000 in arrears from Apr 1, 20% for one period applied Apr 10:
    // the May 1 invoice bills April at 800.
    Story::at('2026-04-01');
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 1000, mode: BillingMode::InArrears))->create();
    $signup = Meteric::invoicePending($acme);

    Story::at('2026-04-10');
    Meteric::applyDiscount($sub->items->first(), DiscountSpec::percent('20', 'WELCOME20', terms: 1));
    $applied = Meteric::invoicePending($acme);

    Story::at('2026-05-01');
    Meteric::renew($sub->fresh());
    $may = Meteric::invoicePending($acme);

    Story::at('2026-06-01');
    Meteric::renew($sub->fresh());

    expect($signup)->toBeNull()
        ->and($applied)->toBeNull()
        ->and(dsScenarioLines($may))->toEqualCanonicalizing([['Server S', 'recurring', 1000], ['WELCOME20', 'discount', -200]])
        ->and($may->total_minor)->toBe(800)
        ->and(dsScenarioLines(Meteric::invoicePending($acme)))->toBe([['Server S', 'recurring', 1000]]);
});

/** Server M 20.00 under a forever 50% from April, its April invoice issued. */
function dsHalfOff(): array
{
    Story::at('2026-03-01');
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)->add(Story::plan('Server M', 2000))->create();
    Meteric::invoicePending($acme);
    Meteric::applyDiscount($sub->items->first(), DiscountSpec::percent('50', 'HALF'));
    Meteric::renew($sub->fresh(), Story::at('2026-04-01'));
    expect(Meteric::invoicePending($acme)->total_minor)->toBe(1000);

    return [$acme, $sub->fresh()->items->first()];
}

// Up to Server L 40.00 on Apr 16: half of the 20.00 difference is 10.00, at 50% off 5.00.
it('takes the running discount off a mid-period upgrade', function () {
    [$acme, $item] = dsHalfOff();

    Meteric::changePlan($item, Story::plan('Server L', 4000), at: Story::at('2026-04-16'));
    $invoice = Meteric::invoicePending($acme);

    expect(dsScenarioLines($invoice))->toBe([['Upgrade Server L', 'prorated', 1000], ['HALF', 'discount', -500]])
        ->and($invoice->total_minor)->toBe(500)
        ->and(Discount::sole()->terms_used)->toBe(1);
});

// A 10.00 backup slot booked Apr 16 bills half the month, 5.00, at 50% off 2.50.
it('takes the running discount off an addon booked mid-period', function () {
    [$acme, $item] = dsHalfOff();
    $slot = Story::plan('Backup slot', 1000, product: Story::product('Backup slot', attributes: ['type' => 'addon']));

    Meteric::addAddon($item, $slot, at: Story::at('2026-04-16'));
    $invoice = Meteric::invoicePending($acme);

    expect(dsScenarioLines($invoice))->toBe([['Backup slot', 'addon', 500], ['HALF', 'discount', -250]])
        ->and($invoice->total_minor)->toBe(250);
});

// Upgrade 10.00, then a backup slot 5.00, both on Apr 16. April billed 20.00: after 50% off,
// the fixed 13.00 took the 10.00 that was left, so the upgrade uses up its last 3.00.
it('previews the lines a mid-period change bills', function (array $before, array $after, array $lines) {
    Story::at('2026-03-01');
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)->add(Story::plan('Server M', 2000))->create();
    $item = $sub->items->first();
    Meteric::invoicePending($acme);
    foreach ($before as $spec) {
        Meteric::applyDiscount($item, $spec);
    }
    Meteric::renew($sub->fresh(), Story::at('2026-04-01'));
    Meteric::invoicePending($acme);
    foreach ($after as $spec) {
        Meteric::applyDiscount($item, $spec);
    }

    $item = $item->fresh();
    $charges = Charge::count();
    $at = Story::at('2026-04-16');
    $preview = app(ChargeAccruer::class)->changeLines($item, [Money::ofMinor(1000, 'EUR'), Money::ofMinor(500, 'EUR')]);

    expect(Charge::count())->toBe($charges);

    Meteric::changePlan($item, Story::plan('Server L', 4000), at: $at);
    Meteric::addAddon($item->fresh(), Story::plan('Backup slot', 1000, product: Story::product('Backup slot', attributes: ['type' => 'addon'])), at: $at);
    $invoice = Meteric::invoicePending($acme);

    expect(array_map(fn (array $l): int => $l['amount']->getMinorAmount()->toInt(), $preview))->toBe($lines)
        ->and($invoice->lines()->pluck('amount_minor')->map(fn ($a) => (int) $a)->all())->toEqualCanonicalizing($lines)
        ->and($invoice->lines()->where('kind', LineKind::Discount->value)->pluck('description')->all())
        ->toEqualCanonicalizing(array_values(array_filter(array_map(fn (array $l): ?string => $l['discount']?->label, $preview))))
        ->and($invoice->subtotal_minor)->toBe(array_sum($lines));
})->with([
    'no discount' => [[], [], [1000, 500]],
    'one coupon' => [[DiscountSpec::percent('13', 'A')], [], [1000, -130, 500, -65]],
    'stacked coupons' => [[DiscountSpec::percent('13', 'A'), DiscountSpec::percent('7', 'B')], [], [1000, -130, -61, 500, -65, -30]],
    'last term running' => [[DiscountSpec::percent('13', 'A', terms: 1)], [], [1000, -130, 500, -65]],
    'fixed, used up by the first charge' => [[DiscountSpec::percent('50', 'A'), DiscountSpec::fixed(1300, 'EUR', 'B')], [], [1000, -500, -300, 500, -250]],
    'starts at the next renewal' => [[], [DiscountSpec::percent('13', 'A')], [1000, 500]],
]);

// The March renewal uses the one term up, so April and a change inside it bill in full.
it('previews no discount once its terms are over', function () {
    Story::at('2026-02-01');
    $sub = Meteric::subscribe()->account(Story::acme())->add(Story::plan('Server M', 2000))->create();
    Meteric::applyDiscount($sub->items->first(), DiscountSpec::percent('50', 'HALF', terms: 1));
    Meteric::renew($sub->fresh(), Story::at('2026-03-01'));
    $preview = fn (): array => array_map(
        fn (array $l): int => $l['amount']->getMinorAmount()->toInt(),
        app(ChargeAccruer::class)->changeLines($sub->items()->first(), [Money::ofMinor(1000, 'EUR')]),
    );

    expect($preview())->toBe([1000, -500]);

    Meteric::renew($sub->fresh(), Story::at('2026-04-01'));

    expect($preview())->toBe([1000]);
});

// Postpaid Server S 30.00 moved to Server M 60.00 on Apr 16 bills April in two parts:
// 15.00 then 30.00. A fixed 10.00 off comes off April once; a one-term 50% covers both
// parts, 7.50 and 15.00, and is spent once.
it('discounts a postpaid period billed in two parts once', function (DiscountSpec $spec, array $offs) {
    Story::at('2026-04-01');
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)
        ->add(Story::plan('Server S', 3000, mode: BillingMode::InArrears))->create();
    $discount = Meteric::applyDiscount($sub->items->first(), $spec);

    Meteric::changePlan($sub->items->first(), Story::plan('Server M', 6000, mode: BillingMode::InArrears), at: Story::at('2026-04-16'));
    Meteric::renew($sub->fresh(), Story::at('2026-05-01'));
    $invoice = Meteric::invoicePending($acme);

    $off = $invoice->lines()->where('kind', LineKind::Discount->value)->orderBy('sort')->pluck('amount_minor')->map(fn ($a) => (int) $a)->all();

    expect($off)->toBe($offs)
        ->and($invoice->total_minor)->toBe(4500 + array_sum($offs))
        ->and($discount->fresh()->terms_used)->toBe(1);
})->with([
    'fixed 10.00' => [DiscountSpec::fixed(1000, 'EUR', 'TENOFF'), [-1000]],
    'one-term 50%' => [DiscountSpec::percent('50', 'HALF', terms: 1), [-750, -1500]],
]);

// April billed 10.00 less a one-term 20%. Voiding April with its charges writes the period
// off, so the term comes back and May takes the 2.00 off instead.
it('gives a one-term discount back when the invoice that spent it is voided with its charges', function () {
    Story::at('2026-03-01');
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 1000))->create();
    Meteric::invoicePending($acme);
    $discount = Meteric::applyDiscount($sub->items->first(), DiscountSpec::percent('20', 'WELCOME20', terms: 1));
    Meteric::renew($sub->fresh(), Story::at('2026-04-01'));
    $april = Meteric::invoicePending($acme);
    expect($april->total_minor)->toBe(800)
        ->and($discount->fresh()->state)->toBe(DiscountState::Exhausted);

    Meteric::voidInvoice($april, voidCharges: true);
    $restored = $discount->fresh();
    Meteric::renew($sub->fresh(), Story::at('2026-05-01'));
    $may = Meteric::invoicePending($acme);

    expect([$restored->state, $restored->terms_used])->toBe([DiscountState::Active, 0])
        ->and(dsScenarioLines($may))->toBe([['Server S', 'recurring', 1000], ['WELCOME20', 'discount', -200]])
        ->and($discount->fresh()->state)->toBe(DiscountState::Exhausted);
});
