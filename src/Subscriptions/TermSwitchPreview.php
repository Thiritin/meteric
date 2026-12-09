<?php

declare(strict_types=1);

namespace Meteric\Subscriptions;

use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Meteric\Enums\BillingMode;
use Meteric\Support\Period;

/**
 * What switchTerm() would do: the running period closed at the switch instant,
 * the period that opens on the new term, and the figures that settle between
 * them, each net of tax unless named otherwise.
 *
 * `settlement` is the running period's own share billed now: the part of an
 * in-arrears period that ran up to the switch, and whatever a renewal that is
 * due bills first, options, addons and discounts included. `usage` is the
 * metered usage up to the switch, rated but not yet billed. `unused` is what
 * Refund returns by credit note for the rest of a prepaid period, as a
 * positive figure, and Discard forfeits. `recurring` is the new period billed
 * whole, at its start when `billing` is in advance and at its end when in
 * arrears. Tax is resolved per line as the invoice resolves it.
 */
final readonly class TermSwitchPreview
{
    /** @param list<array{dimension:string,used:float,unit:?string,amount_minor:int}> $usageLines */
    public function __construct(
        public ?Period $closing,
        public Period $opening,
        public Money $unused,
        public Money $usage,
        public Money $recurring,
        public array $usageLines,
        public Money $settlement,
        public BillingMode $billing,
        public Money $nowTax,
        public Money $recurringTax,
    ) {}

    public function prepaid(): bool
    {
        return $this->billing === BillingMode::InAdvance;
    }

    /** Net billed at the switch: the settlement, the usage, and a prepaid new period. */
    public function now(): Money
    {
        $now = $this->settlement->plus($this->usage);

        return $this->prepaid() ? $now->plus($this->recurring) : $now;
    }

    public function nowGross(): Money
    {
        return $this->now()->plus($this->nowTax);
    }

    public function recurringGross(): Money
    {
        return $this->recurring->plus($this->recurringTax);
    }

    /** When the new period is invoiced: its start in advance, its end in arrears. */
    public function recurringBilledAt(): CarbonImmutable
    {
        return $this->prepaid() ? $this->opening->start : $this->opening->end;
    }

    /** Net of what the switch bills now and what Refund returns: positive is owed, negative is credit. */
    public function total(): Money
    {
        return $this->now()->minus($this->unused);
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        $minor = fn (Money $m): int => $m->getMinorAmount()->toInt();

        return [
            'closing' => $this->closing?->toArray(),
            'opening' => $this->opening->toArray(),
            'billing' => $this->billing->value,
            'settlement_minor' => $minor($this->settlement),
            'unused_minor' => $minor($this->unused),
            'usage_minor' => $minor($this->usage),
            'usage_lines' => $this->usageLines,
            'now_minor' => $minor($this->now()),
            'now_tax_minor' => $minor($this->nowTax),
            'now_gross_minor' => $minor($this->nowGross()),
            'recurring_minor' => $minor($this->recurring),
            'recurring_tax_minor' => $minor($this->recurringTax),
            'recurring_gross_minor' => $minor($this->recurringGross()),
            'recurring_billed_at' => $this->recurringBilledAt()->toIso8601String(),
            'total_minor' => $minor($this->total()),
            'currency' => $this->recurring->getCurrency()->getCurrencyCode(),
        ];
    }
}
