<?php

declare(strict_types=1);

use Brick\Math\RoundingMode;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Meteric\Enums\FirstPeriodPolicy;
use Meteric\Enums\LineKind;
use Meteric\Enums\OptionType;
use Meteric\Facades\Meteric;
use Meteric\Models\BillingAccount;
use Meteric\Models\Charge;
use Meteric\Models\Price;
use Meteric\Models\Product;
use Meteric\Models\ProductOption;
use Meteric\Models\ProductOptionValue;

uses(RefreshDatabase::class);

function otAccount(): BillingAccount
{
    return BillingAccount::create(['owner_type' => 'user', 'owner_id' => '1', 'currency' => 'EUR']);
}

function otPrice(string $product, int $minor, string $interval, int $count = 1, string $purpose = 'recurring'): Price
{
    return Price::create([
        'product_id' => $product, 'currency' => 'EUR', 'amount_minor' => $minor, 'purpose' => $purpose,
        'pricing_model' => 'fixed', 'interval' => $interval, 'interval_count' => $count,
    ]);
}

function otProduct(): Product
{
    return Product::create(['type' => 'game', 'slug' => 't-'.uniqid(), 'name' => 'Game', 'pricing_model' => 'fixed']);
}

it('relates a price period to a term period', function () {
    $p = otProduct()->id;
    $month = otPrice($p, 357, 'month');

    expect($month->termRatio(otPrice($p, 1, 'year')))->toBe([12, 1])
        ->and($month->termRatio(otPrice($p, 1, 'month', 3)))->toBe([3, 1])
        ->and($month->termRatio(otPrice($p, 1, 'month')))->toBeNull()
        ->and($month->termRatio(null))->toBeNull()
        ->and(otPrice($p, 1200, 'year')->amountForTerm(1, $month)->getMinorAmount()->toInt())->toBe(100)
        ->and($month->amountForTerm(1, otPrice($p, 1, 'year'))->getMinorAmount()->toInt())->toBe(4284);
});

it('relates months to a term counted in days', function (string $own, int $count, string $interval, int $terms, int $minor) {
    $p = otProduct()->id;

    expect(otPrice($p, 120, $own, $count)->amountForTerm(1, otPrice($p, 1, $interval, $terms))->getMinorAmount()->toInt())->toBe($minor);
})->with([
    ['month', 1, 'day', 7, 28],
    ['month', 1, 'day', 30, 120],
    ['month', 1, 'day', 90, 360],
    ['month', 1, 'day', 180, 720],
    ['month', 1, 'day', 365, 1440],
    ['year', 1, 'day', 365, 120],
    ['day', 30, 'month', 1, 120],
    ['day', 30, 'year', 1, 1440],
    ['day', 365, 'year', 1, 120],
    ['week', 1, 'month', 1, 514],
]);

it('relates hours to every other period', function (string $own, int $count, string $interval, int $terms, ?array $ratio) {
    $price = otPrice(otProduct()->id, 720, $own, $count);
    $term = otPrice(otProduct()->id, 100, $interval, $terms);

    expect($price->termRatio($term))->toBe($ratio);
})->with([
    'a monthly price on 4 hours' => ['month', 1, 'hour', 4, [4, 720]],
    'an hourly price on a week' => ['hour', 1, 'week', 1, [168, 1]],
    '24 hours and a day' => ['hour', 24, 'day', 1, null],
]);

it('bills a monthly option for every month of a yearly renewal', function () {
    $product = otProduct();
    $yearly = otPrice($product->id, 10000, 'year');
    $ram = otPrice($product->id, 357, 'month', purpose: 'option');
    $sub = Meteric::subscribe()->account(otAccount())->at(CarbonImmutable::parse('2026-01-01Z'))->add($yearly, 1)->create();
    $item = $sub->items()->first();

    Meteric::setOption($item, 'ram', '2', OptionType::Choice->value, $ram, 1, CarbonImmutable::parse('2026-01-01Z'));
    Meteric::renew($sub->fresh(), CarbonImmutable::parse('2027-01-01Z'));

    $line = Charge::where('kind', LineKind::Option->value)->whereRaw("lower(covers) = '2027-01-01 00:00:00+00'")->first();

    expect($line->amount_minor)->toBe(4284)
        ->and($line->unit)->toBe('year')
        ->and($line->unit_minor)->toBe(4284)
        ->and($item->options()->first()->amount()->getMinorAmount()->toInt())->toBe(4284);
});

