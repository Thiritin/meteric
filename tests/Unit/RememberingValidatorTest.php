<?php

declare(strict_types=1);

use Ibericode\Vat\Vies\Client;
use Ibericode\Vat\Vies\ViesException;
use Meteric\Tax\RememberingValidator;

function countingVies(bool|Throwable $answer): Client
{
    return new class($answer) extends Client
    {
        public int $calls = 0;

        public function __construct(private bool|Throwable $answer) {}

        public function checkVat(string $countryCode, string $vatNumber): bool
        {
            $this->calls++;

            if ($this->answer instanceof Throwable) {
                throw $this->answer;
            }

            return $this->answer;
        }
    };
}

it('asks VIES once per id within the ttl', function () {
    $vies = countingVies(true);
    $validator = new RememberingValidator(client: $vies);

    expect($validator->validateVatNumber('NL853746333B01'))->toBeTrue()
        ->and($validator->validateVatNumber('nl853746333b01'))->toBeTrue()
        ->and($vies->calls)->toBe(1);

    $validator->validateVatNumber('ATU12345678');
    expect($vies->calls)->toBe(2);
});

it('asks again once the ttl has passed', function () {
    $vies = countingVies(false);
    $validator = new RememberingValidator(ttl: 0, client: $vies);

    $validator->validateVatNumber('NL853746333B01');
    $validator->validateVatNumber('NL853746333B01');

    expect($vies->calls)->toBe(2);
});

it('does not keep a failed call', function () {
    $vies = countingVies(new ViesException('down'));
    $validator = new RememberingValidator(client: $vies);

    foreach ([1, 2] as $_) {
        expect(fn () => $validator->validateVatNumber('NL853746333B01'))->toThrow(ViesException::class);
    }

    expect($vies->calls)->toBe(2);
});
