<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Meteric\Enums\BillingMode;
use Meteric\Enums\DowngradePolicy;
use Meteric\Enums\ItemState;
use Meteric\Enums\LineKind;
use Meteric\Enums\OptionType;
use Meteric\Enums\PricingModel;
use Meteric\Events\SubscriptionRenewed;
use Meteric\Facades\Meteric;
use Meteric\Models\CreditNote;
use Meteric\Models\Invoice;
use Meteric\Models\Price;
use Meteric\Models\Product;
use Meteric\Models\ProductOption;
use Meteric\Models\ProductOptionValue;
use Meteric\Tests\Scenarios\Story;

uses(RefreshDatabase::class);

/**
 * Invoice lines as [label, kind, amount_minor]. Every line carries the plan's
 * title, so extras are labelled by their description and the base by its title.
 *
 * @return list<array{0: ?string, 1: string, 2: int}>
 */
function aoScenarioLines(Invoice $invoice): array
{
    return $invoice->lines()->orderBy('sort')->get()
        ->map(fn ($l) => [$l->kind === LineKind::Recurring ? $l->title : $l->description, $l->kind->value, (int) $l->amount_minor])
        ->all();
}

/** A recurring addon price on its own product, on the given term. */
function aoScenarioExtra(string $name, int $minor, string $interval, array $attributes = []): Price
{
    return Story::plan($name, $minor, $interval, attributes: $attributes, product: Story::product($name, attributes: ['type' => 'addon']));
}

/** Monthly: 24 of 30 days left on Apr 7, 6 left on Apr 25. Yearly: 292 and 73 of 365 left. */
dataset('ao terms', [
    'prepaid monthly' => ['month', 1, '2026-04-07', '2026-04-25', '2026-05-01'],
    'prepaid yearly' => ['year', 12, '2026-06-13', '2027-01-18', '2027-04-01'],
]);

dataset('ao policies', [
    'refund' => [DowngradePolicy::Refund],
    'discard' => [DowngradePolicy::Discard],
]);

it('books, grows, swaps and shrinks addons and renews them with the base', function (
    string $interval, int $k, string $early, string $late, string $renewal, DowngradePolicy $policy,
) {
    Event::fake([SubscriptionRenewed::class]);
    Story::at('2026-04-01');
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 1000 * $k, $interval))->create();
    $item = $sub->items->first();
    $ipv4 = aoScenarioExtra('Extra IPv4', 200 * $k, $interval);
    $backupS = aoScenarioExtra('Backup slot S', 300 * $k, $interval);
    $backupL = aoScenarioExtra('Backup slot L', 500 * $k, $interval);
    $refunds = $policy === DowngradePolicy::Refund;

    expect(aoScenarioLines(Meteric::invoicePending($acme)))->toBe([['Server S', 'recurring', 1000 * $k]]);

    // Four fifths of the period left: every increase is charged now, prorated.
    $at = Story::at($early);
    $ip = Meteric::addAddon($item, $ipv4, qty: 2, at: $at, downgrade: $policy);
    expect(aoScenarioLines(Meteric::invoicePending($acme)))->toBe([['Extra IPv4', 'addon', 320 * $k]]);

    $small = Meteric::addAddon($item, $backupS, group: 'backup', at: $at, downgrade: $policy);
    expect(aoScenarioLines(Meteric::invoicePending($acme)))->toBe([['Backup slot S', 'addon', 240 * $k]]);

    $large = Meteric::addAddon($item, $backupL, group: 'backup', at: $at, downgrade: $policy);
    $swapUp = Meteric::invoicePending($acme);
    expect($small->fresh()->state)->toBe(ItemState::Canceled)
        ->and($swapUp->total_minor)->toBe(($refunds ? 400 : 160) * $k)
        ->and(aoScenarioLines($swapUp))->toBe([['Backup slot L', 'addon', ($refunds ? 400 : 160) * $k]])
        // Refund returns Backup slot S's 2.40 by credit note and bills L whole; Discard bills the difference.
        ->and((int) CreditNote::sum('amount_minor'))->toBe(($refunds ? 240 : 0) * $k);

    Meteric::setAddonQuantity($ip, 3, $at, $policy);
    expect(aoScenarioLines(Meteric::invoicePending($acme)))->toBe([['Extra IPv4', 'addon', 160 * $k]]);

    // One fifth left: decreases are refunded or forfeited. Back down to S, Refund returns
    // L's 1.00 and bills S's 0.60; Discard bills nothing, S costing less than L's rest.
    $at = Story::at($late);
    Meteric::setAddonQuantity($ip, 1, $at, $policy);
    Meteric::addAddon($item, $backupS, group: 'backup', at: $at, downgrade: $policy);
    $down = Meteric::invoicePending($acme);
    expect($refunds ? aoScenarioLines($down) : $down)->toBe($refunds ? [['Backup slot S', 'addon', 60 * $k]] : null)
        ->and($large->fresh()->state)->toBe(ItemState::Canceled)
        // 2.40, then two IPv4 at 4.00 for a fifth (0.80), then L's 1.00.
        ->and((int) CreditNote::sum('amount_minor'))->toBe(($refunds ? 240 + 80 + 100 : 0) * $k);

    Story::at($renewal);
    Meteric::renew($sub->fresh());
    $invoice = Meteric::invoicePending($acme);

    $renewed = [['Server S', 'recurring', 1000 * $k], ['Extra IPv4', 'addon', 200 * $k], ['Backup slot S', 'addon', 300 * $k]];

    expect(aoScenarioLines($invoice))->toEqualCanonicalizing($renewed)
        ->and($invoice->subtotal_minor)->toBe(1500 * $k)
        ->and($invoice->tax_minor)->toBe(0)
        ->and($invoice->total_minor)->toBe(1500 * $k);
    Event::assertDispatched(SubscriptionRenewed::class);
})->with('ao terms')->with('ao policies');

