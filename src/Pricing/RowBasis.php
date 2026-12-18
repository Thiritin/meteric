<?php

declare(strict_types=1);

namespace Meteric\Pricing;

use Brick\Money\Money;
use Meteric\Enums\LineKind;
use Meteric\Models\Price;
use Meteric\Quoting\QuoteLine;
use Meteric\Support\Period;

/**
 * What a cart row prices to before its addons, options and discounts: the
 * part every variant of the row shares, so a batch of variants prices it once.
 */
final readonly class RowBasis
{
    public function __construct(
        public Price $price,
        public Money $full,
        public Money $dueNow,
        public LineKind $kind,
        public ?Period $covers,
        public ?Period $ongoing,
        public bool $usage,
        public bool $arrears,
        public Money $setup,
        public Money $setupTax,
        public ?Money $recurringTax,
        public string $label,
        public QuoteLine $line,
    ) {}
}
