<?php

declare(strict_types=1);

use Brick\Money\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Meteric\Enums\ChargeState;
use Meteric\Enums\InvoiceState;
use Meteric\Enums\LineKind;
use Meteric\Events\InvoiceIssued;
use Meteric\Facades\Meteric;
use Meteric\Invoicing\ManualLine;
use Meteric\Tests\Scenarios\Story;

uses(RefreshDatabase::class);

it('writes an invoice by hand line by line and issues it', function () {
    Event::fake([InvoiceIssued::class]);
    Story::at('2026-03-10 12:00');
    $draft = Meteric::createInvoice(Story::acme('DE'), 'EUR');

    // 10 GB at 9.99 gross is 99.90 gross: 83.95 net plus 15.95 VAT.
    $storage = Meteric::addManualLine($draft, new ManualLine(
        title: 'Storage GB', quantity: 10.0, unit: 'GB', unitPrice: Money::of('9.99', 'EUR'), priceIsGross: true,
    ));
    $backup = Meteric::addManualLine($draft, new ManualLine(
        title: 'Backup slot', quantity: 2.0, unitPrice: Money::of('25.00', 'EUR'), discountPercent: 10.0,
    ));
    $server = Meteric::addLine($draft, 'Server S', Money::ofMinor(1000, 'EUR'), 'March');
    Meteric::addSubLine($server, 'Extra IPv4', Money::ofMinor(200, 'EUR'));
    Meteric::addManualLine($draft, ManualLine::text('Prices per month.'));
    Meteric::addLine($draft, 'Loyalty discount', Money::ofMinor(-1000, 'EUR'), kind: LineKind::Discount);

    expect([$storage->amount_minor, $storage->tax_minor, $storage->unit_minor])->toBe([8395, 1595, 839])
        ->and([$backup->amount_minor, $backup->tax_minor, (float) $backup->metadata['discount_percent']])->toBe([4500, 855, 10.0])
        ->and($draft->fresh()->total_minor)->toBe(8395 + 4500 + 1000 + 200 - 1000 + 1595 + 855 + 190 + 38 - 190);

    Meteric::removeLine($backup);
    $invoice = Meteric::finalizeInvoice($draft->fresh());

    expect(Story::lines($invoice))->toBe([
        ['Storage GB', 'one_off', 8395],
        ['Server S', 'one_off', 1000],
        ['Extra IPv4', 'option', 200],
        ['Prices per month.', 'text', 0],
        ['Loyalty discount', 'discount', -1000],
    ])
        ->and($invoice->lines()->where('title', 'Extra IPv4')->value('parent_id'))->toBe($server->id)
        ->and([$invoice->subtotal_minor, $invoice->tax_minor, $invoice->total_minor])->toBe([8595, 1595 + 190 + 38 - 190, 10228])
        ->and($invoice->state)->toBe(InvoiceState::Open)
        ->and($invoice->number)->toStartWith('INV-2026-')
        ->and($invoice->due_at->toDateString())->toBe('2026-03-24');
    Event::assertDispatched(InvoiceIssued::class);

    expect(fn () => Meteric::addLine($invoice, 'Late line', Money::ofMinor(100, 'EUR')))->toThrow(LogicException::class);
});

it('bills a charge with its group and description on the next invoice', function () {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme('DE');

    $charge = Meteric::charge($acme, Money::ofMinor(5000, 'EUR'), 'Server setup', group: 'Services', description: 'Rack and cabling');
    expect($charge->state)->toBe(ChargeState::Pending);

    $invoice = Meteric::invoicePending($acme);
    $line = $invoice->lines->first();

    expect(Story::lines($invoice))->toBe([['Server setup', 'one_off', 5000]])
        ->and([$line->group, $line->description, $line->charge_id])->toBe(['Services', 'Rack and cabling', $charge->id])
        ->and([$invoice->subtotal_minor, $invoice->tax_minor, $invoice->total_minor])->toBe([5000, 950, 5950])
        ->and($charge->fresh()->state)->toBe(ChargeState::Invoiced)
        ->and(Meteric::invoicePending($acme))->toBeNull();
});

it('re-issues a wrong invoice from a copy without billing anything twice', function () {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme('DE');
    Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 1000))->create();
    Meteric::charge($acme, Money::ofMinor(200, 'EUR'), 'Extra IPv4');
    $source = Meteric::invoicePending($acme);

    $copy = Meteric::copyInvoice($source);
    Meteric::voidInvoice($source);
    $fixed = Meteric::finalizeInvoice($copy);

    expect($source->fresh()->state)->toBe(InvoiceState::Void)
        ->and($fixed->state)->toBe(InvoiceState::Open)
        ->and($fixed->number)->not->toBe($source->number)
        ->and(Story::lines($fixed))->toEqualCanonicalizing(Story::lines($source))
        ->and([$fixed->subtotal_minor, $fixed->tax_minor, $fixed->total_minor])->toBe([1200, 228, 1428])
        ->and($fixed->billedCharges()->pluck('state')->unique()->values()->all())->toBe([ChargeState::Invoiced])
        ->and(Meteric::invoicePending($acme))->toBeNull();

    Meteric::recordPayment($fixed, Money::ofMinor(1428, 'EUR'), 'transfer-1');

    expect($fixed->billedCharges()->pluck('state')->unique()->values()->all())->toBe([ChargeState::Settled]);
});