it('removes an addon so the renewal bills the base alone', function (
    string $interval, int $k, string $early, string $late, string $renewal, DowngradePolicy $policy,
) {
    Story::at('2026-04-01');
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 1000 * $k, $interval))->create();
    $addon = Meteric::addAddon($sub->items->first(), aoScenarioExtra('Backup slot', 500 * $k, $interval));
    expect(Meteric::invoicePending($acme)->total_minor)->toBe(1500 * $k);

    Meteric::removeAddon($addon, Story::at($late), $policy);
    expect(Meteric::invoicePending($acme))->toBeNull()
        ->and($addon->fresh()->state)->toBe(ItemState::Canceled);

    Story::at($renewal);
    Meteric::renew($sub->fresh());
    $invoice = Meteric::invoicePending($acme);

    expect(aoScenarioLines($invoice))->toBe([['Server S', 'recurring', 1000 * $k]])
        ->and($invoice->total_minor)->toBe(1000 * $k)
        // A fifth of the 5.00 slot comes back by note under Refund.
        ->and((int) CreditNote::sum('amount_minor'))->toBe(($policy === DowngradePolicy::Refund ? 100 : 0) * $k);
})->with('ao terms')->with('ao policies');

it('prices a relative addon off the base and renews it at the same share', function (
    string $interval, int $k, string $early, string $late, string $renewal,
) {
    Story::at('2026-04-01');
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 1000 * $k, $interval))->create();
    Meteric::invoicePending($acme);
    $backups = aoScenarioExtra('Backup slot', 0, $interval, ['pricing_model' => PricingModel::Relative, 'percent' => 20]);

    Meteric::addAddon($sub->items->first(), $backups, qty: 5, at: Story::at($early));
    expect(aoScenarioLines(Meteric::invoicePending($acme)))->toBe([['20% of Server S', 'addon', 160 * $k]]);

    Story::at($renewal);
    Meteric::renew($sub->fresh());

    expect(aoScenarioLines(Meteric::invoicePending($acme)))->toEqualCanonicalizing([
        ['Server S', 'recurring', 1000 * $k],
        ['20% of Server S', 'addon', 200 * $k],
    ]);
})->with('ao terms');

/**
 * Storage GB on a quantity option at 0,10 a GB a month. A yearly item either
 * scales that to 1,20 a GB a year or books the value's yearly term price of 1,00.
 */
dataset('ao storage', [
    'prepaid monthly' => ['month', null, '2026-04-07', '2026-04-25', '2026-05-01', 1000, [800, 400, -200, 500]],
    'prepaid yearly, scaled' => ['year', null, '2026-06-13', '2027-01-18', '2027-04-01', 12000, [9600, 4800, -2400, 6000]],
    'prepaid yearly, term price' => ['year', 100, '2026-06-13', '2027-01-18', '2027-04-01', 12000, [8000, 4000, -2000, 5000]],
]);

