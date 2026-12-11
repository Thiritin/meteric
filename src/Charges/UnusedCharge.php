<?php

declare(strict_types=1);

namespace Meteric\Charges;

use Meteric\Enums\LineKind;
use Meteric\Support\Period;

/** One billed charge and the part of it that lies after an instant. */
final class UnusedCharge
{
    public function __construct(
        public readonly string $chargeId,
        public readonly string $invoiceLineId,
        public readonly string $invoiceId,
        public readonly string $originType,
        public readonly string $originId,
        public readonly LineKind $kind,
        public readonly int $billedMinor,
        public readonly int $unusedMinor,
        public readonly Period $covers,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'charge_id' => $this->chargeId,
            'invoice_line_id' => $this->invoiceLineId,
            'invoice_id' => $this->invoiceId,
            'origin_type' => $this->originType,
            'origin_id' => $this->originId,
            'kind' => $this->kind->value,
            'billed_minor' => $this->billedMinor,
            'unused_minor' => $this->unusedMinor,
        ];
    }
}
