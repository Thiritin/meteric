<?php

declare(strict_types=1);

use Brick\Money\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Meteric\Enums\BuyerType;
use Meteric\Facades\Meteric;
use Meteric\Tests\Scenarios\Story;

uses(RefreshDatabase::class);

/** Server S at 10.00 net, invoiced to Acme under the given profile. */
function taxScenarioInvoice(array $profile, ?BuyerType $buyer = null): array
{
    Story::at('2026-03-10 12:00');
    $acme = Story::acme($profile['country'], [
        'tax_profile' => $profile + ['merchant_country' => 'DE'],
        'buyer_type' => $buyer,
    ]);
    Meteric::subscribe()->account($acme)->add(Story::plan('Server S', 1000))->create();

    return [$acme, Meteric::invoicePending($acme)];
}

it('taxes the same Server S invoice by where and who the buyer is', function (array $profile, ?BuyerType $buyer, float $rate, int $tax, string $label) {
    [$acme, $invoice] = taxScenarioInvoice($profile, $buyer);
    $line = $invoice->lines->first();

    expect([(float) $line->tax_rate, $line->amount_minor, $line->tax_minor, $line->tax_label])->toBe([$rate, 1000, $tax, $label])
        ->and([$invoice->subtotal_minor, $invoice->tax_minor, $invoice->total_minor])->toBe([1000, $tax, 1000 + $tax])
        ->and($invoice->tax_profile)->toEqual($profile + ['merchant_country' => 'DE']);

    // The account moves; the issued invoice keeps the profile it was priced under.
    $acme->update(['tax_profile' => ['country' => 'US', 'merchant_country' => 'DE']]);

    expect($invoice->fresh()->taxContext()->countryCode)->toBe($profile['country']);
})->with([
    'German consumer' => [['country' => 'DE'], BuyerType::Consumer, 0.19, 1000 * 19 / 100, 'VAT 19% (DE)'],
    'French consumer at the French rate' => [['country' => 'FR'], BuyerType::Consumer, 0.20, 1000 * 20 / 100, 'VAT 20% (FR)'],
    'German business with a VAT id' => [['country' => 'DE', 'b2b' => true, 'vat_id' => 'DE123456789'], BuyerType::Business, 0.19, 190, 'VAT 19% (DE)'],
    'Austrian business with a VAT id' => [['country' => 'AT', 'b2b' => true, 'vat_id' => 'ATU12345678'], BuyerType::Business, 0.0, 0, 'Reverse charge (Art. 196 VAT Directive)'],
    'Austrian trader without a VAT id' => [['country' => 'AT'], BuyerType::Business, 0.20, 200, 'VAT 20% (AT)'],
    'US customer' => [['country' => 'US'], null, 0.0, 0, 'Non-EU, no VAT'],
    'exempt German buyer' => [['country' => 'DE', 'tax_exempt' => true, 'tax_exempt_reason' => 'Diplomatic mission'], null, 0.0, 0, 'Diplomatic mission'],
]);

it('reverse-charges an EU business only when the host records the VAT id VIES confirmed', function (bool $valid, int $tax, string $label) {
    Http::fake(['*/check-vat-number' => Http::response([
        'countryCode' => 'AT', 'vatNumber' => 'U12345678', 'valid' => $valid, 'requestIdentifier' => 'WAPIAAAA1',
    ], 200)]);

    $check = Meteric::viesCheck('AT', 'U12345678', requester: ['countryCode' => 'DE', 'vatNumber' => '999999999']);
    $profile = ['country' => 'AT'] + ($check->valid ? ['b2b' => true, 'vat_id' => 'ATU12345678'] : []);
    [, $invoice] = taxScenarioInvoice($profile, BuyerType::Business);

    expect($check->valid)->toBe($valid)
        ->and($check->consultationNumber)->toBe('WAPIAAAA1')
        ->and([$invoice->tax_minor, $invoice->total_minor, $invoice->lines->first()->tax_label])->toBe([$tax, 1000 + $tax, $label]);
    Http::assertSentCount(1);
})->with([
    'valid VAT id' => [true, 0, 'Reverse charge (Art. 196 VAT Directive)'],
    'invalid VAT id' => [false, 200, 'VAT 20% (AT)'],
]);

it('rounds tax per line, not on the summed net', function () {
    Story::at('2026-03-10 12:00');
    $draft = Meteric::createInvoice(Story::acme('DE'));

    // 0.03 at 19% is 0.0057, which rounds to 0.01 on each of three lines; 0.09 summed would be 0.0171, so 0.02.
    foreach (['Storage GB', 'Backup slot', 'Extra IPv4'] as $title) {
        Meteric::addLine($draft, $title, Money::ofMinor(3, 'EUR'));
    }
    $invoice = Meteric::finalizeInvoice($draft);

    expect([$invoice->subtotal_minor, $invoice->tax_minor, $invoice->total_minor])->toBe([9, 3, 12]);
});