it('grows and shrinks a storage option and renews it per term', function (
    string $interval, ?int $termMinor, string $early, string $late, string $renewal, int $base, array $expected, DowngradePolicy $policy,
) {
    Story::at('2026-04-01');
    $acme = Story::acme();
    $plan = Story::plan('Server S', $base, $interval);
    $sub = Meteric::subscribe()->account($acme)->add($plan)->create();
    $item = $sub->items->first();
    Meteric::invoicePending($acme);

    $storage = ProductOption::create([
        'product_id' => $plan->product_id, 'key' => 'storage', 'label' => 'Storage GB',
        'type' => OptionType::Quantity, 'min_qty' => 0, 'max_qty' => 500,
    ]);
    $perGb = Story::plan('Storage GB', 10, 'month', attributes: ['pricing_model' => PricingModel::PerUnit]);
    $gb = ProductOptionValue::create(['option_id' => $storage->id, 'value' => 'gb', 'label' => 'GB', 'price_id' => $perGb->id]);
    if ($termMinor !== null) {
        $gb->setTermPrice(Story::plan('Storage GB', $termMinor, 'year', attributes: ['pricing_model' => PricingModel::PerUnit], product: $perGb->product));
    }
    [$add, $grow, $shrink, $renewed] = $expected;

    $at = Story::at($early);
    $option = Meteric::chooseOption($item, $gb, 100, $at, $policy);
    expect(aoScenarioLines(Meteric::invoicePending($acme)))->toBe([['Storage', 'option', $add]]);

    Meteric::setOption($item, 'storage', 'gb', 'quantity', $option->price, 150, $at, downgrade: $policy);
    expect(aoScenarioLines(Meteric::invoicePending($acme)))->toBe([['Storage', 'option', $grow]]);

    Meteric::chooseOption($item, $gb, 50, Story::at($late), $policy);
    expect(Meteric::invoicePending($acme))->toBeNull()
        ->and($option->fresh()->quantity)->toBe(50.0);

    Story::at($renewal);
    Meteric::renew($sub->fresh());
    $invoice = Meteric::invoicePending($acme);

    $lines = [['Server S', 'recurring', $base], ['Storage', 'option', $renewed]];
    expect(aoScenarioLines($invoice))->toEqualCanonicalizing($lines)
        ->and($invoice->total_minor)->toBe($base + $renewed)
        // The shrink comes back by credit note under Refund and is forfeited under Discard.
        ->and((int) CreditNote::sum('amount_minor'))->toBe($policy === DowngradePolicy::Refund ? -$shrink : 0);
})->with('ao storage')->with('ao policies');

it('bills an addon booked mid-period on a postpaid item once, at period end', function () {
    // Server S in arrears from Apr 1, Extra IPv4 at 200 a month booked on Apr 25:
    // the May 1 invoice bills April, 1000 plus 200 x 6/30 = 1040.
    Story::at('2026-04-01');
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 1000, mode: BillingMode::InArrears))->create();

    Story::at('2026-04-25');
    Meteric::addAddon($sub->items->first(), aoScenarioExtra('Extra IPv4', 200, 'month'));

    Story::at('2026-05-01');
    Meteric::renew($sub->fresh());
    $may = Meteric::invoicePending($acme);

    Story::at('2026-06-01');
    Meteric::renew($sub->fresh());
    $june = Meteric::invoicePending($acme);

    $amounts = fn (Invoice $i) => array_map(fn ($l) => [$l[1], $l[2]], Story::lines($i));
    expect($amounts($may))->toEqualCanonicalizing([['prorated', 1000 * 24 / 30], ['prorated', 1000 * 6 / 30], ['addon', 200 * 6 / 30]])
        ->and($may->total_minor)->toBe(1040)
        ->and(aoScenarioLines($june))->toEqualCanonicalizing([['Server S', 'recurring', 1000], ['Extra IPv4', 'addon', 200]])
        ->and($june->total_minor)->toBe(1200);
});

// Storage by volume: up to 10 GB at 2.00 each, beyond that every GB at 1.00. 5 GB cost
// 10.00 a month, 20 GB cost 20.00. On Apr 16 half of the 10.00 difference moves: 5.00.
it('prices a quantity change as the difference between the two volume totals', function (float $from, float $to, ?array $charged, int $refunded) {
    Story::at('2026-04-01');
    $acme = Story::acme();
    $storage = Story::plan('Storage', 0, attributes: [
        'pricing_model' => PricingModel::Volume,
        'tiers' => [['up_to' => 10, 'unit_minor' => 200], ['up_to' => null, 'unit_minor' => 100]],
    ]);
    $sub = Meteric::subscribe()->account($acme)->add($storage, $from)->create();
    Meteric::invoicePending($acme);

    Meteric::setQuantity($sub->items->first(), $to, Story::at('2026-04-16'), DowngradePolicy::Refund);
    $invoice = Meteric::invoicePending($acme);

    expect($invoice === null ? null : aoScenarioLines($invoice))->toBe($charged)
        ->and((int) CreditNote::sum('amount_minor'))->toBe($refunded);
})->with([
    'down from 20 to 5' => [20, 5, null, 500],
    'up from 5 to 20' => [5, 20, [['Quantity change', 'prorated', 500]], 0],
]);

it('refuses to remove an addon twice', function () {
    Story::at('2026-04-01');
    $acme = Story::acme();
    $sub = Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 1000))->create();
    $addon = Meteric::addAddon($sub->items->first(), aoScenarioExtra('Backup slot', 600, 'month'));
    Meteric::invoicePending($acme);

    // Half of the 6.00 slot comes back once.
    Meteric::removeAddon($addon, Story::at('2026-04-16'), DowngradePolicy::Refund);

    expect(fn () => Meteric::removeAddon($addon->fresh(), Story::at('2026-04-16'), DowngradePolicy::Refund))
        ->toThrow(InvalidArgumentException::class)
        ->and((int) CreditNote::sum('amount_minor'))->toBe(300);
});
