<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Meteric\Enums\DowngradePolicy;
use Meteric\Enums\LineKind;
use Meteric\Enums\OptionType;
use Meteric\Facades\Meteric;
use Meteric\Models\BillingAccount;
use Meteric\Models\Charge;
use Meteric\Models\CreditNote;
use Meteric\Models\Price;
use Meteric\Models\Product;
use Meteric\Models\Subscription;

uses(RefreshDatabase::class);

/** @return array{BillingAccount, Subscription, Price} */
function roSetup(): array
{
    $acc = BillingAccount::create(['owner_type' => 'user', 'owner_id' => '1', 'currency' => 'EUR']);
    $product = Product::create(['type' => 'vps', 'slug' => 'ro-'.uniqid(), 'name' => 'VPS', 'pricing_model' => 'fixed']);
    $base = Price::create([
        'product_id' => $product->id, 'currency' => 'EUR', 'amount_minor' => 1000,
        'pricing_model' => 'fixed', 'interval' => 'month', 'interval_count' => 1,
    ]);
    $option = Price::create([
        'product_id' => $product->id, 'currency' => 'EUR', 'purpose' => 'option', 'amount_minor' => 300,
        'pricing_model' => 'per_unit', 'interval' => 'month', 'interval_count' => 1,
    ]);
    $sub = Meteric::subscribe()->account($acc)->at(CarbonImmutable::parse('2026-06-01Z'))->add($base, 1)->create();

    return [$acc, $sub, $option];
}

it('removes an option without a credit under Discard and stops billing it', function () {
    [, $sub, $price] = roSetup();
    $item = $sub->items()->first();
    Meteric::setOption($item, 'ram', '2048', OptionType::Quantity->value, $price, 2, CarbonImmutable::parse('2026-06-01Z'));

    Meteric::removeOption($item, 'ram', CarbonImmutable::parse('2026-06-16Z'), DowngradePolicy::Discard);
    Meteric::renew($sub->fresh(), CarbonImmutable::parse('2026-07-01Z'));

    $july = Charge::where('kind', LineKind::Option->value)->whereRaw("lower(covers) = '2026-07-01 00:00:00+00'")->count();

    expect($item->options()->count())->toBe(0)
        ->and($july)->toBe(0)
        ->and(CreditNote::count())->toBe(0)
        ->and(Charge::where('kind', LineKind::Credit->value)->count())->toBe(0);
});

it('refunds the unused part of a removed option under Refund', function () {
    [$acc, $sub, $price] = roSetup();
    $item = $sub->items()->first();
    Meteric::setOption($item, 'ram', '2048', OptionType::Quantity->value, $price, 2, CarbonImmutable::parse('2026-06-01Z'));
    $invoice = Meteric::invoicePending($acc);

    Meteric::removeOption($item, 'ram', CarbonImmutable::parse('2026-06-01Z'), DowngradePolicy::Refund);

    expect($invoice->fresh()->creditNotes()->sole()->amount_minor)->toBe(600)
        ->and($item->options()->count())->toBe(0);
});

it('throws when the option is not set', function () {
    [, $sub] = roSetup();

    Meteric::removeOption($sub->items()->first(), 'ram');
})->throws(InvalidArgumentException::class);
