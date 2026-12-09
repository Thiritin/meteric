<?php

declare(strict_types=1);

use Brick\Money\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Meteric\Enums\InvoiceState;
use Meteric\Events\AccountTransferred;
use Meteric\Exceptions\AccountNotTransferable;
use Meteric\Facades\Meteric;
use Meteric\Models\BillingAccount;
use Meteric\Models\Invoice;
use Meteric\Models\Order;
use Meteric\Models\Subscription;
use Meteric\Tests\Scenarios\Story;

uses(RefreshDatabase::class);

it('moves a duplicate account onto the surviving one and keeps billing there', function () {
    Event::fake([AccountTransferred::class]);
    Story::at('2026-03-10 12:00');
    $old = Story::acme();
    $kept = Story::acme();
    $serverS = Story::plan('Server S', 1000);
    $storage = Story::plan('Storage GB', 400);

    $sub = Meteric::subscribe()->account($old)->add($serverS)->create();
    $paid = Meteric::invoicePending($old);
    Meteric::recordPayment($paid, Money::ofMinor(1000, 'EUR'), 'psp_1');
    Meteric::charge($old, Money::ofMinor(500, 'EUR'), 'Extra IPv4 move');
    $order = Meteric::createOrder()->account($old)->add($storage, 1, label: 'vol1')->create();
    $number = $paid->number;

    $moved = Meteric::transferAccount($old, $kept);

    expect($moved)->toBe([
        'meteric_subscriptions' => 1,
        'meteric_invoices' => 1,
        'meteric_orders' => 1,
        'meteric_charges' => 2,
        'meteric_payments' => 1,
        'meteric_ledger' => 0,
    ]);

    $paid->refresh();
    expect($paid->account_id)->toBe($kept->id)
        ->and($paid->customer_id)->toBe($kept->owner_id)
        ->and($paid->number)->toBe($number)
        ->and($paid->total_minor)->toBe(1000)
        ->and($paid->state)->toBe(InvoiceState::Paid)
        ->and(Story::lines($paid))->toBe([['Server S', 'recurring', 1000]])
        ->and($sub->fresh()->customer_id)->toBe($kept->owner_id)
        ->and(Invoice::where('account_id', $old->id)->count())->toBe(0)
        ->and($old->fresh())->not->toBeNull();

    $pending = Meteric::invoicePending($kept);
    expect(Story::lines($pending))->toBe([['Extra IPv4 move', 'one_off', 500]])
        ->and($pending->total_minor)->toBe(500)
        ->and(Meteric::invoicePending($old))->toBeNull();

    $converted = Meteric::payOrder(Order::findOrFail($order->id), Money::ofMinor(400, 'EUR'));
    expect(Invoice::findOrFail($converted->invoice_id)->account_id)->toBe($kept->id)
        ->and(Subscription::findOrFail($converted->subscription_id)->account_id)->toBe($kept->id);

    Story::at('2026-04-10 12:00');
    Meteric::renew($sub->fresh());
    $renewal = Meteric::invoicePending($kept);

    expect(Story::lines($renewal))->toBe([['Server S', 'recurring', 1000]])
        ->and($renewal->total_minor)->toBe(1000)
        ->and(Invoice::where('account_id', $old->id)->count())->toBe(0);

    Event::assertDispatched(AccountTransferred::class, fn ($e) => $e->from->is($old) && $e->to->is($kept) && $e->moved === $moved);
});

it('refuses a transfer it cannot make and moves nothing', function (Closure $target) {
    Story::at('2026-03-10 12:00');
    $old = Story::acme();
    $serverS = Story::plan('Server S', 1000);
    Meteric::subscribe()->account($old)->add($serverS)->create();
    $invoice = Meteric::invoicePending($old);

    expect(fn () => Meteric::transferAccount(...$target($old)))->toThrow(AccountNotTransferable::class);

    expect($invoice->fresh()->account_id)->toBe($old->id)
        ->and(Subscription::where('account_id', $old->id)->count())->toBe(1);
})->with([
    'two currencies' => [fn (BillingAccount $old) => [$old, Story::acme(attributes: ['currency' => 'USD'])]],
    'the same account' => [fn (BillingAccount $old) => [$old, $old]],
    'an unsaved account' => [fn (BillingAccount $old) => [$old, new BillingAccount(['currency' => 'EUR'])]],
    'a payer with sub-accounts' => [function (BillingAccount $old) {
        Story::acme(attributes: ['parent_id' => $old->id]);

        return [$old, Story::acme()];
    }],
]);
