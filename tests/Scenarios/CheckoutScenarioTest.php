<?php

declare(strict_types=1);

use Brick\Money\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Meteric\Enums\BillingMode;
use Meteric\Enums\InvoiceSchedule;
use Meteric\Enums\InvoiceState;
use Meteric\Enums\LineKind;
use Meteric\Enums\OptionType;
use Meteric\Enums\OrderState;
use Meteric\Enums\SubscriptionState;
use Meteric\Events\OrderConverted;
use Meteric\Events\OrderCreated;
use Meteric\Events\OrderPaid;
use Meteric\Events\SubscriptionStarted;
use Meteric\Facades\Meteric;
use Meteric\Models\BillingAccount;
use Meteric\Models\Charge;
use Meteric\Models\Invoice;
use Meteric\Models\Payment;
use Meteric\Models\ProductAddon;
use Meteric\Models\ProductOption;
use Meteric\Models\ProductOptionValue;
use Meteric\Models\Subscription;
use Meteric\Pricing\DiscountSpec;
use Meteric\Tests\Scenarios\Story;

uses(RefreshDatabase::class);

/** Server M with a Backup slot addon and an Extra IPv4 option, priced monthly and yearly. */
function checkoutBasketCatalog(): array
{
    $monthly = Story::plan('Server M', 2000);
    $server = $monthly->product;
    $yearly = Story::plan('Server M', 20000, 'year', product: $server);

    $backup = Story::product('Backup slot');
    Story::plan('Backup slot', 300, attributes: ['setup_fee_minor' => 400], product: $backup);
    Story::plan('Backup slot', 3000, 'year', attributes: ['setup_fee_minor' => 400], product: $backup);
    $addon = ProductAddon::create(['product_id' => $server->id, 'addon_product_id' => $backup->id, 'group_key' => 'backup']);

    $ipPrice = Story::plan('Server M', 150, attributes: ['purpose' => 'option', 'setup_fee_minor' => 500], product: $server);
    $option = ProductOption::create(['product_id' => $server->id, 'key' => 'ipv4', 'label' => 'Extra IPv4', 'type' => OptionType::Quantity->value, 'min_qty' => 0, 'max_qty' => 8]);
    $ipv4 = ProductOptionValue::create(['option_id' => $option->id, 'value' => 'ipv4', 'label' => 'Extra IPv4', 'price_id' => $ipPrice->id]);

    return ['month' => $monthly, 'year' => $yearly, 'addon' => $addon, 'ipv4' => $ipv4];
}

function checkoutHostSubscription(BillingAccount $account): Subscription
{
    return Subscription::create([
        'account_id' => $account->id, 'customer_type' => $account->owner_type, 'customer_id' => $account->owner_id,
        'currency' => 'EUR', 'state' => SubscriptionState::Active, 'anchor_mode' => 'signup', 'first_period' => 'prorate_only',
    ]);
}

it('subscribes Acme to Server S and invoices the first month on the anniversary', function () {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $serverS = Story::plan('Server S', 1000);

    $sub = Meteric::subscribe()->account($acme)->add($serverS)->create();
    $invoice = Meteric::invoicePending($acme);

    expect($invoice->total_minor)->toBe(1000)
        ->and(Story::lines($invoice))->toBe([['Server S', 'recurring', 1000]])
        ->and($sub->fresh()->items->first()->current_period->end->toDateString())->toBe('2026-04-10');
});

