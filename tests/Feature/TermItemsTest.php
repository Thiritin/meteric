<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Meteric\Charges\ChargeAccruer;
use Meteric\Enums\DowngradePolicy;
use Meteric\Enums\FirstPeriodPolicy;
use Meteric\Enums\LineKind;
use Meteric\Enums\OptionType;
use Meteric\Enums\UpgradePolicy;
use Meteric\Events\PlanChangeHeld;
use Meteric\Exceptions\TermNotPriced;
use Meteric\Facades\Meteric;
use Meteric\Models\BillingAccount;
use Meteric\Models\Charge;
use Meteric\Models\Price;
use Meteric\Models\Product;
use Meteric\Models\ProductAddon;
use Meteric\Models\ProductOption;
use Meteric\Models\ProductOptionValue;
use Meteric\Models\SubscriptionItem;

uses(RefreshDatabase::class);

/** The three terms a base, an addon and an option are priced on: 30 days, a month and a year. */
const TERMS = ['days' => ['day', 30], 'month' => ['month', 1], 'year' => ['year', 1]];

function tiPrice(Product $product, int $minor, string $term, string $purpose = 'recurring'): Price
{
    [$interval, $count] = TERMS[$term];

    return Price::create([
        'product_id' => $product->id, 'currency' => 'EUR', 'amount_minor' => $minor, 'purpose' => $purpose,
        'pricing_model' => 'fixed', 'interval' => $interval, 'interval_count' => $count,
    ]);
}

/**
 * A base product on every term, an addon priced 4.00 / 3.00 / 30.00 and an
 * option value on 2.00 a month with term prices of 2.50 per 30 days and 20.00
 * a year: each differs from what scaling its other prices would give.
 *
 * @return array{base:array<string,Price>,addon:array<string,Price>,row:ProductAddon,value:ProductOptionValue}
 */
function tiCatalog(): array
{
    $vps = Product::create(['type' => 'vps', 'slug' => 'ti-'.uniqid(), 'name' => 'VPS', 'pricing_model' => 'fixed']);
    $backups = Product::create(['type' => 'addon', 'slug' => 'tib-'.uniqid(), 'name' => 'Backups', 'pricing_model' => 'fixed']);

    $base = ['days' => tiPrice($vps, 3000, 'days'), 'month' => tiPrice($vps, 3000, 'month'), 'year' => tiPrice($vps, 30000, 'year')];
    $addon = ['days' => tiPrice($backups, 400, 'days', 'addon'), 'month' => tiPrice($backups, 300, 'month', 'addon'), 'year' => tiPrice($backups, 3000, 'year', 'addon')];
    $row = ProductAddon::create(['product_id' => $vps->id, 'addon_product_id' => $backups->id, 'sort' => 0]);

    $option = ProductOption::create(['product_id' => $vps->id, 'key' => 'ips', 'label' => 'IPs', 'type' => OptionType::Quantity->value, 'min_qty' => 0, 'max_qty' => 8]);
    $value = ProductOptionValue::create(['option_id' => $option->id, 'value' => 'ipv4', 'label' => 'IPv4', 'price_id' => tiPrice($vps, 200, 'month', 'option')->id]);
    $value->setTermPrice(tiPrice($vps, 250, 'days', 'option'));
    $value->setTermPrice(tiPrice($vps, 2000, 'year', 'option'));

    return compact('base', 'addon', 'row', 'value');
}

/** An item on $from's base price from June 1 2026, billed whole for its first period, with the addon or the option booked. */
function tiItem(array $catalog, string $from, string $extra): SubscriptionItem
{
    $acc = BillingAccount::create(['owner_type' => 'user', 'owner_id' => '1', 'currency' => 'EUR']);
    $start = CarbonImmutable::parse('2026-06-01T00:00:00Z');
    $item = Meteric::subscribe()->account($acc)->firstPeriod(FirstPeriodPolicy::FullPeriod)->at($start)->add($catalog['base'][$from])->create()->items()->first();

    $extra === 'addon'
        ? Meteric::addAddon($item, $catalog['row']->priceFor($catalog['base'][$from]), at: $start)
        : Meteric::chooseOption($item, $catalog['value'], 1, $start);

    return $item->refresh();
}

/** The base and extra charges of the period opening at $start. */
function tiOpening(string $start): array
{
    $opening = Charge::query()->get()->filter(fn (Charge $c) => $c->covers?->start?->equalTo(CarbonImmutable::parse($start)));

    return [
        'base' => (int) $opening->where('kind', LineKind::Recurring)->sum('amount_minor'),
        'extra' => (int) $opening->whereIn('kind', [LineKind::Addon, LineKind::Option])->sum('amount_minor'),
    ];
}

