<?php

declare(strict_types=1);

use Brick\Money\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Meteric\Contracts\Clock;
use Meteric\Contracts\InvoiceDriver;
use Meteric\Enums\ChargeState;
use Meteric\Enums\CreditState;
use Meteric\Enums\InvoiceState;
use Meteric\Enums\LineKind;
use Meteric\Events\InvoiceIssued;
use Meteric\Events\InvoicePaid;
use Meteric\Facades\Meteric;
use Meteric\Invoicing\CreditNoteDraft;
use Meteric\Invoicing\Drivers\DatabaseInvoiceDriver;
use Meteric\Invoicing\IssuedInvoice;
use Meteric\Invoicing\LineComposer;
use Meteric\Models\BillingAccount;
use Meteric\Models\Charge;
use Meteric\Models\CreditNote;
use Meteric\Models\Invoice;

uses(RefreshDatabase::class);

function settlementAccount(): BillingAccount
{
    return BillingAccount::create([
        'owner_type' => 'user', 'owner_id' => '1', 'currency' => 'EUR',
        'tax_profile' => ['country' => 'DE', 'merchant_country' => 'DE'],
    ]);
}

function settlementCharge(BillingAccount $account, int $amountMinor, string $desc): Charge
{
    return Charge::create([
        'account_id' => $account->id,
        'origin_type' => 'manual', 'origin_id' => (string) Str::uuid(),
        'kind' => LineKind::Recurring, 'billing_mode' => 'in_advance',
        'state' => ChargeState::Pending, 'description' => $desc,
        'quantity' => 1, 'unit_minor' => $amountMinor, 'amount_minor' => $amountMinor,
        'currency' => 'EUR', 'idempotency_key' => (string) Str::uuid(),
    ]);
}

function settlementDriver(): DatabaseInvoiceDriver
{
    $resolved = app(InvoiceDriver::class);

    return $resolved instanceof DatabaseInvoiceDriver
        ? $resolved
        : new DatabaseInvoiceDriver(app(LineComposer::class), app(Clock::class));
}

it('leaves an invoice partially paid then flips to paid on the remainder', function () {
    $account = settlementAccount();
    settlementCharge($account, 1000, 'VPS');
    $invoice = Meteric::invoicePending($account);
    $total = $invoice->total_minor;

    // First payment for less than the total.
    $first = (int) floor($total / 3);
    Meteric::recordPayment($invoice, Money::ofMinor($first, 'EUR'), 'pi_partial_1');

    $invoice->refresh();
    expect($invoice->state)->toBe(InvoiceState::PartiallyPaid)
        ->and($invoice->paid_minor)->toBe($first)
        ->and($invoice->outstanding()->getMinorAmount()->toInt())->toBe($total - $first)
        ->and($invoice->paid_at)->toBeNull();

    // Second payment clears the rest.
    Meteric::recordPayment($invoice, Money::ofMinor($total - $first, 'EUR'), 'pi_partial_2');

    $invoice->refresh();
    expect($invoice->state)->toBe(InvoiceState::Paid)
        ->and($invoice->paid_minor)->toBe($total)
        ->and($invoice->outstanding()->getMinorAmount()->toInt())->toBe(0)
        ->and($invoice->paid_at)->not->toBeNull();
});

it('issues a credit note against an issued invoice', function () {
    $account = settlementAccount();
    settlementCharge($account, 1000, 'VPS');
    $invoice = Meteric::invoicePending($account);

    $driver = settlementDriver();
    $issued = new IssuedInvoice(invoiceId: $invoice->id, number: $invoice->number);

    $result = $driver->creditNote($issued, new CreditNoteDraft(
        amount: Money::ofMinor(400, 'EUR'),
        reason: 'Goodwill',
    ));

    $note = CreditNote::findOrFail($result->creditNoteId);
    expect($note->invoice_id)->toBe($invoice->id)
        ->and($note->state)->toBe(CreditState::Issued)
        ->and($note->amount_minor)->toBe(400)
        ->and($note->amount()->getMinorAmount()->toInt())->toBe(400)
        ->and($note->reason)->toBe('Goodwill')
        ->and($note->number)->toStartWith('CN-');

    expect($invoice->creditNotes()->count())->toBe(1);
});

it('voids an open unpaid invoice', function () {
    $account = settlementAccount();
    settlementCharge($account, 1000, 'VPS');
    $invoice = Meteric::invoicePending($account);

    expect($invoice->state)->toBe(InvoiceState::Open);

    $driver = settlementDriver();
    $driver->void(new IssuedInvoice(invoiceId: $invoice->id, number: $invoice->number));

    expect(Invoice::findOrFail($invoice->id)->state)->toBe(InvoiceState::Void);
});

it('pays an invoice issued at zero without recording a payment', function () {
    Event::fake([InvoiceIssued::class, InvoicePaid::class]);
    $account = settlementAccount();
    settlementCharge($account, 1059, 'Domain');
    settlementCharge($account, -1059, 'Promo credit');

    $invoice = Meteric::invoicePending($account);

    expect($invoice->total_minor)->toBe(0)
        ->and($invoice->state)->toBe(InvoiceState::Paid)
        ->and($invoice->paid_at)->not->toBeNull()
        ->and($invoice->paid_minor)->toBe(0)
        ->and($invoice->payments()->count())->toBe(0);
    Event::assertDispatched(InvoiceIssued::class);
    Event::assertDispatched(InvoicePaid::class, fn (InvoicePaid $e) => $e->invoice->is($invoice) && $e->payment === null);
});

it('pays a draft finalized at zero and leaves a nonzero one open', function () {
    $account = settlementAccount();
    $zero = Meteric::createInvoice($account, 'EUR');
    Meteric::addLine($zero, 'Domain', Money::ofMinor(1059, 'EUR'));
    Meteric::addLine($zero, 'Promo credit', Money::ofMinor(-384, 'EUR'));
    Meteric::addLine($zero, 'Promo credit', Money::ofMinor(-675, 'EUR'));
    $owing = Meteric::createInvoice($account, 'EUR');
    Meteric::addLine($owing, 'Domain', Money::ofMinor(1059, 'EUR'));

    $zero = Meteric::finalizeInvoice($zero->refresh());
    $owing = Meteric::finalizeInvoice($owing->refresh());

    expect($zero->state)->toBe(InvoiceState::Paid)
        ->and($zero->paid_at)->not->toBeNull()
        ->and($owing->state)->toBe(InvoiceState::Open)
        ->and($owing->paid_at)->toBeNull();
});

it('settles an open zero invoice on mark-overdue, once', function () {
    $account = settlementAccount();
    settlementCharge($account, 1059, 'Domain');
    settlementCharge($account, -1059, 'Promo credit');
    $invoice = Meteric::invoicePending($account);
    $invoice->forceFill(['state' => InvoiceState::Open, 'paid_at' => null])->save();

    Event::fake([InvoicePaid::class]);
    $this->artisan('meteric:mark-overdue')->assertSuccessful();
    $this->artisan('meteric:mark-overdue')->assertSuccessful();

    expect($invoice->refresh()->state)->toBe(InvoiceState::Paid)
        ->and($invoice->paid_at)->not->toBeNull();
    Event::assertDispatchedTimes(InvoicePaid::class, 1);
});