it('orders Server S, takes payment for the frozen total and issues a paid invoice', function (string $interval, int $minor, int $setup, string $periodEnd, array $lines, int $total) {
    Event::fake([OrderCreated::class, OrderPaid::class, SubscriptionStarted::class, OrderConverted::class]);
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $serverS = Story::plan('Server S', $minor, $interval, attributes: ['setup_fee_minor' => $setup]);

    $order = Meteric::createOrder()->account($acme)->add($serverS, 1, label: 'web1', group: 'server')->create();

    expect($order->state)->toBe(OrderState::Pending)
        ->and($order->total_minor)->toBe($total)
        ->and($order->recurring_total_minor)->toBe($minor)
        ->and(Subscription::count())->toBe(0)
        ->and(Charge::count())->toBe(0);

    $paid = Meteric::payOrder($order, Money::ofMinor($total, 'EUR'), ref: 'psp_1');
    $invoice = Invoice::findOrFail($paid->invoice_id);
    $sub = Subscription::findOrFail($paid->subscription_id);

    expect($paid->state)->toBe(OrderState::Converted)
        ->and($invoice->state)->toBe(InvoiceState::Paid)
        ->and(Story::lines($invoice))->toBe($lines)
        ->and($invoice->subtotal_minor)->toBe($total)
        ->and($invoice->tax_minor)->toBe(0)
        ->and($invoice->total_minor)->toBe($total)
        ->and((int) Payment::sum('amount_minor'))->toBe($total)
        ->and($sub->state)->toBe(SubscriptionState::Active)
        ->and($sub->items->first()->current_period->end->toDateString())->toBe($periodEnd);

    // A retried payment converts nothing twice.
    Meteric::payOrder($paid, Money::ofMinor($total, 'EUR'));
    expect(Invoice::count())->toBe(1)->and(Subscription::count())->toBe(1);

    Event::assertDispatched(OrderCreated::class);
    Event::assertDispatched(OrderPaid::class, fn ($e) => $e->invoice?->is($invoice) && $e->payment !== null);
    Event::assertDispatched(SubscriptionStarted::class, fn ($e) => $e->subscription->is($sub));
    Event::assertDispatched(OrderConverted::class, 1);
})->with([
    'monthly, no setup' => ['month', 1000, 0, '2026-04-10', [['Server S - web1', 'recurring', 1000]], 1000],
    'yearly, no setup' => ['year', 10000, 0, '2027-03-10', [['Server S - web1', 'recurring', 10000]], 10000],
    'monthly with setup' => ['month', 1000, 2500, '2026-04-10', [['Server S - web1', 'recurring', 1000], ['Server S - web1', 'setup', 2500]], 1000 + 2500],
    'yearly with setup' => ['year', 10000, 2500, '2027-03-10', [['Server S - web1', 'recurring', 10000], ['Server S - web1', 'setup', 2500]], 10000 + 2500],
]);

it('orders a trial: only the setup fee is due now', function (int $setup) {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $serverS = Story::plan('Server S', 1000, attributes: ['setup_fee_minor' => $setup]);

    $order = Meteric::createOrder()->account($acme)->trialDays(14)->add($serverS, 1, label: 'web1', group: 'server')->create();
    expect($order->total_minor)->toBe($setup)
        ->and($order->recurring_total_minor)->toBe(1000);

    $converted = $setup === 0
        ? Meteric::confirmOrder($order)
        : Meteric::payOrder($order, Money::ofMinor($setup, 'EUR'));
    $sub = Subscription::findOrFail($converted->subscription_id);

    expect($sub->state)->toBe(SubscriptionState::Trialing)
        ->and($sub->trial_end->toDateString())->toBe('2026-03-24')
        ->and($sub->items->first()->current_period->end->toDateString())->toBe('2026-04-24');

    if ($setup === 0) {
        expect($converted->invoice_id)->toBeNull()->and(Invoice::count())->toBe(0);
    } else {
        expect(Story::lines(Invoice::findOrFail($converted->invoice_id)))->toBe([['Server S - web1', 'setup', 2500]]);
    }
})->with([
    'trial, no setup' => [0],
    'trial with setup' => [2500],
]);

