<?php

declare(strict_types=1);

use Brick\Money\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Meteric\Enums\ChargeState;
use Meteric\Enums\InvoiceState;
use Meteric\Enums\LineKind;
use Meteric\Events\InvoicePaid;
use Meteric\Events\InvoicePartiallyPaid;
use Meteric\Events\PaymentReversed;
use Meteric\Exceptions\PaymentNotReversible;
use Meteric\Facades\Meteric;
use Meteric\Models\Invoice;
use Meteric\Tests\Scenarios\Story;

uses(RefreshDatabase::class);

/** Acme in Germany on Server S at 10.00 net: one invoice of 11.90 gross. */
function paymentScenarioInvoice(): array
{
    Story::at('2026-03-10 12:00');
    $acme = Story::acme('DE');
    Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 1000))->create();

    return [$acme, Meteric::invoicePending($acme)];
}

function paymentScenarioChargeStates(Invoice $invoice): array
{
    return $invoice->billedCharges()->map(fn ($c) => $c->fresh()->state)->unique()->values()->all();
}

it('settles an invoice paid in two instalments', function () {
    Event::fake([InvoicePaid::class, InvoicePartiallyPaid::class]);
    [, $invoice] = paymentScenarioInvoice();

    expect([$invoice->subtotal_minor, $invoice->tax_minor, $invoice->total_minor])->toBe([1000, 190, 1190]);

    Meteric::recordPayment($invoice, Money::ofMinor(500, 'EUR'), 'transfer-1');

    expect($invoice->state)->toBe(InvoiceState::PartiallyPaid)
        ->and($invoice->paid_minor)->toBe(500)
        ->and($invoice->outstanding()->getMinorAmount()->toInt())->toBe(1190 - 500)
        ->and($invoice->paid_at)->toBeNull()
        ->and(paymentScenarioChargeStates($invoice))->toBe([ChargeState::Invoiced]);
    Event::assertDispatched(InvoicePartiallyPaid::class);
    Event::assertNotDispatched(InvoicePaid::class);

    Meteric::recordPayment($invoice, Money::ofMinor(690, 'EUR'), 'transfer-2');

    expect($invoice->state)->toBe(InvoiceState::Paid)
        ->and($invoice->paid_minor)->toBe(1190)
        ->and($invoice->outstanding()->getMinorAmount()->toInt())->toBe(0)
        ->and($invoice->paid_at)->not->toBeNull()
        ->and(paymentScenarioChargeStates($invoice))->toBe([ChargeState::Settled]);
    Event::assertDispatched(InvoicePaid::class, fn ($e) => $e->invoice->is($invoice));
});

it('keeps the whole of an overpayment on the invoice', function () {
    Event::fake([InvoicePaid::class]);
    [, $invoice] = paymentScenarioInvoice();

    $payment = Meteric::recordPayment($invoice, Money::ofMinor(1500, 'EUR'), 'transfer-1');

    expect($invoice->state)->toBe(InvoiceState::Paid)
        ->and($invoice->paid_minor)->toBe(1500)
        ->and($invoice->outstanding()->getMinorAmount()->toInt())->toBe(0)
        ->and($payment->allocatedMinor())->toBe(1500);

    // The 3.10 excess goes back as a refund against the payment.
    $refund = Meteric::recordRefund($payment, Money::ofMinor(1500 - 1190, 'EUR'), reference: 'excess');

    expect($refund->amount_minor)->toBe(310)
        ->and($payment->refundable()->getMinorAmount()->toInt())->toBe(1190)
        ->and($invoice->fresh()->state)->toBe(InvoiceState::Paid);
});

