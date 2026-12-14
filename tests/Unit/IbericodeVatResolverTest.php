<?php

declare(strict_types=1);

use Brick\Money\Money;
use Ibericode\Vat\Countries;
use Ibericode\Vat\Period;
use Ibericode\Vat\Rates;
use Ibericode\Vat\Validator;
use Meteric\Tax\IbericodeVatResolver;
use Meteric\Tax\TaxContext;

/**
 * Seed ibericode's local cache file (serialized Period[]) so Rates never hits the
 * network. Fresh mtime + long refresh interval keep it offline.
 */
function offlineRates(): Rates
{
    $path = sys_get_temp_dir().'/meteric-vat-'.uniqid().'.cache';
    $data = [
        'DE' => [new Period(new DateTimeImmutable('2020-01-01'), ['standard' => 19.0, 'reduced' => 7.0])],
        'AT' => [new Period(new DateTimeImmutable('2020-01-01'), ['standard' => 20.0])],
    ];
    file_put_contents($path, serialize($data));

    return new Rates($path, refreshInterval: 999999, client: null);
}

function resolver(bool $verify = false): IbericodeVatResolver
{
    return new IbericodeVatResolver(
        rates: offlineRates(),
        validator: new Validator,
        countries: new Countries,
        merchantCountry: 'DE',
        verifyVatId: $verify,
    );
}

it('uses the live (cached) destination rate for B2C', function () {
    $result = resolver()->resolve(Money::of('100.00', 'EUR'), new TaxContext(countryCode: 'DE'));

    expect($result->rate)->toBe(0.19)
        ->and($result->amount->getMinorAmount()->toInt())->toBe(1900);
});

it('reverse-charges cross-border B2B when id is trusted', function () {
    // verifyVatId=false trusts presence (no VIES call) — for offline testing.
    $result = resolver(verify: false)->resolve(Money::of('100.00', 'EUR'), new TaxContext(
        countryCode: 'AT', isBusiness: true, vatId: 'ATU12345678',
    ));

    expect($result->exempt)->toBeTrue()
        ->and($result->amount->getMinorAmount()->toInt())->toBe(0);
});

it('charges VAT for non-EU destinations', function () {
    $result = resolver()->resolve(Money::of('100.00', 'EUR'), new TaxContext(countryCode: 'US'));

    expect($result->exempt)->toBeTrue()
        ->and($result->amount->getMinorAmount()->toInt())->toBe(0);
});

it('resolves a reduced-rate line at the reduced rate', function () {
    $result = resolver()->resolve(Money::of('100.00', 'EUR'), new TaxContext(countryCode: 'DE', category: 'reduced'));

    expect($result->rate)->toBe(0.07)
        ->and($result->amount->getMinorAmount()->toInt())->toBe(700);
});

it('falls back to standard where the destination has no such level', function () {
    // AT carries a standard rate and nothing else in the fixture. The level
    // throws rather than answering zero, and a zero would bill a taxable supply
    // tax-free, so an undefined level is read as standard.
    $result = resolver()->resolve(Money::of('100.00', 'EUR'), new TaxContext(countryCode: 'AT', category: 'reduced'));

    expect($result->rate)->toBe(0.2);
});

it('keeps reverse charge whatever category the line names', function () {
    $result = resolver(verify: false)->resolve(Money::of('100.00', 'EUR'), new TaxContext(
        countryCode: 'AT', isBusiness: true, vatId: 'ATU12345678', category: 'reduced',
    ));

    expect($result->exempt)->toBeTrue()
        ->and($result->amount->getMinorAmount()->toInt())->toBe(0);
});

it('taxes an EU consumer at the merchant rate without OSS and at the destination rate with it', function () {
    $net = Money::of('100.00', 'EUR');

    $home = resolver()->resolve($net, new TaxContext(countryCode: 'AT', category: 'reduced', oss: false));
    $destination = resolver()->resolve($net, new TaxContext(countryCode: 'AT', oss: true));

    expect($home->rate)->toBe(0.07)
        ->and($home->label)->toBe('VAT 7% (DE)')
        ->and($destination->rate)->toBe(0.2);
});

it('keeps reverse charge and non-EU without OSS', function () {
    $net = Money::of('100.00', 'EUR');

    $b2b = resolver(verify: false)->resolve($net, new TaxContext(countryCode: 'AT', isBusiness: true, vatId: 'ATU12345678', oss: false));
    $us = resolver()->resolve($net, new TaxContext(countryCode: 'US', oss: false));

    expect($b2b->label)->toBe('Reverse charge (Art. 196 VAT Directive)')
        ->and($us->label)->toBe('Non-EU, no VAT');
});

it('falls back to the configured place of supply when the context leaves it open', function () {
    $resolver = new IbericodeVatResolver(rates: offlineRates(), validator: new Validator, oss: false, verifyVatId: false);

    expect($resolver->resolve(Money::of('100.00', 'EUR'), new TaxContext(countryCode: 'AT'))->rate)->toBe(0.19);
});
