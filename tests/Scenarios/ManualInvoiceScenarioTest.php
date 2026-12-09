<?php

declare(strict_types=1);

use Brick\Money\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Meteric\Contracts\InvoiceDraftAdjuster;
use Meteric\Enums\ChargeState;
use Meteric\Enums\InvoiceState;
use Meteric\Enums\LineKind;
use Meteric\Events\InvoiceIssued;
use Meteric\Facades\Meteric;
use Meteric\Invoicing\InvoiceManager;
use Meteric\Invoicing\ManualLine;
use Meteric\Models\BillingAccount;
use Meteric\Models\Charge;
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

it('bills the charges and keeps a discount that does not fit for the next invoice', function () {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 1000))->create();
    $goodwill = Meteric::charge($acme, Money::ofMinor(-1500, 'EUR'), 'Goodwill', kind: LineKind::Discount);
    Meteric::charge($acme, Money::ofMinor(200, 'EUR'), 'Extra IPv4');

    // 1000 + 200 = 1200 billed; the 1500 discount does not fit whole and waits.
    $march = Meteric::invoicePending($acme);

    expect(Story::lines($march))->toEqualCanonicalizing([['Server S', 'recurring', 1000], ['Extra IPv4', 'one_off', 200]])
        ->and($march->total_minor)->toBe(1200)
        ->and($goodwill->fresh()->state)->toBe(ChargeState::Pending);

    // 2000 setup less the waiting 1500 discount is 500.
    Meteric::charge($acme, Money::ofMinor(2000, 'EUR'), 'Server setup');
    $april = Meteric::invoicePending($acme);

    expect(Story::lines($april))->toBe([['Goodwill', 'discount', -1500], ['Server setup', 'one_off', 2000]])
        ->and($april->total_minor)->toBe(500);
});

it('caps a discount the adjuster adds so the invoice bills to zero', function () {
    app()->singleton(InvoiceDraftAdjuster::class, fn (): InvoiceDraftAdjuster => new class implements InvoiceDraftAdjuster
    {
        public function adjust(BillingAccount $account, string $currency, Collection $charges): iterable
        {
            return [Meteric::charge($account, Money::ofMinor(-3000, $currency), 'Goodwill', kind: LineKind::Discount)];
        }
    });
    app()->forgetInstance(InvoiceManager::class);
    app()->forgetInstance(\Meteric\Meteric::class);
    Meteric::clearResolvedInstances();

    Story::at('2026-03-10 12:00');
    $acme = Story::acme();
    Meteric::charge($acme, Money::ofMinor(1200, 'EUR'), 'Server setup');

    // 3000 off a 1200 invoice is capped at 1200.
    $invoice = Meteric::invoicePending($acme);

    expect(Story::lines($invoice))->toBe([['Server setup', 'one_off', 1200], ['Goodwill', 'discount', -1200]])
        ->and($invoice->total_minor)->toBe(0)
        ->and(Charge::query()->pending()->count())->toBe(0);
});

it('refuses a negative invoice', function () {
    Story::at('2026-03-10 12:00');
    $acme = Story::acme();

    expect(fn () => Meteric::charge($acme, Money::ofMinor(-500, 'EUR'), 'Refund'))->toThrow(InvalidArgumentException::class);

    $draft = Meteric::createInvoice($acme);
    Meteric::addLine($draft, 'Loyalty discount', Money::ofMinor(-500, 'EUR'), kind: LineKind::Discount);

    expect(fn () => Meteric::finalizeInvoice($draft->fresh()))->toThrow(LogicException::class)
        ->and($draft->fresh()->state)->toBe(InvoiceState::Draft);
});
