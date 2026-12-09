<?php

declare(strict_types=1);

namespace Meteric\Console;

use Illuminate\Console\Command;
use Meteric\Invoicing\InvoiceManager;
use Meteric\Subscriptions\SubscriptionManager;

/**
 * Flag issued invoices past their due date as overdue and fire InvoiceOverdue /
 * SubscriptionPastDue. Schedule this; your listeners decide what to suspend.
 * An open invoice that owes nothing is settled first rather than marked.
 */
final class MarkOverdueCommand extends Command
{
    protected $signature = 'meteric:mark-overdue';

    protected $description = 'Mark past-due unpaid invoices overdue and fire the events';

    public function handle(SubscriptionManager $manager, InvoiceManager $invoices): int
    {
        $settled = $invoices->settleNothingOwed();
        if ($settled > 0) {
            $this->info("meteric:mark-overdue settled {$settled} invoice(s) owing nothing.");
        }

        $count = $manager->markOverdue();
        $this->info("meteric:mark-overdue done: {$count} overdue invoice(s).");

        return self::SUCCESS;
    }
}