it('prorates the term amount of an option added mid-term', function (string $interval, int $expected) {
    $product = otProduct();
    $base = otPrice($product->id, 10000, $interval);
    $ram = otPrice($product->id, 357, 'month', purpose: 'option');
    $sub = Meteric::subscribe()->account(otAccount())->at(CarbonImmutable::parse('2026-01-01Z'))->add($base, 1)->create();

    $at = $interval === 'year' ? '2026-07-02Z' : '2026-01-16Z';
    Meteric::setOption($sub->items()->first(), 'ram', '2', OptionType::Choice->value, $ram, 1, CarbonImmutable::parse($at));

    expect(Charge::where('kind', LineKind::Option->value)->sole()->amount_minor)->toBe($expected);
})->with([
    // 183 of 365 days left of 42,84 and 16 of 31 days of 3,57.
    'yearly' => ['year', Money::ofMinor(4284, 'EUR')->multipliedBy(183)->dividedBy(365, RoundingMode::HALF_UP)->getMinorAmount()->toInt()],
    'monthly' => ['month', Money::ofMinor(357, 'EUR')->multipliedBy(16)->dividedBy(31, RoundingMode::HALF_UP)->getMinorAmount()->toInt()],
]);

it('prices an option on an order line for the line term', function () {
    test()->travelTo(CarbonImmutable::parse('2026-06-01T00:00:00Z'));
    $product = otProduct();
    $yearly = otPrice($product->id, 10000, 'year');
    $ram = otPrice($product->id, 357, 'month', purpose: 'option');
    $option = ProductOption::create(['product_id' => $product->id, 'key' => 'ram', 'label' => 'RAM', 'type' => OptionType::Choice->value]);
    $value = ProductOptionValue::create(['option_id' => $option->id, 'value' => '2', 'label' => '+2 GB', 'price_id' => $ram->id]);

    $order = Meteric::createOrder()->account(otAccount())->firstPeriod(FirstPeriodPolicy::FullPeriod)
        ->add($yearly, 1)->chooseOption($value)->create();

    expect($order->contents[0]['options'][0]['amount_minor'])->toBe(4284)
        ->and($value->toDisplay(1, $yearly))->toMatchArray(['amount_minor' => 4284, 'interval' => 'year', 'term_ratio' => [12, 1]]);
});

it('bills an option value at its own term price before scaling its base price', function () {
    test()->travelTo(CarbonImmutable::parse('2026-01-01T00:00:00Z'));
    $product = otProduct();
    $monthly = otPrice($product->id, 1000, 'month');
    $yearly = otPrice($product->id, 10000, 'year');
    $quarterly = otPrice($product->id, 3000, 'month', 3);
    $option = ProductOption::create(['product_id' => $product->id, 'key' => 'ip', 'label' => 'IPv4', 'type' => OptionType::Choice->value]);
    $value = ProductOptionValue::create(['option_id' => $option->id, 'value' => 'own', 'label' => 'Own', 'price_id' => otPrice($product->id, 122, 'month', purpose: 'option')->id]);
    $value->setTermPrice(otPrice($product->id, 1500, 'year', purpose: 'option'));
    $value->setTermPrice($ownYear = otPrice($product->id, 1462, 'year', purpose: 'option'));

    expect($value->termPrices()->count())->toBe(1)
        ->and($value->priceFor($yearly)->id)->toBe($ownYear->id)
        ->and($value->priceFor($monthly)->id)->toBe($value->price_id)
        ->and($value->amountFor(1, $quarterly)->getMinorAmount()->toInt())->toBe(366);

    $sub = Meteric::subscribe()->account(otAccount())->at(CarbonImmutable::parse('2026-01-01Z'))->add($yearly, 1)->create();
    $item = $sub->items()->first();
    Meteric::chooseOption($item, $value, at: CarbonImmutable::parse('2026-01-01Z'));
    Meteric::renew($sub->fresh(), CarbonImmutable::parse('2027-01-01Z'));

    $renewal = Charge::where('kind', LineKind::Option->value)->whereRaw("lower(covers) = '2027-01-01 00:00:00+00'")->sole();
    $order = Meteric::createOrder()->account(otAccount())->firstPeriod(FirstPeriodPolicy::FullPeriod)->add($yearly, 1)->chooseOption($value)->create();

    expect($item->options()->sole()->price_id)->toBe($ownYear->id)
        ->and($renewal->amount_minor)->toBe(1462)
        ->and($renewal->unit)->toBe('year')
        ->and($order->contents[0]['options'][0]['amount_minor'])->toBe(1462)
        ->and($value->toDisplay(1, $yearly))->toMatchArray(['amount_minor' => 1462, 'interval' => 'year', 'term_ratio' => null]);
});