it('quotes a basket with addon, option and discount, freezes it, and invoices the same figures', function (string $term, array $lines, int $subtotal, int $tax, int $recurring) {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme('DE');
    $catalog = checkoutBasketCatalog();

    $basket = fn () => Meteric::createOrder()->account($acme)
        ->add($catalog[$term], 1, label: 'web1', group: 'server')
        ->bookAddon($catalog['addon'])
        ->chooseOption($catalog['ipv4'], 2)
        ->discount(DiscountSpec::percent('10', 'Welcome', terms: 1));

    $quote = $basket()->quote();
    $order = $basket()->create();

    expect($quote->dueNowSubtotal->getMinorAmount()->toInt())->toBe($subtotal)
        ->and($quote->dueNowTax->getMinorAmount()->toInt())->toBe($tax)
        ->and($quote->dueNowTotal->getMinorAmount()->toInt())->toBe($subtotal + $tax)
        ->and($quote->setupTotal()->getMinorAmount()->toInt())->toBe(400 + 500)
        ->and($quote->recurringTotal->getMinorAmount()->toInt())->toBe($recurring)
        ->and($order->subtotal_minor)->toBe($subtotal)
        ->and($order->tax_minor)->toBe($tax)
        ->and($order->total_minor)->toBe($subtotal + $tax);

    $invoice = Invoice::findOrFail(Meteric::payOrder($order, $order->total())->invoice_id);
    $addonLine = $invoice->lines()->where('kind', LineKind::Addon)->firstOrFail();

    expect(Story::lines($invoice))->toBe($lines)
        ->and($addonLine->description)->toBe('Backup slot')
        ->and($invoice->subtotal_minor)->toBe($subtotal)
        ->and($invoice->tax_minor)->toBe($tax)
        ->and($invoice->total_minor)->toBe($subtotal + $tax)
        ->and($invoice->state)->toBe(InvoiceState::Paid);
})->with([
    // 2000 + 300 + 2 x 150 = 2600, less 10% = 260, plus setups 400 + 500.
    'monthly' => ['month', [
        ['Server M - web1', 'recurring', 2000],
        ['Server M - web1', 'addon', 300],
        ['Server M - web1', 'setup', 400],
        ['Server M - web1', 'option', 300],
        ['Server M - web1', 'setup', 500],
        ['Server M - web1', 'discount', -260],
    ], 2600 - 260 + 900, 616, 2600],
    // 20000 + 3000 + 2 x 150 x 12 = 26600, less 10% = 2660, plus setups 400 + 500.
    'yearly' => ['year', [
        ['Server M - web1', 'recurring', 20000],
        ['Server M - web1', 'addon', 3000],
        ['Server M - web1', 'setup', 400],
        ['Server M - web1', 'option', 3600],
        ['Server M - web1', 'setup', 500],
        ['Server M - web1', 'discount', -2660],
    ], 26600 - 2660 + 900, 4720, 26600],
]);

// A 14-day trial from Mar 10 ends Mar 24: the first month, Mar 24 to Apr 24, bills then.
it('bills the first paid period when an order trial ends', function () {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $order = Meteric::createOrder()->account($acme)->trialDays(14)->add(Story::plan('Server S', 1000), 1, label: 'web1', group: 'server')->create();
    $sub = Subscription::findOrFail(Meteric::confirmOrder($order)->subscription_id);

    Story::at('2026-03-24 12:00');
    $this->artisan('meteric:run')->assertSuccessful();
    $first = Invoice::query()->sole();
    $state = $sub->fresh()->state;

    Story::at('2026-04-24 12:00');
    $this->artisan('meteric:run')->assertSuccessful();
    $second = Invoice::query()->latest('id')->first();

    expect(Story::lines($first))->toBe([['Server S - web1', 'recurring', 1000]])
        ->and($first->lines()->first()->charge->covers->label())->toBe('2026-03-24 to 2026-04-24')
        ->and($state)->toBe(SubscriptionState::Active)
        ->and(Invoice::count())->toBe(2)
        ->and($second->lines()->first()->charge->covers->start->toDateString())->toBe('2026-04-24');
});

