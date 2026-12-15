<?php

declare(strict_types=1);

namespace Meteric\Invoicing;

use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;

/**
 * The tax a discount on the whole document takes off: its share of the tax
 * the lines it reduces already carry.
 *
 * Each line is taxed and rounded on its own, so a document's tax is the sum of
 * those roundings rather than its net times the rate. A discount taxed on its
 * own amount can take off a cent more than the lines carry, and one covering
 * the whole net then leaves the document below zero. Scaling the lines' tax by
 * the share of their net the discount takes cannot: the whole net takes off
 * exactly the tax there is, and a part never more than its part.
 *
 * Public so a caller that prices a discount before its invoice exists (a
 * prepaid checkout collecting the reduced total first) arrives at the same
 * figure the invoice will carry.
 */
final class DocumentDiscount
{
    /**
     * The tax each discount takes off a pool of lines at one rate, in order,
     * as negative minor units. Each reduces the pool the next is weighed
     * against; a discount above the net left takes off the tax left.
     *
     * @param  list<int>  $discounts  net amounts taken off, as positive minor units
     * @return list<int>
     */
    public static function taxes(int $netMinor, int $taxMinor, array $discounts): array
    {
        $taxes = [];

        foreach ($discounts as $discount) {
            $share = max(0, min($discount, $netMinor));
            $tax = $netMinor > 0 && $taxMinor > 0
                ? BigInteger::of($taxMinor)->multipliedBy($share)->toBigDecimal()->dividedBy($netMinor, 0, RoundingMode::HALF_UP)->toInt()
                : 0;

            $taxes[] = -$tax;
            $netMinor -= $share;
            $taxMinor -= $tax;
        }

        return $taxes;
    }
}
