<?php

declare(strict_types=1);

namespace Meteric\Charges;

use Brick\Money\Money;
use Meteric\Support\Period;

/** The share of a change one paid period of an item carries, before discounts. Null for an item without periods. */
final readonly class WindowAmount
{
    public function __construct(
        public ?Period $covers,
        public Money $amount,
    ) {}
}