it('bills a postpaid order at the end of its first period, not at checkout', function () {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $serverS = Story::plan('Server S', 1000, mode: BillingMode::InArrears);

    $order = Meteric::createOrder()->account($acme)->add($serverS, 1, label: 'web1')->create();
    Meteric::confirmOrder($order);
    $atCheckout = Meteric::invoicePending($acme);

    Story::at('2026-04-10 12:00');
    $this->artisan('meteric:run')->assertSuccessful();
    $first = Invoice::query()->sole();

    expect($order->total_minor)->toBe(0)
        ->and($order->recurring_total_minor)->toBe(1000)
        ->and($atCheckout)->toBeNull()
        ->and(Story::lines($first))->toBe([['Server S - web1', 'recurring', 1000]])
        ->and($first->lines()->first()->charge->covers->start->toDateTimeString())->toBe('2026-03-10 12:00:00');
});

it('quotes a postpaid order with nothing due now and the period price with tax', function () {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme('DE');
    $serverS = Story::plan('Server S', 1000, mode: BillingMode::InArrears);

    $basket = fn () => Meteric::createOrder()->account($acme)->add($serverS, 1, label: 'web1');
    $quote = $basket()->quote();
    Meteric::confirmOrder($basket()->create());

    Story::at('2026-04-10 12:00');
    $this->artisan('meteric:run')->assertSuccessful();
    $first = Invoice::query()->sole();

    expect($quote->dueNowTotal->getMinorAmount()->toInt())->toBe(0)
        ->and($quote->recurringTotal->getMinorAmount()->toInt())->toBe(1000)
        ->and($quote->recurringTaxTotal()->getMinorAmount()->toInt())->toBe(190)
        ->and($quote->recurringGross()->getMinorAmount()->toInt())->toBe(1190)
        ->and($quote->toArray()['recurring'])->toMatchArray(['tax_minor' => 190, 'gross_minor' => 1190])
        ->and($first->total_minor)->toBe(1190);
});

it('materializes order lines onto host subscriptions and invoices them with a hand-added discount', function () {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $serverS = Story::plan('Server S', 1000, attributes: ['setup_fee_minor' => 500]);
    $storage = Story::plan('Storage GB', 400);

    $order = Meteric::createOrder()->account($acme)
        ->add($serverS, 1, label: 'web1', group: 'server')
        ->add($storage, 1, label: 'vol1', group: 'storage')
        ->create();
    expect($order->total_minor)->toBe(1000 + 500 + 400);

    $serverSub = checkoutHostSubscription($acme);
    $storageSub = checkoutHostSubscription($acme);
    $server = Meteric::materializeLine($order, 'server', $serverSub);
    $volume = Meteric::materializeLine($order, 'storage', $storageSub);

    expect(Meteric::materializeLine($order, 'server', $serverSub)->id)->toBe($server->id)
        ->and($server->current_period->end->toDateString())->toBe('2026-04-10')
        ->and($serverSub->fresh()->current_period->end->toDateString())->toBe('2026-04-10')
        ->and($volume->subscription_id)->toBe($storageSub->id)
        ->and($order->fresh()->state)->toBe(OrderState::Pending);

    $draft = Meteric::draftInvoice($acme);
    Meteric::addLine($draft, 'Loyalty', Money::ofMinor(-200, 'EUR'), kind: LineKind::Discount);
    $invoice = Meteric::finalizeInvoice($draft);

    expect(Story::lines($invoice))->toBe([
        ['Server S - web1', 'recurring', 1000],
        ['Server S - web1', 'setup', 500],
        ['Storage GB - vol1', 'recurring', 400],
        ['Loyalty', 'discount', -200],
    ])
        ->and($invoice->subtotal_minor)->toBe(1700)
        ->and($invoice->total_minor)->toBe(1700)
        ->and(Charge::where('state', 'pending')->count())->toBe(0);

    Meteric::completeOrder($order, $serverSub, ['invoice' => $invoice->number]);
    expect($order->fresh()->state)->toBe(OrderState::Converted);
});

