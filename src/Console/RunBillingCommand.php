<?php

declare(strict_types=1);

namespace Meteric\Console;

use Illuminate\Console\Command;
use Meteric\Subscriptions\BillingRun;

/**
 * The billing tick, for every account. See BillingRun for the steps.
 *
 * Every step is idempotent (billing-period guard, overdue_at guard), so schedule
 * this on a short interval and it only acts when there is something to do.
 */
final class RunBillingCommand extends Command
{
    protected $signature = 'meteric:run';

    protected $description = 'Billing tick: roll up usage, renew, invoice, flag overdue';

    public function handle(BillingRun $run): int
    {
        $result = $run->run();
        $invoiced = count($result->invoices) - $result->collected;

        $this->info("meteric:run done: {$result->rolled} usage + {$result->renewed} renewal charge(s), {$invoiced} invoice(s), {$result->collected} collective invoice(s), {$result->canceled} canceled, {$result->overdue} newly overdue, {$result->expired} order(s) expired.");

        if ($result->failed > 0) {
            $this->warn("meteric:run: {$result->failed} subscription/account(s) failed and were skipped (see logs).");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
