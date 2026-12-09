<?php

declare(strict_types=1);

namespace Meteric\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Meteric\Models\CreditNote;
use Meteric\Models\Invoice;
use Meteric\Models\Payment;

/**
 * An invoice has nothing left outstanding. Listen here to auto-resume services
 * that were suspended for non-payment: iterate $invoice->billedSubscriptions()
 * and resume the paused ones, then start the resource in your provisioner.
 *
 * $payment is the payment that settled it, or null when a credit note did, in
 * which case $creditNote is that note.
 */
final class InvoicePaid
{
    use Dispatchable;

    public function __construct(
        public readonly Invoice $invoice,
        public readonly ?Payment $payment,
        public readonly ?CreditNote $creditNote = null,
    ) {}
}