dataset('term changes', [
    '30 days to a month, addon' => ['days', 'month', 'addon', 300],
    '30 days to a month, option' => ['days', 'month', 'option', 200],
    'a month to a year, addon' => ['month', 'year', 'addon', 3000],
    'a month to a year, option' => ['month', 'year', 'option', 2000],
]);

it('bills addons and options as a fresh order of the new term once a deferred change lands', function (string $from, string $to, string $extra, int $expected) {
    $catalog = tiCatalog();
    $item = tiItem($catalog, $from, $extra);
    $boundary = $item->current_period->end;

    Meteric::changePlan($item, $catalog['base'][$to], DowngradePolicy::Defer, UpgradePolicy::Defer, CarbonImmutable::parse('2026-06-16T00:00:00Z'));
    Meteric::renew($item->subscription->fresh(), $boundary);
    $item->refresh();

    expect($item->price_id)->toBe($catalog['base'][$to]->id)
        ->and(tiOpening($boundary->toIso8601String()))->toBe(['base' => $catalog['base'][$to]->amount_minor, 'extra' => $expected]);

    $extra === 'addon'
        ? expect($item->addons()->sole()->price_id)->toBe($catalog['addon'][$to]->id)
        : expect($item->options()->sole()->price_id)->toBe($catalog['value']->priceFor($catalog['base'][$to])->id);
})->with('term changes');

it('bills addons and options as a fresh order of the new term on an immediate switch', function (string $from, string $to, string $extra, int $expected) {
    $catalog = tiCatalog();
    $item = tiItem($catalog, $from, $extra);
    $at = CarbonImmutable::parse('2026-06-16T00:00:00Z');

    $item = Meteric::switchTerm($item, $catalog['base'][$to], $at, DowngradePolicy::Discard);

    expect(tiOpening($at->toIso8601String()))->toBe(['base' => $catalog['base'][$to]->amount_minor, 'extra' => $expected]);

    $extra === 'addon'
        ? expect($item->addons()->sole()->price_id)->toBe($catalog['addon'][$to]->id)
        : expect($item->options()->sole()->price_id)->toBe($catalog['value']->priceFor($catalog['base'][$to])->id);
})->with('term changes');

it('previews the opening period at the prices the switch will bill', function (string $from, string $to, string $extra, int $expected) {
    $catalog = tiCatalog();
    $item = tiItem($catalog, $from, $extra);

    $preview = Meteric::previewTermSwitch($item, $catalog['base'][$to], CarbonImmutable::parse('2026-06-16T00:00:00Z'));

    expect($preview->recurring->getMinorAmount()->toInt())->toBe($catalog['base'][$to]->amount_minor + $expected)
        ->and($item->addons()->first()?->price_id ?? $item->options()->sole()->price_id)
        ->toBe($extra === 'addon' ? $catalog['addon'][$from]->id : $catalog['value']->priceFor($catalog['base'][$from])->id);
})->with('term changes');

it('bills each moved extra at the price the resolver gives', function (string $how, string $extra) {
    $catalog = tiCatalog();
    $item = tiItem($catalog, 'month', $extra);
    $at = CarbonImmutable::parse('2026-06-16T00:00:00Z');
    $half = fn (Price $price): Price => $price->override(intdiv($price->amount_minor, 2));
    $expected = $extra === 'addon' ? 1500 : 1000;

    if ($how === 'preview') {
        $preview = Meteric::previewTermSwitch($item, $catalog['base']['year'], $at, extraPrice: $half);
        expect($preview->recurring->getMinorAmount()->toInt())->toBe(30000 + $expected);

        return;
    }

    if ($how === 'switch') {
        $item = Meteric::switchTerm($item, $catalog['base']['year'], $at, DowngradePolicy::Discard, extraPrice: $half);
        $opening = $at;
    } else {
        $opening = $item->current_period->end;
        Meteric::changePlan($item, $catalog['base']['year'], DowngradePolicy::Defer, UpgradePolicy::Defer, $at, extraPrice: $half);
        Meteric::renew($item->subscription->fresh(), $opening);
        $item->refresh();
    }

    $moved = $extra === 'addon' ? $item->addons()->sole() : $item->options()->sole();
    expect(tiOpening($opening->toIso8601String()))->toBe(['base' => 30000, 'extra' => $expected])
        ->and($moved->price_id)->toBe($extra === 'addon' ? $catalog['addon']['year']->id : $catalog['value']->priceFor($catalog['base']['year'])->id)
        ->and($moved->price_override_id)->not->toBeNull();
})->with(['preview', 'switch', 'deferred change'])->with(['addon', 'option']);

