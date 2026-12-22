<?php

declare(strict_types=1);

namespace Meteric\Subscriptions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Meteric\Contracts\Clock;
use Meteric\Contracts\RenewalGate;
use Meteric\Meteric;
use Meteric\Models\BillingAccount;
use Meteric\Models\Subscription;

/**
 * The billing tick: roll up the usage of every subscription whose period has
 * ended, renew it, invoice each account it touched, write the collective
 * invoices that are due, enact due cancellations, flag past-due invoices
 * overdue and expire stale orders.
 *
 * With an account every step is limited to it, so one customer can be billed
 * on demand by the same code the schedule runs. Every step is idempotent, so a
 * scoped run followed by the tick bills nothing twice.
 */
final class BillingRun
{
    public function __construct(
        private readonly Meteric $meteric,
        private readonly Clock $clock,
        private readonly SubscriptionManager $subscriptions,
        private readonly OrderManager $orders,
    ) {}

    public function run(?BillingAccount $account = null, ?CarbonImmutable $at = null): BillingRunResult
    {
        $at ??= $this->clock->now();

        $rolled = 0;
        $renewed = 0;
        $failed = 0;
        $accountIds = [];
        $invoices = [];

        $gate = app()->bound(RenewalGate::class) ? app(RenewalGate::class) : null;

        Subscription::query()
            ->dueForRenewal($at)
            ->when($account !== null, fn ($query) => $query->where('account_id', $account->getKey()))
            ->with('items')
            ->cursor()
            ->each(function (Subscription $sub) use ($at, $gate, &$rolled, &$renewed, &$failed, &$accountIds): void {
                if ($gate !== null && ! $gate->renewsOnTick($sub)) {
                    return;
                }

                // Isolate each subscription: one that throws (bad data, driver
                // hiccup) must not abort the run and strand every later one.
                try {
                    foreach ($sub->items as $item) {
                        $item->setRelation('subscription', $sub);
                        if ($item->current_period !== null) {
                            $rolled += count($this->meteric->rollupUsage($item, $item->current_period));
                        }
                    }
                    $renewed += count($this->meteric->renew($sub, $at));
                    $accountIds[$sub->account_id] = $sub->account_id;
                } catch (\Throwable $e) {
                    $failed++;
                    Log::error('meteric:run subscription failed', [
                        'subscription_id' => $sub->id,
                        'exception' => $e->getMessage(),
                    ]);
                }
            });

        foreach ($accountIds as $id) {
            $billed = BillingAccount::find($id);
            if ($billed === null) {
                continue;
            }
            try {
                array_push($invoices, ...$this->meteric->invoiceAllPending($billed));
            } catch (\Throwable $e) {
                $failed++;
                Log::error('meteric:run invoicing failed', [
                    'account_id' => $id,
                    'exception' => $e->getMessage(),
                ]);
            }
        }

        // Collective accounts: one document a cycle for everything that accrued,
        // instead of the per-event invoice the loop above just declined to
        // write for them. Isolated per account for the same reason, and
        // idempotent per account, so an hourly tick bills each cycle once.
        $collected = 0;
        $this->meteric->dueForCollection($at)
            ->when($account !== null, fn ($query) => $query->whereKey($account->getKey()))
            ->cursor()
            ->each(function (BillingAccount $due) use ($at, &$collected, &$failed, &$invoices): void {
                try {
                    $written = $this->meteric->invoiceCollective($due, $at);
                    $collected += count($written);
                    array_push($invoices, ...$written);
                } catch (\Throwable $e) {
                    $failed++;
                    Log::error('meteric:run collective invoicing failed', [
                        'account_id' => $due->id,
                        'exception' => $e->getMessage(),
                    ]);
                }
            });

        return new BillingRunResult(
            rolled: $rolled,
            renewed: $renewed,
            invoices: $invoices,
            collected: $collected,
            canceled: $this->subscriptions->processDueCancellations($at, $account),
            overdue: $this->subscriptions->markOverdue($at, $account),
            expired: $this->orders->expireDue($at, $account),
            failed: $failed,
        );
    }
}
