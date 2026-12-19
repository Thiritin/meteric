<?php

declare(strict_types=1);

namespace Meteric\Tax;

use Brick\Money\Money;
use Meteric\Contracts\ProportionalTaxResolver;

final class NullTaxResolver implements ProportionalTaxResolver
{
    public function resolve(Money $net, TaxContext $context): TaxResult
    {
        return TaxResult::none($net->multipliedBy(0), 'No tax');
    }
}
