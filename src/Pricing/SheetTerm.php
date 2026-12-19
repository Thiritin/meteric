<?php

declare(strict_types=1);

namespace Meteric\Pricing;

use Meteric\Models\Price;

/** One term off a `TermSheet`, with the figures its statement worked out. */
final readonly class SheetTerm
{
    /**
     * @param  int  $fullMinor  one period at quantity one
     * @param  ?int  $taxMinor  null where the resolver is not proportional
     */
    public function __construct(
        public Price $price,
        public int $fullMinor,
        public ?int $taxMinor,
        public ?int $setupTaxMinor,
    ) {}
}
