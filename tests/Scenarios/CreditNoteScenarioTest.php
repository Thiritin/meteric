<?php

declare(strict_types=1);

use Brick\Money\Money;
use Ibericode\Vat\Countries;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Meteric\Contracts\TaxResolver;
use Meteric\Enums\ChargeState;
use Meteric\Enums\InvoiceState;
use Meteric\Enums\SubscriptionState;
use Meteric\Events\CreditNoteIssued;
use Meteric\Events\InvoicePaid;
use Meteric\Events\InvoiceVoided;
use Meteric\Facades\Meteric;
use Meteric\Invoicing\ManualLine;
use Meteric\Models\TaxRate;
use Meteric\Models\TaxRegistration;
use Meteric\Tax\DatabaseTaxResolver;
use Meteric\Tests\Scenarios\Story;

uses(RefreshDatabase::class);

/** Acme in Germany: Server S at 10.00 and an Extra IPv4 one-off at 2.00, both at 19%. */
function creditNoteScenarioInvoice(): array
{
    Story::at('2026-03-10 12:00');
    $acme = Story::acme('DE');
    Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 1000))->create();
    Meteric::charge($acme, Money::ofMinor(200, 'EUR'), 'Extra IPv4');

    return [$acme, Meteric::invoicePending($acme)];
}

it('credits part of an invoice at the tax it charged', function () {
    Event::fake([CreditNoteIssued::class]);
    [, $invoice] = creditNoteScenarioInvoice();

    expect([$invoice->subtotal_minor, $invoice->tax_minor, $invoice->total_minor])->toBe([1200, 190 + 38, 1428]);

    $note = Meteric::creditNote($invoice, Money::ofMinor(500, 'EUR'), 'Outage', ['ticket' => 42]);

    expect([$note->amount_minor, $note->tax_minor, $note->gross()->getMinorAmount()->toInt()])->toBe([500, 95, 595])
        ->and($note->number)->toStartWith('CN-2026-')
        ->and($note->metadata)->toBe(['ticket' => 42])
        ->and($note->lines)->toBeEmpty()
        ->and($invoice->fresh()->total_minor)->toBe(1428);
    Event::assertDispatched(CreditNoteIssued::class, fn ($e) => $e->creditNote->is($note));

    // 700 of the 1200 net is left to credit.
    expect(fn () => Meteric::creditNote($invoice, Money::ofMinor(701, 'EUR')))->toThrow(InvalidArgumentException::class);
});

it('credits lines at their own rates and refunds the gross', function () {
    app()->bind(TaxResolver::class, fn () => new DatabaseTaxResolver(new Countries, validator: null, merchantCountry: 'DE'));
    TaxRegistration::create(['country' => 'DE', 'scheme' => 'de_vat']);
    TaxRate::create(['country' => 'DE', 'category' => 'standard', 'rate' => '0.190000', 'effective_from' => '2020-01-01']);
    TaxRate::create(['country' => 'DE', 'category' => 'reduced', 'rate' => '0.070000', 'effective_from' => '2020-01-01']);

    Story::at('2026-03-10 12:00');
    $draft = Meteric::createInvoice(Story::acme('DE'));
    $server = Meteric::addManualLine($draft, new ManualLine(title: 'Server S', unitPrice: Money::ofMinor(10000, 'EUR')));
    $manual = Meteric::addManualLine($draft, new ManualLine(title: 'Printed manual', unitPrice: Money::ofMinor(2000, 'EUR'), taxCategory: 'reduced'));
    $invoice = Meteric::finalizeInvoice($draft);

    expect([$invoice->subtotal_minor, $invoice->tax_minor, $invoice->total_minor])->toBe([12000, 1900 + 140, 14040]);

    $payment = Meteric::recordPayment($invoice, Money::ofMinor(14040, 'EUR'), 'card-1');

    $note = Meteric::creditNoteLines($invoice, [
        ['invoice_line_id' => $manual->id, 'net_minor' => 2000],
        ['invoice_line_id' => $server->id, 'net_minor' => 5000, 'title' => 'Server S, half of March'],
    ], 'Returned manual, outage');

    expect($note->lines->map(fn ($l) => [$l->title, $l->net_minor, $l->tax_minor, (float) $l->tax_rate, $l->gross_minor])->all())->toBe([
        ['Printed manual', 2000, 140, 0.07, 2140],
        ['Server S, half of March', 5000, 950, 0.19, 5950],
    ])
        // The blended rate would have credited 7000 * 2040 / 12000 = 1190.
        ->and([$note->amount_minor, $note->tax_minor, $note->gross()->getMinorAmount()->toInt()])->toBe([7000, 1090, 8090]);

    $refund = Meteric::recordRefund($payment, $note->gross(), $note, 'refund-1');

    expect($refund->credit_note_id)->toBe($note->id)
        ->and($payment->fresh()->refundable()->getMinorAmount()->toInt())->toBe(14040 - 8090)
        ->and($invoice->fresh()->state)->toBe(InvoiceState::Paid)
        ->and($invoice->fresh()->paid_minor)->toBe(14040);

    // The manual is fully credited; the refund cannot exceed what came in.
    expect(fn () => Meteric::creditNoteLines($invoice, [['invoice_line_id' => $manual->id, 'net_minor' => 1]]))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => Meteric::recordRefund($payment, Money::ofMinor(5951, 'EUR')))
        ->toThrow(InvalidArgumentException::class);
});

