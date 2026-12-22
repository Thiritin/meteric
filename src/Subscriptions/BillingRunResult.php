<?php

declare(strict_types=1);

namespace Meteric\Subscriptions;

use Meteric\Models\Invoice;

/** What one billing run did. `invoices` holds every document it wrote, collective ones included. */
final readonly class BillingRunResult
{
    /** @param  list<Invoice>  $invoices */
    public function __construct(
        public int $rolled,
        public int $renewed,
        public array $invoices,
        public int $collected,
        public int $canceled,
        public int $overdue,
        public int $expired,
        public int $failed,
    ) {}
}
