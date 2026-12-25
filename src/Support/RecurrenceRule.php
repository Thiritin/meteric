<?php

declare(strict_types=1);

namespace Meteric\Support;

use Carbon\CarbonImmutable;
use Meteric\Enums\Interval;

/**
 * Stripe-style dynamic recurrence: every {count} {interval}.
 * count = null means one-off (no recurrence).
 */
final class RecurrenceRule
{
    public function __construct(
        public readonly ?Interval $interval,
        public readonly ?int $count = 1,
    ) {}

    public static function oneOff(): self
    {
        return new self(null, null);
    }

    public function isRecurring(): bool
    {
        return $this->interval !== null && $this->count !== null;
    }

    /** Period end produced by applying the rule once from $start. */
    public function nextEnd(CarbonImmutable $start): CarbonImmutable
    {
        if (! $this->isRecurring()) {
            return $start;
        }

        return $this->interval->add($start, $this->count);
    }

    public function period(CarbonImmutable $start): Period
    {
        return new Period($start, $this->nextEnd($start));
    }

    /**
     * The period following $period. A month end clamped by a short month
     * returns to its own day: 31 January to 28 February is followed by
     * 28 February to 31 March.
     */
    public function after(Period $period): Period
    {
        $end = $this->nextEnd($period->end);
        $monthly = $this->interval === Interval::Month || $this->interval === Interval::Year;

        if ($monthly && $period->end->isLastOfMonth() && $period->start->day > $period->end->day && $this->isWhole($period)) {
            $end = $end->day(min($period->start->day, $end->daysInMonth));
        }

        return new Period($period->end, $end);
    }

    /** Whether $period is one full cycle, counting a month end that a short month clamped at either side. */
    public function isWhole(Period $period): bool
    {
        return $this->isRecurring()
            && ($this->nextEnd($period->start)->equalTo($period->end) || $this->previousStart($period->end)->equalTo($period->start));
    }

    /** Whether two rules bill on the same cycle, so an amount from one is comparable with an amount from the other. */
    public function equals(self $other): bool
    {
        return $this->interval === $other->interval
            && ($this->count ?? 1) === ($other->count ?? 1);
    }

    /** Start of the cycle that ends at $end — used as the proration denominator. */
    public function previousStart(CarbonImmutable $end): CarbonImmutable
    {
        if (! $this->isRecurring()) {
            return $end;
        }

        return $this->interval->subtract($end, $this->count);
    }
}