it('voids an unpaid invoice and decides what happens to its charges', function (bool $voidCharges, ChargeState $charges, ?int $rebilled) {
    Event::fake([InvoiceVoided::class]);
    [$acme, $invoice] = creditNoteScenarioInvoice();
    $billed = $invoice->billedCharges();

    Meteric::voidInvoice($invoice, voidCharges: $voidCharges);

    expect($invoice->fresh()->state)->toBe(InvoiceState::Void)
        ->and($invoice->fresh()->number)->toStartWith('INV-2026-')
        ->and($billed->map(fn ($c) => $c->fresh()->state)->unique()->values()->all())->toBe([$charges])
        ->and(Meteric::invoicePending($acme)?->total_minor)->toBe($rebilled);
    Event::assertDispatched(InvoiceVoided::class);
})->with([
    'charges return to pending and re-bill' => [false, ChargeState::Pending, 1428],
    'charges written off with the document' => [true, ChargeState::Void, null],
]);

it('voids a draft that was never issued', function () {
    Story::at('2026-03-10 12:00');
    $draft = Meteric::createInvoice(Story::acme('DE'));
    Meteric::addLine($draft, 'Backup slot', Money::ofMinor(500, 'EUR'));

    $void = Meteric::voidInvoice($draft);

    expect($void->fresh()->state)->toBe(InvoiceState::Void)
        ->and($void->fresh()->number)->toBeNull()
        ->and(fn () => Meteric::creditNote($void, Money::ofMinor(500, 'EUR')))->toThrow(LogicException::class);
});

/** Acme in the US on Server M at 30.00: one invoice of 3000, due 2026-03-24. */
function creditNoteScenarioServerM(): array
{
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    $subscription = Meteric::subscribe()->account($acme)->add(Story::plan('Server M', 3000))->create();

    return [$subscription, Meteric::invoicePending($acme)];
}

it('settles an unpaid invoice when a credit note and a payment cover it', function () {
    Event::fake([InvoicePaid::class]);
    [$subscription, $invoice] = creditNoteScenarioServerM();

    // 3000 - 400 credited leaves 2600 owed.
    Meteric::creditNote($invoice, Money::ofMinor(400, 'EUR'), 'Outage');
    expect($invoice->fresh()->state)->toBe(InvoiceState::Open)
        ->and($invoice->fresh()->outstanding()->getMinorAmount()->toInt())->toBe(2600);

    $payment = Meteric::recordPayment($invoice, Money::ofMinor(2600, 'EUR'), 'transfer-1');
    Story::at('2026-03-25 12:00');

    expect($invoice->fresh()->state)->toBe(InvoiceState::Paid)
        ->and($invoice->fresh()->outstanding()->getMinorAmount()->toInt())->toBe(0)
        ->and($invoice->billedCharges()->map(fn ($c) => $c->fresh()->state)->unique()->values()->all())->toBe([ChargeState::Settled])
        ->and(Meteric::markOverdue())->toBe(0)
        ->and($subscription->fresh()->state)->toBe(SubscriptionState::Active);
    Event::assertDispatched(InvoicePaid::class, fn ($e) => $e->payment->is($payment));
});

it('settles an unpaid invoice credited in full', function () {
    Event::fake([InvoicePaid::class]);
    [$subscription, $invoice] = creditNoteScenarioServerM();

    $note = Meteric::creditNote($invoice, Money::ofMinor(3000, 'EUR'), 'Ordered in error');
    Story::at('2026-03-25 12:00');

    expect($invoice->fresh()->state)->toBe(InvoiceState::Paid)
        ->and($invoice->fresh()->paid_minor)->toBe(0)
        ->and(Meteric::markOverdue())->toBe(0)
        ->and($subscription->fresh()->state)->toBe(SubscriptionState::Active);
    Event::assertDispatched(InvoicePaid::class, fn ($e) => $e->payment === null && $e->creditNote->is($note));
});

it('brings a past due subscription back once nothing it billed is overdue', function () {
    [$subscription, $march] = creditNoteScenarioServerM();
    Story::at('2026-04-10 12:00');
    Meteric::renew($subscription->fresh());
    $april = Meteric::invoicePending($subscription->account);

    // March fell due on 03-24 and April on 04-24; both are overdue on 04-25.
    Story::at('2026-04-25 12:00');
    expect(Meteric::markOverdue())->toBe(2)
        ->and($subscription->fresh()->state)->toBe(SubscriptionState::PastDue);

    // March paid, April still overdue: past due stays.
    Meteric::recordPayment($march, Money::ofMinor(3000, 'EUR'));
    expect($subscription->fresh()->state)->toBe(SubscriptionState::PastDue);

    // April credited in full: nothing is overdue any more.
    Meteric::creditNote($april, Money::ofMinor(3000, 'EUR'), 'Outage');
    expect($april->fresh()->state)->toBe(InvoiceState::Paid)
        ->and($subscription->fresh()->state)->toBe(SubscriptionState::Active);
});

it('refuses to void an invoice that has a credit note', function () {
    [, $invoice] = creditNoteScenarioServerM();
    Meteric::creditNote($invoice, Money::ofMinor(400, 'EUR'), 'Outage');

    // Voiding would bill the 3000 again while the 400 note stands.
    expect(fn () => Meteric::voidInvoice($invoice->fresh()))->toThrow(LogicException::class)
        ->and($invoice->fresh()->state)->toBe(InvoiceState::Open);
});