it('reopens the invoice when a payment comes back', function (array $instalments, InvoiceState $after, int $paidAfter) {
    Event::fake([PaymentReversed::class]);
    [, $invoice] = paymentScenarioInvoice();

    $payments = array_map(fn ($minor) => Meteric::recordPayment($invoice, Money::ofMinor($minor, 'EUR'), "debit-{$minor}"), $instalments);

    Meteric::reversePayment($payments[0], 'AC04 account closed');

    $invoice->refresh();
    expect($invoice->state)->toBe($after)
        ->and($invoice->paid_minor)->toBe($paidAfter)
        ->and($invoice->paid_at)->toBeNull()
        ->and($invoice->outstanding()->getMinorAmount()->toInt())->toBe(1190 - $paidAfter)
        ->and($payments[0]->fresh()->isReversed())->toBeTrue()
        ->and(paymentScenarioChargeStates($invoice))->toBe([ChargeState::Invoiced]);
    Event::assertDispatched(PaymentReversed::class, fn ($e) => $e->reason === 'AC04 account closed'
        && $e->reversal->amount_minor === -$instalments[0]);

    expect(fn () => Meteric::reversePayment($payments[0], 'redelivered'))->toThrow(PaymentNotReversible::class);
})->with([
    'one debit for the whole invoice' => [[1190], InvoiceState::Open, 0],
    'first of two instalments' => [[500, 690], InvoiceState::PartiallyPaid, 690],
]);

it('bills a return fee on its own invoice and keeps the reopened claim', function () {
    [$acme, $invoice] = paymentScenarioInvoice();
    $payment = Meteric::recordPayment($invoice, Money::ofMinor(1190, 'EUR'), 'debit');
    Meteric::reversePayment($payment, 'MD06 refund request by end customer');

    Meteric::charge($acme, Money::ofMinor(300, 'EUR'), 'Return fee', kind: LineKind::OneOff);
    $fee = Meteric::invoicePending($acme);

    expect(Story::lines($fee))->toBe([['Return fee', 'one_off', 300]])
        ->and([$fee->subtotal_minor, $fee->tax_minor, $fee->total_minor])->toBe([300, 57, 357])
        ->and($invoice->fresh()->outstanding()->getMinorAmount()->toInt())->toBe(1190);

    // Money moved against it, so the claim is corrected by a credit note.
    expect(fn () => Meteric::voidInvoice($invoice->fresh()))->toThrow(LogicException::class);
});

it('reverses only what a refunded payment still holds', function () {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    Meteric::subscribe()->account($acme)->add(Story::plan('Server M', 3000))->create();
    $invoice = Meteric::invoicePending($acme);

    // Paid 3000, then 400 credited and refunded: 3000 - 400 - (3000 - 400) = 0 owed.
    $payment = Meteric::recordPayment($invoice, Money::ofMinor(3000, 'EUR'), 'card-1');
    $note = Meteric::creditNote($invoice, Money::ofMinor(400, 'EUR'), 'Outage');
    Meteric::recordRefund($payment, Money::ofMinor(400, 'EUR'), $note, 'refund-1');
    expect($invoice->fresh()->state)->toBe(InvoiceState::Paid);

    // The card is charged back: 2600 is all the payment still holds.
    expect(fn () => Meteric::reversePayment($payment, 'chargeback', Money::ofMinor(2601, 'EUR')))->toThrow(PaymentNotReversible::class);
    Meteric::reversePayment($payment, 'chargeback', Money::ofMinor(1000, 'EUR'));
    Meteric::reversePayment($payment, 'chargeback');

    // 3000 - 400 credited - (400 paid - 400 refunded) = 2600 owed again.
    $invoice->refresh();
    expect($invoice->paid_minor)->toBe(400)
        ->and($invoice->state)->toBe(InvoiceState::Open)
        ->and($invoice->outstanding()->getMinorAmount()->toInt())->toBe(2600)
        ->and($payment->fresh()->reversedMinor())->toBe(2600)
        ->and(paymentScenarioChargeStates($invoice))->toBe([ChargeState::Invoiced])
        ->and(fn () => Meteric::reversePayment($payment, 'redelivered'))->toThrow(PaymentNotReversible::class);
});
