<?php

declare(strict_types=1);

namespace Meteric\Pricing;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Brick\Money\Money;

/**
 * Quantity tier pricing. A tier is `{ "up_to": int|null, "unit_minor": int|string }`,
 * ordered low to high, where `up_to` is the inclusive upper bound of that tier
 * and `null` means unbounded (the last tier). `unit_minor` may be a decimal
 * string such as "0.4" for a rate below one minor unit. Both shapes answer "the more you
 * buy, the cheaper" when the rates decrease.
 *
 *   Volume:    the whole quantity is priced at the tier it lands in.
 *   Graduated: each tier's slice is priced at its own rate, then summed.
 */
final class Tiers
{
    /**
     * @param  list<array{up_to:int|null,unit_minor:int|numeric-string}>  $tiers
     */
    public static function volume(array $tiers, float $quantity, string $currency): Money
    {
        $rate = self::rateFor($tiers, $quantity);

        // Multiply in BigDecimal and round once, so a fractional quantity cannot
        // drift the minor total the way native float arithmetic does.
        $minor = BigDecimal::of($rate)
            ->multipliedBy(BigDecimal::of((string) $quantity))
            ->toScale(0, RoundingMode::HALF_UP)
            ->toInt();

        return Money::ofMinor($minor, $currency);
    }

    /**
     * @param  list<array{up_to:int|null,unit_minor:int|numeric-string}>  $tiers
     */
    public static function graduated(array $tiers, float $quantity, string $currency): Money
    {
        $qty = BigDecimal::of((string) $quantity);
        $total = BigDecimal::zero();
        $prev = BigDecimal::zero();

        foreach ($tiers as $tier) {
            $unbounded = $tier['up_to'] === null;
            $bound = $unbounded ? $qty : BigDecimal::of((string) $tier['up_to']);
            $upper = $bound->isLessThan($qty) ? $bound : $qty;

            $slice = $upper->minus($prev);
            if ($slice->isPositive()) {
                $total = $total->plus($slice->multipliedBy(BigDecimal::of((string) $tier['unit_minor'])));
            }
            $prev = $bound;

            if ($unbounded || $qty->isLessThanOrEqualTo($bound)) {
                break;
            }
        }

        return Money::ofMinor($total->toScale(0, RoundingMode::HALF_UP)->toInt(), $currency);
    }

    /**
     * The per-unit rate (minor) for a quantity: the first tier whose bound covers
     * it, else the last tier.
     *
     * @param  list<array{up_to:int|null,unit_minor:int|numeric-string}>  $tiers
     */
    private static function rateFor(array $tiers, float $quantity): string
    {
        foreach ($tiers as $tier) {
            if ($tier['up_to'] === null || $quantity <= $tier['up_to']) {
                return (string) $tier['unit_minor'];
            }
        }

        return (string) (end($tiers)['unit_minor'] ?? 0);
    }
}
