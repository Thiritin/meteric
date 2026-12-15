<?php

declare(strict_types=1);

use Brick\Money\Money;
use Ibericode\Vat\Countries;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Meteric\Contracts\TaxResolver;
use Meteric\Enums\LineKind;
use Meteric\Facades\Meteric;
use Meteric\Invoicing\DocumentDiscount;
use Meteric\Invoicing\ManualLine;
use Meteric\Models\BillingAccount;
use Meteric\Models\Invoice;
use Meteric\Models\TaxRate;
use Meteric\Models\TaxRegistration;
use Meteric\Tax\DatabaseTaxResolver;

uses(RefreshDatabase::class);

// Three small lines at 19% carry 2 + 2 + 3 = 7 cents of tax, where their 40
// cents of net taxed as one would carry 8.
function documentDiscountDraft(): Invoice
{
    $account = BillingAccount::create([
        'owner_type' => 'user', 'owner_id' => '1', 'currency' => 'EUR',
        'tax_profile' => ['country' => 'DE', 'merchant_country' => 'DE'],
    ]);

    foreach ([13, 13, 14] as $amount) {
        Meteric::charge($account, Money::ofMinor($amount, 'EUR'), 'Line '.$amount);
    }

    return Meteric::draftInvoice($account->refresh());
}

function discountTaxes(Invoice $invoice): array
{
    return $invoice->lines()->where('kind', LineKind::Discount->value)->orderBy('sort')->pluck('tax_minor')->all();
}

it('takes off exactly the tax the lines carry when it covers the whole net', function () {
    $draft = documentDiscountDraft();
    expect($draft->tax_minor)->toBe(7);

    Meteric::addLine($draft, 'Promo credit', Money::ofMinor(-40, 'EUR'), kind: LineKind::Discount);

    $invoice = Meteric::finalizeInvoice($draft->refresh());

    expect(discountTaxes($invoice))->toBe([-7])
        ->and($invoice->subtotal_minor)->toBe(0)
        ->and($invoice->tax_minor)->toBe(0)
        ->and($invoice->total_minor)->toBe(0);
});

it('takes off its share of the lines tax for part of the net', function () {
    $draft = documentDiscountDraft();

    Meteric::addLine($draft, 'Promo credit', Money::ofMinor(-30, 'EUR'), kind: LineKind::Discount);

    // 7 x 30 / 40 = 5.25
    expect(discountTaxes($draft->refresh()))->toBe([-5])
        ->and($draft->total_minor)->toBe(10 + 2);
});

it('weighs each discount against what the one before it left', function () {
    $draft = documentDiscountDraft();

    Meteric::addLine($draft, 'First', Money::ofMinor(-20, 'EUR'), kind: LineKind::Discount);
    Meteric::addLine($draft, 'Second', Money::ofMinor(-20, 'EUR'), kind: LineKind::Discount);

    // 7 x 20 / 40 = 3.5 takes 4; the second takes the 3 left.
    expect(discountTaxes($draft->refresh()))->toBe([-4, -3])
        ->and($draft->total_minor)->toBe(0);
});

it('retaxes the discount when a line it reduces is removed', function () {
    $draft = documentDiscountDraft();
    Meteric::addLine($draft, 'Promo credit', Money::ofMinor(-13, 'EUR'), kind: LineKind::Discount);

    Meteric::removeLine($draft->lines()->where('amount_minor', 14)->firstOrFail());

    // Lines of 13 and 13 carry 4; 4 x 13 / 26 = 2.
    expect(discountTaxes($draft->refresh()))->toBe([-2])
        ->and($draft->total_minor)->toBe(13 + 2);
});

it('reduces only the tax at its own rate on a mixed-rate document', function () {
    app()->bind(TaxResolver::class, fn () => new DatabaseTaxResolver(new Countries, validator: null, merchantCountry: 'DE'));
    TaxRegistration::create(['country' => 'DE', 'scheme' => 'de_vat']);
    TaxRate::create(['country' => 'DE', 'category' => 'standard', 'rate' => '0.190000', 'effective_from' => '2020-01-01']);
    TaxRate::create(['country' => 'DE', 'category' => 'reduced', 'rate' => '0.070000', 'effective_from' => '2020-01-01']);

    $draft = documentDiscountDraft();
    Meteric::addManualLine($draft, new ManualLine(title: 'Book', unitPrice: Money::ofMinor(1000, 'EUR'), taxCategory: 'reduced'));

    Meteric::addLine($draft, 'Promo credit', Money::ofMinor(-500, 'EUR'), kind: LineKind::Discount);

    expect(discountTaxes($draft->refresh()))->toBe([-7])
        ->and($draft->tax_minor)->toBe(70)
        ->and($draft->total_minor)->toBe(1040 - 500 + 70);
});

it('taxes a standalone discount charge the same way when the run bills it', function () {
    $account = BillingAccount::create([
        'owner_type' => 'user', 'owner_id' => '2', 'currency' => 'EUR',
        'tax_profile' => ['country' => 'DE', 'merchant_country' => 'DE'],
    ]);

    foreach ([13, 13, 14] as $amount) {
        Meteric::charge($account, Money::ofMinor($amount, 'EUR'), 'Line '.$amount);
    }
    Meteric::charge($account, Money::ofMinor(-40, 'EUR'), 'Promo credit', kind: LineKind::Discount);

    $invoice = Meteric::invoicePending($account->refresh(), force: true);

    expect($invoice)->not->toBeNull()
        ->and(discountTaxes($invoice))->toBe([-7])
        ->and($invoice->total_minor)->toBe(0);
});

it('takes off no tax from lines that carry none', function () {
    expect(DocumentDiscount::taxes(1000, 0, [400, 600]))->toBe([0, 0])
        ->and(DocumentDiscount::taxes(1000, 190, [1500]))->toBe([-190])
        ->and(DocumentDiscount::taxes(0, 0, [100]))->toBe([0]);
});