it('renews a materialized line at the price agreed after checkout', function () {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $serverS = Story::plan('Server S', 1000);
    $order = Meteric::createOrder()->account($acme)->add($serverS, 1, label: 'web1', group: 'server')->create();

    $sub = checkoutHostSubscription($acme);
    $item = Meteric::materializeLine($order, 'server', $sub);
    $first = Meteric::invoicePending($acme);
    Meteric::overridePrice($item, 800);

    Story::at('2026-04-10 12:00');
    Meteric::renew($sub->fresh());
    $renewal = Meteric::invoicePending($acme);

    expect($first->total_minor)->toBe(1000)
        ->and(Story::lines($renewal))->toBe([['Server S - web1', 'recurring', 800]])
        ->and($renewal->total_minor)->toBe(800);
});

it('confirms an order to be paid on invoice, which issues an open invoice', function () {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $serverS = Story::plan('Server S', 1000);
    $order = Meteric::createOrder()->account($acme)->add($serverS, 1, label: 'web1')->create();

    $confirmed = Meteric::confirmOrder($order);
    $invoice = Invoice::findOrFail($confirmed->invoice_id);

    expect($confirmed->state)->toBe(OrderState::Converted)
        ->and($confirmed->paid_at)->toBeNull()
        ->and($invoice->state)->toBe(InvoiceState::Open)
        ->and($invoice->total_minor)->toBe(1000)
        ->and(Payment::count())->toBe(0);
});

it('pools a confirmed order on a collective account until the collection date', function () {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    Meteric::setInvoiceSchedule($acme, InvoiceSchedule::Collective, 1);
    $serverS = Story::plan('Server S', 1000);
    $storage = Story::plan('Storage GB', 400);

    $first = Meteric::confirmOrder(Meteric::createOrder()->account($acme->fresh())->add($serverS, 1, label: 'web1')->create());
    $second = Meteric::confirmOrder(Meteric::createOrder()->account($acme->fresh())->add($storage, 1, label: 'vol1')->create());

    expect($first->invoice_id)->toBeNull()
        ->and($second->invoice_id)->toBeNull()
        ->and(Invoice::count())->toBe(0)
        ->and((int) Charge::where('state', 'pending')->sum('amount_minor'))->toBe(1000 + 400);

    Story::at('2026-04-01 06:00');
    $invoices = Meteric::invoiceCollective($acme->fresh());

    expect($invoices)->toHaveCount(1)
        ->and(Story::lines($invoices[0]))->toBe([
            ['Server S - web1', 'recurring', 1000],
            ['Storage GB - vol1', 'recurring', 400],
        ])
        ->and($invoices[0]->total_minor)->toBe(1400);
});

it('invoices a paid order at once on a collective account, so the payment is recorded', function () {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    Meteric::setInvoiceSchedule($acme, InvoiceSchedule::Collective, 1);
    $serverS = Story::plan('Server S', 1000);

    $order = Meteric::createOrder()->account($acme->fresh())->add($serverS, 1, label: 'web1')->create();
    $paid = Meteric::payOrder($order, Money::ofMinor(1000, 'EUR'));

    expect($paid->invoice_id)->not->toBeNull()
        ->and(Invoice::findOrFail($paid->invoice_id)->state)->toBe(InvoiceState::Paid)
        ->and((int) Payment::sum('amount_minor'))->toBe(1000)
        ->and(Charge::where('state', 'pending')->count())->toBe(0);
});

it('keeps an unrelated pending charge off the invoice a paid order issues', function () {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $serverS = Story::plan('Server S', 1000);
    Meteric::charge($acme, Money::ofMinor(500, 'EUR'), 'Extra IPv4 move');

    $order = Meteric::createOrder()->account($acme)->add($serverS, 1, label: 'web1')->create();
    $invoice = Invoice::findOrFail(Meteric::payOrder($order, Money::ofMinor(1000, 'EUR'))->invoice_id);

    expect($invoice->total_minor)->toBe(1000)
        ->and($invoice->state)->toBe(InvoiceState::Paid)
        ->and(Charge::where('state', 'pending')->pluck('amount_minor')->all())->toBe([500]);
});
