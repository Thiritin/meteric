<?php

declare(strict_types=1);

namespace Meteric\Tax;

use Brick\Math\RoundingMode;
use Brick\Money\Money;
use Meteric\Contracts\ProportionalTaxResolver;

final class FlatRateTaxResolver implements ProportionalTaxResolver
{
    public function __construct(private float $rate = 0.19) {}

    public function resolve(Money $net, TaxContext $context): TaxResult
    {
        if ($context->taxExempt) {
            return $context->exemption($net->multipliedBy(0));
        }

        $base = $context->taxInclusive
            ? $net->dividedBy((string) (1 + $this->rate), RoundingMode::HALF_UP)
            : $net;

        $tax = $base->multipliedBy((string) $this->rate, RoundingMode::HALF_UP);

        return new TaxResult($this->rate, $tax, sprintf('Tax %s%%', $this->rate * 100));
    }
}