it('leaves addons and options on their prices when the plan changes on the same term', function (string $extra) {
    $catalog = tiCatalog();
    $item = tiItem($catalog, 'month', $extra);
    $before = $extra === 'addon' ? $item->addons()->sole()->price_id : $item->options()->sole()->price_id;
    $dearer = tiPrice($catalog['base']['month']->product, 5000, 'month');

    Meteric::changePlan($item, $dearer, DowngradePolicy::Defer, UpgradePolicy::Defer, CarbonImmutable::parse('2026-06-16T00:00:00Z'));
    Meteric::renew($item->subscription->fresh(), $item->current_period->end);

    expect($item->refresh()->price_id)->toBe($dearer->id)
        ->and($extra === 'addon' ? $item->addons()->sole()->price_id : $item->options()->sole()->price_id)->toBe($before);
})->with(['addon', 'option']);

it('refuses a term change while a booked addon has no price on the new term', function (string $how) {
    $catalog = tiCatalog();
    $item = tiItem($catalog, 'days', 'addon');
    expect(Meteric::unpricedOnTerm($item, $catalog['base']['month']))->toBe([]);
    $catalog['addon']['month']->forceFill(['valid_to' => now()])->save();
    $at = CarbonImmutable::parse('2026-06-16T00:00:00Z');
    expect(Meteric::unpricedOnTerm($item, $catalog['base']['month']))->toBe(['Backups']);

    $how === 'scheduled'
        ? Meteric::changePlan($item, $catalog['base']['month'], DowngradePolicy::Defer, UpgradePolicy::Defer, $at)
        : Meteric::switchTerm($item, $catalog['base']['month'], $at, DowngradePolicy::Discard);
})->with(['scheduled', 'immediate'])->throws(TermNotPriced::class, 'Backups');

it('refuses a term change while a booked option has neither a term price nor a base price', function () {
    $catalog = tiCatalog();
    $item = tiItem($catalog, 'days', 'option');
    $catalog['value']->forceFill(['price_id' => null])->save();

    Meteric::switchTerm($item, $catalog['base']['month'], CarbonImmutable::parse('2026-06-16T00:00:00Z'), DowngradePolicy::Discard);
})->throws(TermNotPriced::class, 'IPv4');

it('holds a scheduled change whose addon price is gone by the renewal', function () {
    Event::fake([PlanChangeHeld::class]);
    $catalog = tiCatalog();
    $item = tiItem($catalog, 'days', 'addon');
    $boundary = $item->current_period->end;

    Meteric::changePlan($item, $catalog['base']['month'], DowngradePolicy::Defer, UpgradePolicy::Defer, CarbonImmutable::parse('2026-06-16T00:00:00Z'));
    $catalog['addon']['month']->forceFill(['valid_to' => now()])->save();
    Meteric::renew($item->subscription->fresh(), $boundary);
    $item->refresh();

    expect($item->price_id)->toBe($catalog['base']['days']->id)
        ->and($item->pending_change['price_id'])->toBe($catalog['base']['month']->id)
        ->and($item->addons()->sole()->price_id)->toBe($catalog['addon']['days']->id)
        ->and(tiOpening($boundary->toIso8601String()))->toBe(['base' => 3000, 'extra' => 400]);
    Event::assertDispatched(PlanChangeHeld::class, fn (PlanChangeHeld $e) => $e->item->is($item) && $e->reason->unpriced() === ['Backups']);
});

it('reads a period on another term at the prices the change will bill, and keeps nothing', function (string $from, string $to, string $extra, int $expected) {
    $catalog = tiCatalog();
    $item = tiItem($catalog, $from, $extra);
    $price = $catalog['base'][$to];
    $booked = fn () => $item->addons()->first()?->price_id ?? $item->options()->sole()->price_id;
    $before = $booked();

    $gross = Meteric::withExtrasOnTerm($item, $price, fn () => app(ChargeAccruer::class)->gross($item, $price));

    expect($gross->getMinorAmount()->toInt())->toBe($price->amount_minor + $expected)
        ->and($booked())->toBe($before);
})->with('term changes');
