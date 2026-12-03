<?php

declare(strict_types=1);

namespace Meteric\Tax;

use Ibericode\Vat\Validator;
use Ibericode\Vat\Vies\Client;

/**
 * A VAT validator that keeps each VIES answer for a few minutes.
 *
 * Tax is resolved per quote line, and a price list or option picker quotes
 * many baskets for one customer, so the same id would otherwise go to VIES once
 * per line, each a network round trip. A failed call throws and is not kept,
 * so the next line asks again.
 */
class RememberingValidator extends Validator
{
    /** @var array<string, array{0: bool, 1: int}> answer and the time it was given, per id */
    private array $answers = [];

    public function __construct(private readonly int $ttl = 600, ?Client $client = null)
    {
        parent::__construct($client);
    }

    protected function validateVatNumberExistence(string $vatNumber): bool
    {
        $id = strtoupper($vatNumber);
        $now = time();

        if (isset($this->answers[$id]) && $now - $this->answers[$id][1] < $this->ttl) {
            return $this->answers[$id][0];
        }

        $valid = parent::validateVatNumberExistence($id);
        $this->answers[$id] = [$valid, $now];

        return $valid;
    }
}
