<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Meteric\Enums\BillingMode;
use Meteric\Enums\DiscountTarget;
use Meteric\Enums\InvoiceState;
use Meteric\Enums\OptionType;
use Meteric\Facades\Meteric;
use Meteric\Models\Invoice;
use Meteric\Models\ProductAddon;
use Meteric\Models\ProductOption;
use Meteric\Models\ProductOptionValue;
use Meteric\Models\Subscription;
use Meteric\Pricing\DiscountSpec;
use Meteric\Subscriptions\OrderBuilder;
use Meteric\Tests\Scenarios\Story;

uses(RefreshDatabase::class);

/**
 * Book a base price with options and an addon, each with its own setup fee.
 *
 * @param  array{int,int}  $base  net, setup
 * @param  list<array{int,int,int}>  $options  net, setup, quantity
 * @param  array{int,int}|null  $addon  net, setup
 */
function basketOf(OrderBuilder $order, array $base, array $options = [], ?array $addon = null, int $qty = 1, BillingMode $mode = BillingMode::InAdvance): OrderBuilder
{
    $price = Story::plan('Server', $base[0], mode: $mode, attributes: ['setup_fee_minor' => $base[1]]);
    $order->add($price, $qty);

    foreach ($options as $i => [$minor, $setup, $count]) {
        $optionPrice = Story::plan('Server', $minor, mode: $mode, attributes: ['purpose' => 'option', 'setup_fee_minor' => $setup], product: $price->product);
        $option = ProductOption::create(['product_id' => $price->product_id, 'key' => "option{$i}", 'label' => "Option {$i}", 'type' => OptionType::Quantity->value, 'min_qty' => 0, 'max_qty' => 8]);
        $order->chooseOption(ProductOptionValue::create(['option_id' => $option->id, 'value' => "option{$i}", 'label' => "Option {$i}", 'price_id' => $optionPrice->id]), $count);
    }

    if ($addon !== null) {
        $addonPrice = Story::plan('Backup', $addon[0], mode: $mode, attributes: ['setup_fee_minor' => $addon[1]]);
        $order->bookAddon(ProductAddon::create(['product_id' => $price->product_id, 'addon_product_id' => $addonPrice->product_id, 'group_key' => 'backup']));
    }

    return $order;
}

it('charges the invoice total when the cent depends on rounding each line', function (int $base, array $options, int $total) {
    Story::at('2026-03-10 12:00');

    $order = basketOf(Meteric::createOrder()->account(Story::acme('DE')), [$base, 0], array_map(fn (int $net): array => [$net, 0, 1], $options))->create();
    $invoice = Invoice::findOrFail(Meteric::payOrder($order, $order->total())->invoice_id);

    expect($order->total_minor)->toBe($total)
        ->and($order->quote_snapshot['recurring']['gross_minor'])->toBe($total)
        ->and($invoice->total_minor)->toBe($total)
        ->and($invoice->state)->toBe(InvoiceState::Paid);
})->with([
    'taxed once this would be 7.29' => [371, [171, 71], 728],
    'taxed once this would be 7.28' => [456, [156], 729],
]);

it('taxes setup fees one by one', function () {
    Story::at('2026-03-10 12:00');

    $order = basketOf(Meteric::createOrder()->account(Story::acme('DE')), [1000, 456], [[500, 156, 1]])->create();
    $invoice = Invoice::findOrFail(Meteric::payOrder($order, $order->total())->invoice_id);

    expect($order->total_minor)->toBe(1785 + 729)
        ->and($invoice->total_minor)->toBe(1785 + 729)
        ->and($invoice->state)->toBe(InvoiceState::Paid);
});

it('quotes a postpaid period at the gross its invoice carries', function () {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme('DE');

    $order = basketOf(Meteric::createOrder()->account($acme), [371, 0], [[171, 0, 1], [71, 0, 1]], mode: BillingMode::InArrears)->create();
    $sub = Subscription::findOrFail(Meteric::confirmOrder($order)->subscription_id);

    Story::at('2026-04-10 12:00');
    Meteric::renew($sub);

    expect($order->total_minor)->toBe(0)
        ->and($order->quote_snapshot['recurring']['gross_minor'])->toBe(728)
        ->and(Meteric::invoicePending($acme)->total_minor)->toBe(728);
});

it('quotes, charges and invoices the same total for any basket, and renews at the quoted gross', function (array $profile) {
    mt_srand(20261211);
    $net = fn (): int => mt_rand(1, 3000);
    $setup = fn (): int => mt_rand(0, 1) * mt_rand(1, 3000);

    for ($i = 0; $i < 10; $i++) {
        Story::at('2026-03-10 12:00');
        $acme = Story::acme(attributes: ['tax_profile' => $profile + ['merchant_country' => 'DE']]);

        $builder = Meteric::createOrder()->account($acme);
        for ($row = mt_rand(1, 2); $row > 0; $row--) {
            $options = array_map(fn (): array => [$net(), $setup(), mt_rand(1, 3)], array_fill(0, mt_rand(1, 3), null));
            basketOf($builder, [$net(), $setup()], $options, mt_rand(0, 1) === 1 ? [$net(), $setup()] : null, mt_rand(1, 3));

            if (mt_rand(0, 1) === 1) {
                $builder->discount(DiscountSpec::percent((string) mt_rand(1, 60), 'Coupon', terms: 1));
            }
            if (mt_rand(0, 1) === 1) {
                $builder->discount(DiscountSpec::fixed(mt_rand(1, 900), 'EUR', 'Setup off', DiscountTarget::Setup, terms: 1));
            }
        }

        $quote = $builder->quote();
        $order = $builder->create();
        $paid = Meteric::payOrder($order, $order->total());
        $invoice = Invoice::findOrFail($paid->invoice_id);

        expect($order->total_minor)->toBe($quote->dueNowTotal->getMinorAmount()->toInt())
            ->and($invoice->total_minor)->toBe($order->total_minor)
            ->and($invoice->tax_minor)->toBe($order->tax_minor)
            ->and($invoice->state)->toBe(InvoiceState::Paid);

        Story::at('2026-04-10 12:00');
        Meteric::renew(Subscription::findOrFail($paid->subscription_id));

        expect(Meteric::invoicePending($acme)->total_minor)->toBe($quote->recurringGross()->getMinorAmount()->toInt());
    }
})->with([
    'domestic 19%' => [['country' => 'DE']],
    'abroad 21%' => [['country' => 'NL']],
    'reverse charge' => [['country' => 'AT', 'b2b' => true, 'vat_id' => 'ATU12345678']],
    'outside the EU' => [['country' => 'US']],
]);
