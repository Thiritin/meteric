<?php

declare(strict_types=1);

namespace Meteric\Subscriptions;

use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterval;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Meteric\Anchoring\BillingPlan;
use Meteric\Anchoring\PeriodPlanner;
use Meteric\Anchoring\PlannedPeriod;
use Meteric\Charges\ChargeAccruer;
use Meteric\Charges\UnusedCharges;
use Meteric\Contracts\Clock;
use Meteric\Contracts\TaxResolver;
use Meteric\Enums\BillingMode;
use Meteric\Enums\ChargeReason;
use Meteric\Enums\ChargeState;
use Meteric\Enums\DiscountsOnSwitch;
use Meteric\Enums\DowngradePolicy;
use Meteric\Enums\Interval;
use Meteric\Enums\InvoiceState;
use Meteric\Enums\ItemState;
use Meteric\Enums\LateRenewal;
use Meteric\Enums\LineKind;
use Meteric\Enums\SubscriptionState;
use Meteric\Enums\UpgradePolicy;
use Meteric\Events\InvoiceOverdue;
use Meteric\Events\PlanChangeHeld;
use Meteric\Events\SubscriptionCanceled;
use Meteric\Events\SubscriptionCancellationScheduled;
use Meteric\Events\SubscriptionPastDue;
use Meteric\Events\SubscriptionPaused;
use Meteric\Events\SubscriptionReactivated;
use Meteric\Events\SubscriptionRenewed;
use Meteric\Events\SubscriptionResumed;
use Meteric\Exceptions\NotReactivatable;
use Meteric\Exceptions\PeriodNotRebasable;
use Meteric\Exceptions\TermNotPriced;
use Meteric\Exceptions\TermNotSwitchable;
use Meteric\Exceptions\WithinMinimumTerm;
use Meteric\Models\Addon;
use Meteric\Models\BillingAccount;
use Meteric\Models\BillingPeriod;
use Meteric\Models\Charge;
use Meteric\Models\Discount;
use Meteric\Models\Invoice;
use Meteric\Models\ItemOption;
use Meteric\Models\Price;
use Meteric\Models\ProductAddon;
use Meteric\Models\ProductOptionValue;
use Meteric\Models\Subscription;
use Meteric\Models\SubscriptionItem;
use Meteric\Proration\Prorator;
use Meteric\Support\Models;
use Meteric\Support\Period;
use Meteric\Support\RecurrenceRule;
use Meteric\Usage\UsageRollup;

/** Lifecycle operations on existing subscriptions: renew, change plan, cancel. */
final class SubscriptionManager
{
    public function __construct(
        private Clock $clock,
        private Prorator $prorator,
        private ChargeAccruer $accruer,
        private UsageRollup $usage,
        private UnusedRefund $refund,
        private PeriodPlanner $planner,
        private UnusedCharges $unused,
    ) {}

    /**
     * Accrue the next cycle for every due item (catches up missed periods).
     * Idempotent — the billing-period guard prevents double billing. Under
     * LateRenewal::Restart an item whose period ended before $at settles that
     * period and opens one fresh period from $at instead, its pending change
     * and discounts applied; the gap between them is never billed.
     *
     * @return list<Charge>
     */
    public function renew(Subscription $sub, ?CarbonImmutable $at = null, ?LateRenewal $late = null): array
    {
        $at ??= $this->clock->now();
        $created = [];

        // Paused/canceled subscriptions accrue nothing. past_due still bills
        // (contracts keep invoicing and get dunned).
        if (! $sub->state->isBillable()) {
            return $created;
        }

        $created = DB::transaction(function () use ($sub, $at, $late, &$created): array {
            foreach ($sub->items()->where('state', ItemState::Active->value)->get() as $item) {
                $item->setRelation('subscription', $sub);
                $created = array_merge($created, $this->endTrial($item, $at), $this->renewItem($item, $at, $late ?? LateRenewal::CatchUp));
            }

            if ($sub->state === SubscriptionState::Trialing && $sub->trial_end !== null && $sub->trial_end <= $at) {
                $sub->forceFill(['state' => SubscriptionState::Active]);
            }

            $sub->forceFill(['current_period' => $this->earliestPeriod($sub)])->save();

            return $created;
        });

        if ($created !== []) {
            SubscriptionRenewed::dispatch($sub, $created);
        }

        return $created;
    }

    /** Suspend billing: state → paused. While paused, renew() skips this subscription. */
    public function pause(Subscription $sub): Subscription
    {
        $now = $this->clock->now();
        foreach ($sub->items()->where('state', ItemState::Active->value)->get() as $item) {
            $this->accruer->settle($item, $now);
        }

        $sub->forceFill(['state' => SubscriptionState::Paused])->save();
        SubscriptionPaused::dispatch($sub);

        return $sub;
    }

    /**
     * Resume billing: state → active, with each recurring item starting a fresh
     * cycle from $at and billed now. The paused gap is forgiven (no active
     * service while paused means no charge for it), and renewals continue from
     * the new cycle. Where a paid period still runs past $at, only the part of
     * the new cycle after it is billed.
     */
    public function resume(Subscription $sub, ?CarbonImmutable $at = null): Subscription
    {
        $at ??= $this->clock->now();

        DB::transaction(function () use ($sub, $at): void {
            $sub->forceFill(['state' => SubscriptionState::Active])->save();

            foreach ($sub->items()->where('state', ItemState::Active->value)->get() as $item) {
                $item->setRelation('subscription', $sub);
                if (! $item->price->isRecurring()) {
                    continue;
                }
                $period = $item->price->recurrence()->period($at);
                $paid = $this->billedThrough($item, $period);
                $plan = match (true) {
                    $paid === null => new BillingPlan([new PlannedPeriod($period, LineKind::Recurring)], $period),
                    $paid < $period->end => new BillingPlan([new PlannedPeriod(new Period($paid, $period->end), LineKind::Prorated, prorated: true)], $period),
                    default => new BillingPlan([], $period),
                };
                $this->accruer->accrue($item, $plan);
            }

            $sub->forceFill(['current_period' => $this->earliestPeriod($sub)])->save();
        });

        SubscriptionResumed::dispatch($sub->refresh());

        return $sub;
    }

    /**
     * Mark issued invoices past their due date (unpaid) as overdue: flips covered
     * subscriptions to past_due and fires InvoiceOverdue + SubscriptionPastDue.
     * Schedule meteric:mark-overdue to run this. Returns the invoice count.
     */
    public function markOverdue(?CarbonImmutable $at = null, ?BillingAccount $account = null): int
    {
        $at ??= $this->clock->now();
        $count = 0;

        Models::query(Invoice::class)
            ->when($account !== null, fn ($query) => $query->where('account_id', $account->getKey()))
            ->whereIn('state', [InvoiceState::Open->value, InvoiceState::PartiallyPaid->value])
            ->whereNotNull('due_at')
            ->where('due_at', '<', $at)
            ->whereNull('overdue_at')   // fire once per invoice; safe to run every few minutes
            ->each(function (Invoice $invoice) use ($at, &$count): void {
                $invoice->forceFill(['overdue_at' => $at])->save();
                foreach ($invoice->billedSubscriptions() as $sub) {
                    if (in_array($sub->state, [SubscriptionState::Active, SubscriptionState::Trialing], true)) {
                        $sub->forceFill(['state' => SubscriptionState::PastDue])->save();
                    }
                    SubscriptionPastDue::dispatch($sub, $invoice);
                }
                InvoiceOverdue::dispatch($invoice);
                $count++;
            });

        return $count;
    }

    /**
     * A trial bills nothing, and the item waits on its first paid period. When
     * the trial ends that period is billed as a signup would bill it, anchor
     * and first-period policy included.
     *
     * @return list<Charge>
     */
    private function endTrial(SubscriptionItem $item, CarbonImmutable $at): array
    {
        $sub = $item->subscription;
        $start = $sub->trial_end;

        if ($sub->state !== SubscriptionState::Trialing || $start === null || $start > $at
            || ! $item->price->isRecurring() || $item->current_period === null || $item->current_period->start < $start) {
            return [];
        }

        $plan = $this->planner->plan($start, $item->price->recurrence(), $sub->anchor_mode, $sub->anchor_day, $sub->first_period);
        $created = $this->accruer->accrue($item, $plan, ChargeReason::Initial);
        $item->refresh()->setRelation('subscription', $sub);

        return $created;
    }

    /** @return list<Charge> */
    private function renewItem(SubscriptionItem $item, CarbonImmutable $at, LateRenewal $late = LateRenewal::CatchUp): array
    {
        $created = [];
        $price = $item->price;

        if (! $price->isRecurring() || $item->current_period === null) {
            return $created;
        }

        $cancelAt = $item->subscription->cancel_at;

        // Roll forward through any elapsed periods.
        while ($item->current_period->end <= $at) {
            // In arrears the period that just ran is billed now, up to a cancel inside it.
            $created = array_merge($created, $this->accruer->settle(
                $item, $cancelAt === null ? $item->current_period->end : $cancelAt->min($item->current_period->end),
            ));

            // A scheduled cancellation stops billing at its boundary: do not
            // accrue a period that starts on or after cancel_at.
            if ($cancelAt !== null && $item->current_period->end >= $cancelAt) {
                break;
            }
            // Restarted late, the item opens its period at $at; a cancellation in the gap leaves nothing to open.
            $lapsed = $late === LateRenewal::Restart && $item->current_period->end < $at;
            if ($lapsed && $cancelAt !== null && $cancelAt <= $at) {
                break;
            }
            $this->applyPendingChange($item, $lapsed ? $at : $item->current_period->end);
            $rule = $item->price->recurrence();
            $next = $lapsed ? $rule->period($at) : $rule->after($item->current_period);

            // A cancellation inside the next period bills it only up to the cancel date.
            if ($cancelAt !== null && $cancelAt < $next->end && ! $this->accruer->inArrears($item)) {
                $created = array_merge($created, $this->accruer->billPart($item, $next, new Period($next->start, $cancelAt)));
                $item->refresh()->setRelation('price', $item->price);

                break;
            }

            $plan = new BillingPlan([new PlannedPeriod($next, LineKind::Recurring)], $next);
            $created = array_merge($created, $this->accruer->accrue($item, $plan));
            $item->refresh()->setRelation('price', $item->price);
        }

        return $created;
    }

    /** A plan change scheduled for period end is applied at the boundary $start, where the new price's first period opens. */
    private function applyPendingChange(SubscriptionItem $item, CarbonImmutable $start): void
    {
        $change = $item->pending_change;
        if (! $change || empty($change['price_id'])) {
            return;
        }

        // A deferred change landing: the item moves onto another price, so a
        // bespoke amount set against the old one goes with it. See
        // `SubscriptionItem::getPriceAttribute()`.
        $price = Models::query(Price::class)->findOrFail($change['price_id']);
        try {
            $extras = $this->storedOverrides($this->extrasOnTerm($item, $price), $change['extras'] ?? []);
        } catch (TermNotPriced $e) {
            PlanChangeHeld::dispatch($item, $e);

            return;
        }

        $item->forceFill([
            ...$price->placement(),
            'product_id' => $price->product_id,
            'pending_change' => null,
            // A recommitment replaces the term agreed at signup with the new price's, counted from here.
            ...(($change['recommit'] ?? false) ? [
                'minimum_term_periods' => $price->minimumTerm() ?: null,
                'committed_until' => $price->minimumTermEnd($start),
            ] : []),
        ])->save();
        $this->moveExtras($item, $extras);
        $item->load(['price', 'priceOverride']);

        if (($change['discounts'] ?? null) === DiscountsOnSwitch::End->value) {
            $this->endDiscounts($item);
        }
    }

    /**
     * The price each booked addon and option of $item bills on $term, resolved
     * as an order of that term would: a catalog addon through its ProductAddon
     * row, a catalog option through its value's term price and fallback. Empty
     * when $term recurs as the item's price does. A relative addon follows the
     * base, and an addon or option off the catalog keeps its price. $priced
     * maps each catalog price found to the price billed, an override of it.
     *
     * @param  (\Closure(Price): Price)|null  $priced
     * @return array{addons: array<int|string, Price>, options: array<int|string, Price>}
     *
     * @throws TermNotPriced when one of them has no price on $term
     */
    private function extrasOnTerm(SubscriptionItem $item, Price $term, ?\Closure $priced = null): array
    {
        $extras = ['addons' => [], 'options' => []];
        if (! $item->price->isRecurring() || ! $term->isRecurring() || $item->price->recurrence()->equals($term->recurrence())) {
            return $extras;
        }

        $unpriced = [];
        foreach ($item->addons()->where('state', ItemState::Active->value)->with(['price', 'priceOverride', 'product'])->get() as $addon) {
            // Its remaining periods were agreed on the current term.
            if ($addon->periodsLeft() > 0) {
                $unpriced[] = $addon->product->name;

                continue;
            }
            $row = Models::query(ProductAddon::class)->where('product_id', $term->product_id)->where('addon_product_id', $addon->product_id)->first();
            if ($row === null || $addon->price->isRelative()) {
                continue;
            }
            $price = $row->priceFor($term);
            $price === null ? $unpriced[] = $addon->product->name : $extras['addons'][$addon->id] = $price;
        }

        foreach ($item->options()->whereNotNull('price_id')->get() as $option) {
            $value = Models::query(ProductOptionValue::class)
                ->where('value', $option->value)
                ->whereHas('option', fn ($q) => $q->where('product_id', $term->product_id)->where('key', $option->key))
                ->first();
            if ($value === null) {
                continue;
            }
            $price = $value->priceFor($term);
            $price === null ? $unpriced[] = $option->label ?? $option->key : $extras['options'][$option->id] = $price;
        }

        if ($unpriced !== []) {
            throw new TermNotPriced('No price on price '.$term->id."'s term for: ".implode(', ', $unpriced).'.', $unpriced);
        }

        if ($priced !== null) {
            $extras = array_map(fn (array $prices): array => array_map($priced, $prices), $extras);
        }

        return $extras;
    }

    /** @return list<string> names of the addons and options on $item without a price on $term's term */
    public function unpricedOnTerm(SubscriptionItem $item, Price $term): array
    {
        try {
            $this->extrasOnTerm($item, $term);

            return [];
        } catch (TermNotPriced $e) {
            return $e->unpriced();
        }
    }

    /**
     * $read's result with $item's addons and options priced on $term's term,
     * as a term change onto it would leave them, then rolled back.
     *
     * @template T
     *
     * @param  \Closure(): T  $read
     * @return T
     *
     * @throws TermNotPriced when one of them has no price on $term
     */
    public function withExtrasOnTerm(SubscriptionItem $item, Price $term, \Closure $read, ?\Closure $priced = null): mixed
    {
        return $this->onExtras($item, $this->extrasOnTerm($item, $term, $priced), $read);
    }

    /**
     * An extra that moves to another price drops its override, as the item
     * does, unless $extras carries a new one.
     *
     * @param  array{addons: array<int|string, Price>, options: array<int|string, Price>}  $extras
     */
    private function moveExtras(SubscriptionItem $item, array $extras): void
    {
        foreach ($extras['addons'] as $id => $price) {
            Models::query(Addon::class)->whereKey($id)->where('price_id', '!=', $price->catalogId())->update($price->placement());
        }
        foreach ($extras['options'] as $id => $price) {
            Models::query(ItemOption::class)->whereKey($id)->where('price_id', '!=', $price->catalogId())->update($price->placement());
        }
        $item->unsetRelation('options');
    }

    /**
     * $read's result with $extras in place, then rolled back.
     *
     * @template T
     *
     * @param  array{addons: array<int|string, Price>, options: array<int|string, Price>}  $extras
     * @param  \Closure(): T  $read
     * @return T
     */
    private function onExtras(SubscriptionItem $item, array $extras, \Closure $read): mixed
    {
        if ($extras['addons'] === [] && $extras['options'] === []) {
            return $read();
        }

        DB::beginTransaction();
        try {
            $this->moveExtras($item, $extras);

            return $read();
        } finally {
            DB::rollBack();
            $item->unsetRelation('options');
        }
    }

    /** Cancel every discount still running on $item. */
    private function endDiscounts(SubscriptionItem $item): void
    {
        Models::query(Discount::class)->where('item_id', $item->id)->active()->get()->each->cancel();
    }

    /**
     * Switch an item's plan. Direction is detected by price. Each direction takes
     * a policy ($upgrade / $downgrade overrides the product default):
     *
     *  Upgrade   prorate: charge the difference for the rest of the cycle (default).
     *            defer: swap at the next renewal, keep the current plan until then.
     *            discard: swap now and charge nothing for the rest of the cycle.
     *  Downgrade defer: keep the tier until the period ends, then renew lower.
     *            discard: swap now, unused value forfeited. refund: swap now and
     *            issue a credit note for the unused value (a host listener moves the money).
     *
     * In-arrears (usage/postpaid) items ignore the policies: a change is rate-forward,
     * unless it recommits, which always waits for the renewal.
     * A price on another cycle is taken only when the change waits: under Defer it
     * is queued and the renewal opens the next period on the new term, prepaid or
     * postpaid. Any other policy is refused, since that is switchTerm(). A renewal that
     * is due runs first, so the change is prorated from $at inside the period
     * it happens in. An immediate change drops a deferred one still queued.
     * $discounts End on a deferred term switch cancels the item's discounts
     * when the change lands, so the new term opens without them.
     * $recommit replaces the item's minimum term with the new price's, counted
     * from the renewal the change lands at. It needs a deferred change, and it
     * lets a cheaper plan inside the term through when the new term ends no
     * earlier than the current one.
     * An override price (`Price::override()`) as $newPrice is prorated and
     * billed at its own amount, and the item keeps it after the change.
     */
    public function changePlan(SubscriptionItem $item, Price $newPrice, ?DowngradePolicy $downgrade = null, ?UpgradePolicy $upgrade = null, ?CarbonImmutable $at = null, ?DiscountsOnSwitch $discounts = null, bool $recommit = false, ?\Closure $extraPrice = null): SubscriptionItem
    {
        $at ??= $this->clock->now();

        $otherCycle = $item->price->isRecurring() && $newPrice->isRecurring() && ! $item->price->recurrence()->equals($newPrice->recurrence());
        $defers = $this->defers($item, $newPrice, $downgrade, $upgrade);

        if ($otherCycle && ! $defers) {
            throw new \InvalidArgumentException("Price {$newPrice->id} bills on another cycle than item {$item->id}; switch the term with switchTerm().");
        }

        if ($recommit && ! $defers) {
            throw new \InvalidArgumentException("A recommitment to price {$newPrice->id} starts at the renewal; defer the change.");
        }

        $item = $this->catchUp($item, $at);

        // Postpaid / usage items have no prepaid value to prorate, credit, or
        // refund. A change is rate-forward: swap the price, the rest of the cycle
        // bills at the new rate. Proration policies apply only to prepaid items.
        // A recommitment is the exception: a term counted from the renewal
        // waits for it, so the change is queued as on a prepaid item.
        if ($item->billingMode() === BillingMode::InArrears && ! $otherCycle && ! $recommit) {
            return DB::transaction(function () use ($item, $newPrice, $at): SubscriptionItem {
                // The old price bills what it delivered; the new one runs on from $at.
                $this->accruer->settle($item, $at, ChargeReason::Change);

                // The override belongs to the price it was set against, so moving
                // to another price drops it rather than carrying a bespoke amount
                // onto a plan nobody agreed it for.
                $item->forceFill([
                    ...$newPrice->placement(),
                    'product_id' => $newPrice->product_id,
                    'pending_change' => null,
                ])->save();
                $item->refresh();

                // Onto a prepaid price, the rest of the period is due now.
                $period = $item->current_period;
                if ($item->billingMode() === BillingMode::InAdvance && $period !== null && $at->lessThan($period->end)) {
                    $rest = new Period($at->max($period->start), $period->end);
                    $this->accruer->accrue($item, new BillingPlan([new PlannedPeriod($rest, LineKind::Prorated, prorated: true)], $period), ChargeReason::Change);
                }

                return $item->refresh();
            });
        }

        $qty = (float) $item->quantity;
        $oldFull = $item->price->amountFor($qty);
        $newFull = $newPrice->amountFor($qty);

        // A cheaper plan inside the term settles part of the commitment away,
        // which is the cancellation the term forbids. A more expensive one and
        // an equal one both stand, and neither restarts the term.
        if ($newFull->isLessThan($oldFull) && $item->committed_until !== null && $at->lessThan($item->committed_until)
            && ! ($recommit && $this->recommitsPast($item, $newPrice))) {
            throw new WithinMinimumTerm(
                "Item {$item->id} is committed to {$item->committed_until->toDateString()}; a cheaper plan cannot be taken before then.",
                $item->committed_until,
            );
        }

        if ($otherCycle) {
            return $this->deferChange($item, $newPrice, $discounts, $recommit, $extraPrice);
        }

        if ($newFull->isGreaterThan($oldFull)) {
            return match ($upgrade ?? UpgradePolicy::Prorate) {
                UpgradePolicy::Defer => $this->deferChange($item, $newPrice, recommit: $recommit, extraPrice: $extraPrice),
                UpgradePolicy::Prorate => $this->prorateChange($item, $newPrice, $at),
                UpgradePolicy::Discard => $this->switchNow($item, $newPrice, $at),
            };
        }

        return match ($downgrade ?? $item->product?->downgradePolicy() ?? DowngradePolicy::Defer) {
            DowngradePolicy::Defer => $this->deferChange($item, $newPrice, recommit: $recommit, extraPrice: $extraPrice),
            DowngradePolicy::Refund => $this->refundDowngrade($item, $newPrice, $at),
            DowngradePolicy::Discard => $this->switchNow($item, $newPrice, $at),
        };
    }

    /**
     * Refund downgrade: swap now and issue line-level credit notes for the net
     * of the rest of the cycle, the unused old value less the cheaper plan's
     * remainder, against the invoices that billed the current period (a
     * refund document; a host listener moves the money). See UnusedRefund for
     * the discount share and the cap. Nothing invoiced, or nothing left to
     * credit, swaps with no note.
     */
    private function refundDowngrade(SubscriptionItem $item, Price $newPrice, CarbonImmutable $at): SubscriptionItem
    {
        return DB::transaction(function () use ($item, $newPrice, $at): SubscriptionItem {
            $sub = $item->subscription;
            $period = $item->current_period;
            $qty = (float) $item->quantity;

            if ($period !== null) {
                $net = $this->prorator->swap($period, $at, $item->price->amountFor($qty), $newPrice->amountFor($qty));

                if ($net->isNegative()) {
                    $this->refund->issue($item, $net->abs(), 'Downgrade to '.($newPrice->product->name ?? 'plan'));
                }
            }

            $this->movePrice($item, $newPrice);

            return $item->refresh();
        });
    }

    /** Drop a queued change; the item renews on the price it is on. */
    public function cancelPendingChange(SubscriptionItem $item): SubscriptionItem
    {
        $item->forceFill(['pending_change' => null])->save();

        return $item;
    }

    /** Whether the policy the change's direction reads is Defer. */
    private function defers(SubscriptionItem $item, Price $newPrice, ?DowngradePolicy $downgrade, ?UpgradePolicy $upgrade): bool
    {
        $qty = (float) $item->quantity;

        return $newPrice->amountFor($qty)->isGreaterThan($item->price->amountFor($qty))
            ? ($upgrade ?? UpgradePolicy::Prorate) === UpgradePolicy::Defer
            : ($downgrade ?? $item->product?->downgradePolicy() ?? DowngradePolicy::Defer) === DowngradePolicy::Defer;
    }

    /** Queue the swap for the next renewal boundary; no money moves mid-cycle. */
    private function deferChange(SubscriptionItem $item, Price $newPrice, ?DiscountsOnSwitch $discounts = null, bool $recommit = false, ?\Closure $extraPrice = null): SubscriptionItem
    {
        $overrides = $this->overrideIds($this->extrasOnTerm($item, $newPrice, $extraPrice));
        $newPrice->placement();

        // An override's own id, so the change lands on it.
        $item->forceFill(['pending_change' => [
            'price_id' => $newPrice->id,
            'apply_at' => $item->current_period?->end?->toIso8601String(),
            ...($discounts === DiscountsOnSwitch::End ? ['discounts' => $discounts->value] : []),
            ...($recommit ? ['recommit' => true] : []),
            ...($overrides !== [] ? ['extras' => $overrides] : []),
        ]])->save();

        return $item;
    }

    /**
     * The saved override id of each extra in $extras that moves onto one.
     *
     * @param  array{addons: array<int|string, Price>, options: array<int|string, Price>}  $extras
     * @return array<string, array<int|string, string>>
     */
    private function overrideIds(array $extras): array
    {
        $ids = [];
        foreach ($extras as $kind => $prices) {
            foreach ($prices as $id => $price) {
                if ($price->isOverride()) {
                    $ids[$kind][$id] = $price->placement()['price_override_id'];
                }
            }
        }

        return $ids;
    }

    /**
     * $extras with the overrides a deferred change stored put back, each only
     * while it still overrides the catalog price the extra moves onto.
     *
     * @param  array{addons: array<int|string, Price>, options: array<int|string, Price>}  $extras
     * @param  array<string, array<int|string, string>>  $stored
     * @return array{addons: array<int|string, Price>, options: array<int|string, Price>}
     */
    private function storedOverrides(array $extras, array $stored): array
    {
        foreach ($stored as $kind => $ids) {
            foreach ($ids as $id => $overrideId) {
                $override = Models::query(Price::class)->find($overrideId);
                if ($override !== null && isset($extras[$kind][$id]) && $extras[$kind][$id]->id === $override->catalogId()) {
                    $extras[$kind][$id] = $override;
                }
            }
        }

        return $extras;
    }

    /** Whether $newPrice's term, started at the next renewal, runs at least as long as the item's commitment. */
    private function recommitsPast(SubscriptionItem $item, Price $newPrice): bool
    {
        $end = $item->current_period === null ? null : $newPrice->minimumTermEnd($item->current_period->end);

        return $end !== null && $end->greaterThanOrEqualTo($item->committed_until);
    }

    /**
     * Prorate upgrade: one line per paid period for the difference over the rest of it.
     * An unused-old credit beside a prorated-new charge puts a negative line on
     * the invoice for money nobody gets back, and rounds twice.
     */
    private function prorateChange(SubscriptionItem $item, Price $newPrice, CarbonImmutable $at): SubscriptionItem
    {
        return DB::transaction(function () use ($item, $newPrice, $at): SubscriptionItem {
            $qty = (float) $item->quantity;
            $delta = $newPrice->amountFor($qty)->minus($item->price->amountFor($qty));

            if ($item->current_period !== null) {
                foreach ($this->accruer->changeWindows($item, $delta, $at) as $window) {
                    $this->prorationCharge($item, $window->amount, 'Upgrade '.($newPrice->product->name ?? 'plan'), $window->covers, $at);
                }
            }

            $this->movePrice($item, $newPrice);

            return $item->refresh();
        });
    }

    /**
     * Swap the plan immediately and bill nothing, in either direction:
     * downwards the unused value is forfeited, upwards the better plan is free
     * until the next renewal bills it in full.
     */
    private function switchNow(SubscriptionItem $item, Price $newPrice, CarbonImmutable $at): SubscriptionItem
    {
        return DB::transaction(function () use ($item, $newPrice, $at): SubscriptionItem {
            $this->unused->discard($item, 'subscription_item', $item->id, $newPrice->amountFor((float) $item->quantity), $at);
            $this->movePrice($item, $newPrice);

            return $item->refresh();
        });
    }

    /**
     * Put the item on $newPrice now. The override belongs to the price it was
     * set against, so it is dropped rather than carried onto a plan nobody
     * agreed it for, unless $newPrice is an override of its own, and a
     * deferred change still queued is superseded.
     */
    private function movePrice(SubscriptionItem $item, Price $newPrice): void
    {
        $item->forceFill([
            ...$newPrice->placement(),
            'product_id' => $newPrice->product_id,
            'pending_change' => null,
        ])->save();
    }

    /** A renewal that is due runs before a change at $at, so the change lands in its own period. */
    private function catchUp(SubscriptionItem $item, CarbonImmutable $at): SubscriptionItem
    {
        if ($item->current_period === null || $item->current_period->end > $at) {
            return $item;
        }

        // As meteric:run does, the elapsed period's usage is billed with it.
        $this->usage->rollup($item, $item->current_period);
        $this->renew($item->subscription, $at);

        return $item->refresh();
    }

    /**
     * Cancel a subscription. $at is `now` (immediate), `period_end` (the current
     * cycle's end), or a specific CarbonImmutable boundary date (e.g. a later term
     * end). Scheduled cancellations honour the minimum term the items were sold
     * on and the notice window their prices ask: a boundary before `committedUntil()`
     * throws WithinMinimumTerm, one within `cancel_notice_days` of now throws
     * InvalidArgumentException. The notice is the capped one where the account
     * is a consumer and `consumer_notice_cap` is configured, measured against
     * the boundary being cancelled to, so `cancel()` accepts exactly the dates
     * `cancellationOptions()` offered. `now` honours neither. Scheduled cancellations
     * are enacted by processDueCancellations() (run via meteric:run); billing
     * stops at the boundary. No automatic refund.
     */
    /**
     * @param  array<string,mixed>  $meta  optional cancellation data (e.g. a reason), stored on the subscription metadata
     */
    public function cancel(Subscription $sub, string|CarbonImmutable $at = 'period_end', ?CarbonImmutable $when = null, array $meta = []): Subscription
    {
        $when ??= $this->clock->now();
        $metadata = $this->withCancellationMeta($sub, $meta);

        if ($at === 'now') {
            $sub = DB::transaction(function () use ($sub, $when, $metadata): Subscription {
                // Usage consumed in the running window is billed, not forgiven.
                foreach ($sub->items()->where('state', ItemState::Active->value)->get() as $item) {
                    $period = $item->current_period;
                    if ($period !== null && $period->start->lessThan($when)) {
                        $this->usage->rollup($item, new Period($period->start, $when->min($period->end)));
                    }
                    $this->accruer->settle($item, $when, closes: true);
                }
                $sub->items()->update(['state' => ItemState::Canceled->value, 'ends_at' => $when]);
                $sub->forceFill(['state' => SubscriptionState::Canceled, 'canceled_at' => $when, 'metadata' => $metadata])->save();

                return $sub->refresh();
            });

            SubscriptionCanceled::dispatch($sub);

            return $sub;
        }

        $target = $at instanceof CarbonImmutable ? $at : ($sub->current_period?->end ?? $when);

        // The term first, because it names a later date than the notice window
        // would and is the answer the customer needs. `now` never reaches here:
        // an immediate cancellation is the provider's, and terminating for
        // non-payment inside a term has to stay possible.
        //
        // The day the term ends, not the instant: signup was at some time of
        // day and a caller cancelling to a date means midnight, so an instant
        // comparison would refuse the very boundary it had just offered.
        $committed = $this->committedUntil($sub);
        if ($committed !== null && $target->lessThan($committed->startOfDay())) {
            $earliest = $this->cancellationOptions($sub, 1)[0] ?? null;

            throw new WithinMinimumTerm(
                "Cancelling at {$target->toDateString()} is inside the minimum term, which runs to {$committed->toDateString()}."
                .($earliest !== null ? " The earliest date allowed is {$earliest->toDateString()}." : ''),
                $earliest,
            );
        }

        $notice = $this->noticeDays($sub, $target);
        if ($notice > 0 && $when->greaterThan($target->subDays($notice))) {
            throw new \InvalidArgumentException(
                "Cancelling at {$target->toDateString()} needs {$notice} days notice; the cutoff was {$target->subDays($notice)->toDateString()}."
            );
        }

        // Decided here, while the items are still active, because enactment
        // closes them and the first term can no longer be read back.
        if ($this->refundsUnused($sub, $target)) {
            $metadata['cancel_refunds_unused'] = true;
        } else {
            unset($metadata['cancel_refunds_unused']);
        }

        $sub->forceFill(['cancel_at' => $target, 'metadata' => $metadata])->save();

        SubscriptionCancellationScheduled::dispatch($sub, $target, $meta);

        return $sub;
    }

    /**
     * Take back a cancellation that has taken effect, as if it had never been
     * made: the items it ended run on in the periods they had, and billing
     * continues from where it stopped. An item removed before the cancellation
     * stays removed. Time a credit note issued since the cancellation returned
     * is billed again, and periods that elapsed in between are billed by the
     * next renewal, which catches up.
     *
     * Whether it is too late (the resource released, the customer gone) is the
     * host's call; meteric reactivates any canceled subscription.
     *
     * @throws NotReactivatable when the subscription is not canceled
     */
    public function reactivate(Subscription $sub): Subscription
    {
        $ended = $sub->canceled_at;

        if ($sub->state !== SubscriptionState::Canceled || $ended === null) {
            throw new NotReactivatable("Subscription {$sub->id} is {$sub->state->value}; only a canceled subscription can be reactivated.");
        }

        DB::transaction(function () use ($sub, $ended): void {
            $items = $sub->items()
                ->where('state', ItemState::Canceled->value)
                ->where('ends_at', $ended)
                ->get();

            $metadata = $sub->metadata ?? [];
            unset($metadata['cancellation'], $metadata['cancel_refunds_unused']);

            $sub->forceFill(['state' => SubscriptionState::Active, 'canceled_at' => null, 'cancel_at' => null, 'metadata' => $metadata])->save();

            foreach ($items as $item) {
                $item->forceFill(['state' => ItemState::Active, 'ends_at' => null])->save();
                $item->setRelation('subscription', $sub);

                $period = $item->current_period;
                if ($period === null || ! $item->price->isRecurring() || ! $ended->lessThan($period->end) || ! $this->creditedAfter($item, $ended)) {
                    continue;
                }

                $this->closeReservations($item, $ended);
                $this->accruer->billPart($item, $period, new Period($ended->max($period->start), $period->end));
            }
        });

        SubscriptionReactivated::dispatch($sub->refresh());

        return $sub;
    }

    /**
     * Whether $item was billed for time after $at and all of it has been given
     * back, by credit notes or a Discard. A partial credit, such as a downgrade
     * difference, leaves the time paid for.
     */
    private function creditedAfter(SubscriptionItem $item, CarbonImmutable $at): bool
    {
        $billed = Models::query(Charge::class)
            ->where('line_group', $item->id)
            ->where('state', '<>', ChargeState::Void->value)
            ->whereNotIn('kind', [LineKind::Usage->value, LineKind::Discount->value])
            ->where('amount_minor', '>', 0)
            ->whereNotNull('covers')
            ->whereRaw('upper(covers) > ?', [$at])
            ->exists();

        return $billed && $this->unused->for($item, $at) === [];
    }

    /**
     * @param  array<string,mixed>  $meta
     * @return array<string,mixed>
     */
    private function withCancellationMeta(Subscription $sub, array $meta): array
    {
        $metadata = $sub->metadata ?? [];
        if ($meta !== []) {
            $metadata['cancellation'] = $meta;
        }

        return $metadata;
    }

    /**
     * Days of notice required to cancel to $boundary: the strictest across the
     * active items' prices, capped where the buyer's own law caps it.
     *
     * The boundary is what the cap is measured back from, so pass the date the
     * caller means. Omitting it measures from the current period's end, which
     * is the boundary a plain "cancel at period end" asks about.
     */
    public function noticeDays(Subscription $sub, ?CarbonImmutable $boundary = null): int
    {
        return $this->capNotice($sub, $this->catalogNoticeDays($sub), $boundary ?? $sub->current_period?->end);
    }

    /**
     * The strictest notice the active items ask for, uncapped.
     *
     * The item's price answers, and the product only where the item has no
     * price row to read. The price is where a term-specific notice can be
     * stated at all, and it is the row the sale was made on: superseding a
     * price leaves everyone already on the old row asking the notice they
     * agreed to.
     */
    private function catalogNoticeDays(Subscription $sub): int
    {
        return (int) $sub->items()->where('state', ItemState::Active->value)->with(['price.product', 'product'])->get()
            ->map(fn (SubscriptionItem $i) => $i->price?->cancelNoticeDays() ?? $i->product?->cancelNoticeDays() ?? 0)
            ->max();
    }

    /**
     * The catalog's notice, under the buyer's own ceiling. Split from the read
     * above so a caller walking a list of boundaries reads the catalog once
     * and applies the ceiling per boundary, which is the only half of the
     * answer that moves with the date.
     */
    private function capNotice(Subscription $sub, int $days, ?CarbonImmutable $boundary): int
    {
        $cap = $this->noticeCapDays($sub, $boundary);

        return $cap === null ? $days : min($days, $cap);
    }

    /**
     * The ceiling `consumer_notice_cap` puts on the notice for this
     * subscription, or null where none applies.
     *
     * Applied here rather than left to the caller so the boundaries offered by
     * `cancellationOptions()` and the boundary `cancel()` accepts are computed
     * from the same number. A cap enforced one level up would offer a date the
     * engine then refused, or accept one it had never offered.
     *
     * Expressed as an interval and converted against the boundary it is
     * measured back from: a month before a boundary is 28, 29, 30 or 31 days
     * depending on which month it is, and a fixed day count would hold a
     * consumer to more notice than their law allows in the short ones.
     */
    private function noticeCapDays(Subscription $sub, ?CarbonImmutable $boundary): ?int
    {
        $cap = config('meteric.subscriptions.consumer_notice_cap');

        if ($cap === null || $cap === '' || $boundary === null) {
            return null;
        }

        if (! ($sub->account?->buyer_type?->isConsumer() ?? false)) {
            return null;
        }

        // A value nobody can parse throws rather than answering "no cap". The
        // cap exists because a buyer cannot lawfully be held to more, so a typo
        // in it has to stop the caller instead of quietly withdrawing the
        // protection it was configured to give.
        $interval = CarbonInterval::make($cap);

        if ($interval === null) {
            throw new \InvalidArgumentException(
                "Invalid meteric.subscriptions.consumer_notice_cap: '{$cap}' is not an interval."
            );
        }

        return (int) round($boundary->diffInDays($boundary->sub($interval), true));
    }

    /**
     * The moment the subscription stops being committed: the latest term end
     * across its active items, or null where none of them was sold on a term.
     * Read off the items rather than the catalog, so editing a product does not
     * move a contract already agreed.
     */
    public function committedUntil(Subscription $sub): ?CarbonImmutable
    {
        return $sub->items()->where('state', ItemState::Active->value)->get()
            ->map(fn (SubscriptionItem $i) => $i->committed_until)
            ->filter()
            ->max();
    }

    /** The longest term any active item was sold on, in periods. */
    public function minimumTermPeriods(Subscription $sub): int
    {
        return (int) $sub->items()->where('state', ItemState::Active->value)->get()
            ->map(fn (SubscriptionItem $i) => $i->minimum_term_periods ?? 0)
            ->max();
    }

    /**
     * The next cancellable term boundaries (for a "cancel at end of period N"
     * dropdown). Returns up to $count future period ends that still satisfy the
     * notice window. For a consumer under `consumer_cancel_step`, the steps
     * inside a period are on offer too once the first term has ended. UI
     * renders them; the system enforces them.
     *
     * @return list<CarbonImmutable>
     */
    public function cancellationOptions(Subscription $sub, int $count = 3): array
    {
        $period = $sub->current_period;
        $item = $sub->items()->where('state', ItemState::Active->value)->get()
            ->first(fn (SubscriptionItem $i) => $i->price->isRecurring());
        if ($period === null || $item === null) {
            return [];
        }

        $rule = $item->price->recurrence();
        $catalogNotice = $this->catalogNoticeDays($sub);
        $committed = $this->committedUntil($sub);
        $now = $this->clock->now();

        // A boundary inside the term is not on offer at all, so the notice
        // window is measured against the first boundary that is: notice
        // attaches to the end of the term, never to its start.
        $step = $this->consumerCancelStep($sub);
        $firstTermEnd = $step === null ? null : $this->firstTermEnd($sub)?->startOfDay();

        $out = [];
        $limit = $count * 6 + $this->minimumTermPeriods($sub);
        for ($i = 0; count($out) < $count && $i < $limit; $i++) {
            foreach ($this->boundariesIn($period, $step, $firstTermEnd) as $boundary) {
                // Per boundary, because the cap is a calendar interval and the
                // number of days in it moves with the month it is measured from.
                $notice = $this->capNotice($sub, $catalogNotice, $boundary);
                $cutoff = $notice > 0 ? $boundary->subDays($notice) : $boundary;
                if (count($out) < $count && $now->lessThanOrEqualTo($cutoff) && ($committed === null || ! $boundary->lessThan($committed->startOfDay()))) {
                    $out[] = $boundary;
                }
            }
            $period = $rule->after($period);
        }

        return $out;
    }

    /**
     * The boundaries one period offers: its end, preceded by every step from
     * its start that falls on or after the first term's end. Counted from the
     * start each time rather than chained, so a period opened on the 31st
     * steps to the 28th of February and back to the 31st of March.
     *
     * @return list<CarbonImmutable>
     */
    private function boundariesIn(Period $period, ?RecurrenceRule $step, ?CarbonImmutable $firstTermEnd): array
    {
        $out = [];
        for ($k = 1; $step !== null; $k++) {
            $boundary = $step->interval->add($period->start, $k * $step->count);
            if (! $boundary->lessThan($period->end)) {
                break;
            }
            if ($firstTermEnd === null || ! $boundary->lessThan($firstTermEnd)) {
                $out[] = $boundary;
            }
        }
        $out[] = $period->end;

        return $out;
    }

    /**
     * Whether a cancel to $target is a consumer leaving after the first term
     * under `consumer_cancel_step`, which `cancel()` marks with
     * `metadata.cancel_refunds_unused` for the host to refund.
     */
    public function refundsUnused(Subscription $sub, CarbonImmutable $target): bool
    {
        if ($this->consumerCancelStep($sub) === null) {
            return false;
        }

        $firstTermEnd = $this->firstTermEnd($sub);

        return $firstTermEnd === null || ! $target->lessThan($firstTermEnd->startOfDay());
    }

    /**
     * The step `consumer_cancel_step` opens for this subscription, or null
     * where none applies: no step configured, a buyer who is not a consumer,
     * or an item whose product type is in `consumer_cancel_step_exempt`.
     */
    private function consumerCancelStep(Subscription $sub): ?RecurrenceRule
    {
        $step = config('meteric.subscriptions.consumer_cancel_step');

        if ($step === null || $step === '' || ! ($sub->account?->buyer_type?->isConsumer() ?? false)) {
            return null;
        }

        $exempt = (array) config('meteric.subscriptions.consumer_cancel_step_exempt', []);
        if ($exempt !== [] && $sub->items()->whereHas('product', fn ($q) => $q->whereIn('type', $exempt))->exists()) {
            return null;
        }

        // Throws rather than answering "no step", for the reason the notice
        // cap does: the step is a protection the buyer is owed.
        if (! preg_match('/^\s*(\d+)\s*(day|week|month|year)s?\s*$/i', (string) $step, $m) || (int) $m[1] < 1) {
            throw new \InvalidArgumentException(
                "Invalid meteric.subscriptions.consumer_cancel_step: '{$step}' is not a count of days, weeks, months or years."
            );
        }

        return new RecurrenceRule(Interval::from(strtolower($m[2])), (int) $m[1]);
    }

    /**
     * When the subscription's first term ends: the minimum term its items
     * were sold on, or the end of the period it was created in where that is
     * later or no term was agreed. Null where no term was agreed and the
     * subscription has renewed.
     */
    private function firstTermEnd(Subscription $sub): ?CarbonImmutable
    {
        $period = $sub->current_period;
        $firstPeriodEnd = $period !== null && $sub->created_at !== null && ! $period->start->greaterThan($sub->created_at)
            ? $period->end
            : null;

        return collect([$this->committedUntil($sub), $firstPeriodEnd])->filter()->max();
    }

    /**
     * Enact scheduled cancellations whose cancel_at has passed: cancel the
     * subscription at that boundary and fire SubscriptionCanceled. Idempotent
     * (only billable subscriptions are touched). Run via meteric:run.
     */
    public function processDueCancellations(?CarbonImmutable $at = null, ?BillingAccount $account = null): int
    {
        $at ??= $this->clock->now();
        $count = 0;

        Models::query(Subscription::class)
            ->when($account !== null, fn ($query) => $query->where('account_id', $account->getKey()))
            ->whereNotNull('cancel_at')
            ->where('cancel_at', '<=', $at)
            ->whereIn('state', [SubscriptionState::Active->value, SubscriptionState::Trialing->value, SubscriptionState::PastDue->value])
            ->each(function (Subscription $sub) use (&$count): void {
                $end = $sub->cancel_at;
                DB::transaction(function () use ($sub, $end): void {
                    foreach ($sub->items()->where('state', ItemState::Active->value)->get() as $item) {
                        $this->accruer->settle($item, $end);
                    }
                    $sub->items()->update(['state' => ItemState::Canceled->value, 'ends_at' => $end]);
                    $sub->forceFill(['state' => SubscriptionState::Canceled, 'canceled_at' => $end])->save();
                });
                SubscriptionCanceled::dispatch($sub->refresh());
                $count++;
            });

        return $count;
    }

    /**
     * Move an item's period end to $newEnd, keeping its start: [start, newEnd).
     * The subscription's period follows the earliest active item. With $prorate
     * an extension is charged at the item's full period rate as one pending
     * Prorated line, for the part of the span not already billed, and a
     * shortening is settled under $downgrade. Without it the dates move and
     * no money does.
     *
     * @throws PeriodNotRebasable when the item is not active, has no period,
     *                            is not recurring, or $newEnd is not after the start
     */
    /**
     * Bill this item a bespoke amount instead of what its product publishes.
     *
     * The override is a price row of its own (`Price::asOverride()`), a copy of
     * the catalog price with a different amount, so everything that reads
     * `$item->price` sees a price behaving exactly like the one it replaces:
     * the same product, interval, billing mode and pricing model, priced
     * differently. Proration, plan swaps, the accruer and relative addon prices
     * all pick it up without knowing an override exists.
     *
     * **Setting one does not move money.** It changes what the *next* accrual
     * bills; the running period was already charged at whatever it was charged.
     * A caller that wants the difference settled mid-period rebases or prorates
     * on top, deliberately.
     *
     * Overriding twice replaces the amount and leaves the previous override row
     * in place: an invoice line written against it has to keep resolving.
     *
     * An addon or option takes an override the same way, on its own price row,
     * and keeps it until it is cleared or the extra is rebooked.
     *
     * @template T of SubscriptionItem|Addon|ItemOption
     *
     * @param  T  $item
     * @return T
     */
    public function overridePrice(SubscriptionItem|Addon|ItemOption $item, int $amountMinor, ?string $unitRate = null, ?string $usagePercent = null): SubscriptionItem|Addon|ItemOption
    {
        $base = $item->price()->first()
            ?? throw new \InvalidArgumentException('That item has no price to override.');

        return DB::transaction(function () use ($item, $base, $amountMinor, $unitRate, $usagePercent): SubscriptionItem|Addon|ItemOption {
            $item->forceFill(['price_override_id' => $base->asOverride($amountMinor, $unitRate, $usagePercent)->id])->save();

            return $item->refresh();
        });
    }

    /**
     * Restate the running period's pending charges at what the item bills
     * today, for the case where the amount was agreed after the period had
     * already accrued. Returns the charges whose amount moved.
     *
     * Refuses a period that has reached a document: `AccrualNotRepriceable`.
     * See ChargeAccruer::reprice() for what moves and what deliberately does not.
     *
     * @return list<Charge>
     */
    public function repriceAccrual(SubscriptionItem $item): array
    {
        return $this->accruer->reprice($item);
    }

    /**
     * Back to the product's own price. The override row is kept, never deleted:
     * charges and invoice lines already written against it must still resolve.
     *
     * @template T of SubscriptionItem|Addon|ItemOption
     *
     * @param  T  $item
     * @return T
     */
    public function clearPriceOverride(SubscriptionItem|Addon|ItemOption $item): SubscriptionItem|Addon|ItemOption
    {
        $item->forceFill(['price_override_id' => null])->save();

        return $item->refresh();
    }

    /**
     * With $prorate, an extension is charged and a shortening is settled under
     * $downgrade: Refund returns the span by credit note as far as it was
     * invoiced, Discard forfeits it. Null reads `meteric.proration.downgrade`.
     */
    public function rebasePeriod(SubscriptionItem $item, CarbonImmutable $newEnd, bool $prorate = false, ?CarbonImmutable $at = null, ?DowngradePolicy $downgrade = null): SubscriptionItem
    {
        $downgrade ??= DowngradePolicy::configured();

        if (! in_array($downgrade, [DowngradePolicy::Discard, DowngradePolicy::Refund], true)) {
            throw new \InvalidArgumentException("A shortened period takes Discard or Refund, not {$downgrade->value}.");
        }

        $preview = $this->previewRebase($item, $newEnd, $at);
        $name = $item->price->product->name ?? 'plan';

        return DB::transaction(function () use ($item, $preview, $prorate, $downgrade, $name): SubscriptionItem {
            if ($prorate && $preview->period->end < $item->current_period->end && $downgrade === DowngradePolicy::Refund) {
                $this->refund->issue($item, $preview->amount, 'Shortened '.$name);
            }

            // A shortened window keeps its guard only up to the new end, or the
            // renewal from there overlaps it and is skipped.
            $this->closeReservations($item, $preview->period->end);
            $paidUntil = $item->current_period->end;
            $item->forceFill(['current_period' => $preview->period])->save();

            if ($prorate && $preview->kind === LineKind::Prorated && $preview->amount->isPositive()) {
                $this->prorationCharge($item, $preview->amount, 'Extended '.$name, $item->current_period, $paidUntil);
            }

            $sub = $item->subscription;
            $sub->forceFill(['current_period' => $this->earliestPeriod($sub)])->save();

            return $item->refresh();
        });
    }

    /**
     * Bill an item from $from, on or before the start of its running period
     * too, where that period's charges were voided and nothing replaced them.
     * The item then runs an unbilled period that ends on $from, so the next
     * renewal opens and bills the period starting there.
     *
     * @throws PeriodNotRebasable
     */
    public function billFrom(SubscriptionItem $item, CarbonImmutable $from): SubscriptionItem
    {
        $this->previewBillFrom($item, $from);

        return DB::transaction(function () use ($item, $from): SubscriptionItem {
            $this->accruer->release($item, $from);

            $item->forceFill(['current_period' => $this->periodUpTo($item, $from)])->save();
            $this->accruer->writeOff($item);

            $sub = $item->subscription;
            $sub->forceFill(['current_period' => $this->earliestPeriod($sub)])->save();

            return $item->refresh();
        });
    }

    /**
     * The period billFrom() leaves for the next renewal to bill. Same guards.
     *
     * @throws PeriodNotRebasable
     */
    public function previewBillFrom(SubscriptionItem $item, CarbonImmutable $from): Period
    {
        if ($item->state !== ItemState::Active) {
            throw new PeriodNotRebasable("Item {$item->id} is {$item->state->value}; only an active item can be rebased.");
        }
        if ($item->current_period === null) {
            throw new PeriodNotRebasable("Item {$item->id} has no current period.");
        }
        if (! $item->price->isRecurring()) {
            throw new PeriodNotRebasable("Item {$item->id} is not recurring.");
        }
        if (! $this->accruer->writtenOff($item, $from)) {
            throw new PeriodNotRebasable("The period from {$from->toDateString()} is already billed.");
        }

        return $item->price->recurrence()->after($this->periodUpTo($item, $from));
    }

    /** The current period as billFrom() leaves it, ending at $from. */
    private function periodUpTo(SubscriptionItem $item, CarbonImmutable $from): Period
    {
        $start = $item->current_period->start;

        return new Period($start < $from ? $start : $item->price->recurrence()->previousStart($from), $from);
    }

    /**
     * Switch an item onto another term mid-period: settle the running period
     * and open a new one from $at on the new price's term.
     *
     * A plan change prorates inside the period it is in and leaves the term
     * alone, which is the wrong shape for monthly to yearly. This closes the
     * running period at $at instead:
     *
     *  1. The closing window's metered usage is rolled up, so it is billed with
     *     the period it belongs to rather than carried into the new one.
     *  2. Under DowngradePolicy::Refund the rest of the closing window, the
     *     period with its options and addons at today's rates, comes back by
     *     line-level credit note as `Unused <plan>`, in the share its invoices
     *     were discounted and no more than they still hold after earlier
     *     notes. Under Discard it is forfeited.
     *  3. The item moves to the new price and the new period is accrued whole
     *     from $at on the new term.
     *
     * Every charge is pending, so the caller decides when to invoice. Null
     * $downgrade reads `meteric.proration.downgrade`. A renewal that is due
     * runs first.
     *
     * @throws TermNotSwitchable
     */
    public function switchTerm(SubscriptionItem $item, Price $newPrice, ?CarbonImmutable $at = null, ?DowngradePolicy $downgrade = null, ?DiscountsOnSwitch $discounts = null, ?\Closure $extraPrice = null): SubscriptionItem
    {
        $discounts ??= DiscountsOnSwitch::Keep;
        $at ??= $this->clock->now();
        $downgrade ??= DowngradePolicy::configured();
        if (! in_array($downgrade, [DowngradePolicy::Discard, DowngradePolicy::Refund], true)) {
            throw new \InvalidArgumentException("A term switch takes Discard or Refund, not {$downgrade->value}.");
        }
        $item = $this->catchUp($item, $at);
        $preview = $this->previewTermSwitch($item, $newPrice, $at, $discounts);
        $extras = $this->extrasOnTerm($item, $newPrice, $extraPrice);
        $oldName = $item->price->product->name ?? 'plan';

        return DB::transaction(function () use ($item, $newPrice, $at, $preview, $extras, $oldName, $downgrade, $discounts): SubscriptionItem {
            if ($preview->closing !== null) {
                $this->usage->rollup($item, $preview->closing);
            }
            $this->accruer->settle($item, $at, ChargeReason::Change, closes: true);

            if ($downgrade === DowngradePolicy::Refund && $preview->unused->isPositive()) {
                $this->refund->issue($item, $this->unusedValue($item, $at), 'Unused '.$oldName);
            }

            // The closing window keeps its guard, shortened to what it actually
            // covers. Without this the window already billed still overlaps the
            // period opening inside it, and the new period would reserve
            // nothing and bill nothing.
            $this->closeReservations($item, $at);

            if ($discounts === DiscountsOnSwitch::End) {
                $this->endDiscounts($item);
            }

            $item->forceFill([
                ...$newPrice->placement(),
                'product_id' => $newPrice->product_id,
                'pending_change' => null,
            ])->save();
            $this->moveExtras($item, $extras);
            $item->refresh()->load('price');

            $this->accruer->accrue($item, new BillingPlan(
                [new PlannedPeriod($preview->opening, LineKind::Recurring)],
                $preview->opening,
            ), ChargeReason::Change);

            $sub = $item->subscription;
            $sub->forceFill(['current_period' => $this->earliestPeriod($sub)])->save();

            return $item->refresh();
        });
    }

    /** What switchTerm() would write, without writing it. Same guards. */
    public function previewTermSwitch(SubscriptionItem $item, Price $newPrice, ?CarbonImmutable $at = null, ?DiscountsOnSwitch $discounts = null, ?\Closure $extraPrice = null): TermSwitchPreview
    {
        $at ??= $this->clock->now();
        $period = $item->current_period;

        if ($item->state !== ItemState::Active) {
            throw new TermNotSwitchable("Item {$item->id} is {$item->state->value}; only an active item can switch term.");
        }
        if ($period === null) {
            throw new TermNotSwitchable("Item {$item->id} has no current period.");
        }
        if (! $item->price->isRecurring() || ! $newPrice->isRecurring()) {
            throw new TermNotSwitchable("Item {$item->id} switches term between recurring prices only.");
        }
        if ($at->lessThan($period->start)) {
            throw new TermNotSwitchable("{$at->toIso8601String()} is before the item's current period; there is no running period to settle.");
        }

        $currency = $item->subscription->currency;
        $zero = Money::ofMinor(0, $currency);
        $spent = [];
        $settled = [];
        $usageLines = [];
        $caughtUp = false;

        // A renewal that is due runs first, as in switchTerm(): bill what it would.
        while ($period->end <= $at) {
            $usageLines = [...$usageLines, ...$this->rateUsage($item, $period)];
            if ($this->accruer->inArrears($item)) {
                $settled = [...$settled, ...$this->accruer->previewSettle($item, $period, $period->end, false, $spent)];
            }
            $period = $item->price->recurrence()->after($period);
            if (! $this->accruer->inArrears($item)) {
                $settled = [...$settled, ...$this->accruer->windowLines($item, $item->price, $item->periodAmount(), $period, $period, null, $spent)];
            }
            $caughtUp = true;
        }

        $closing = $at->greaterThan($period->start) ? new Period($period->start, $at) : null;
        $opening = $newPrice->recurrence()->period($at);

        if ($this->periodBilledFrom($item, $opening, $at)) {
            throw new TermNotSwitchable("Item {$item->id} has a period already billed inside {$opening->toRange()}.");
        }

        if ($closing !== null) {
            $usageLines = [...$usageLines, ...$this->rateUsage($item, $closing)];
        }
        if ($this->accruer->inArrears($item)) {
            $settled = [...$settled, ...$this->accruer->previewSettle($item, $period, $at, true, $spent)];
        }

        // A prepaid period renewed just now holds no invoice yet, so nothing of it is returned.
        $unused = $caughtUp ? $zero : $this->refund->amount($item, $this->unusedValue($item, $at));
        $extras = $this->extrasOnTerm($item, $newPrice, $extraPrice);
        $recurring = $this->onExtras($item, $extras, fn (): array => $this->accruer->windowLines($item, $newPrice, $newPrice->amountFor((float) $item->quantity), $opening, $opening, null, $spent, $discounts !== DiscountsOnSwitch::End));
        $billing = $item->billing_mode ?? $newPrice->billing_mode ?? BillingMode::InAdvance;
        $billing = $newPrice->pricing_model->isUsageBased() ? BillingMode::InAdvance : $billing;

        $tax = app(TaxResolver::class);
        $context = $item->subscription->account->taxContext();
        $sum = fn (array $lines, bool $taxed = false): Money => array_reduce(
            $lines,
            fn (Money $carry, Money $line): Money => $carry->plus($taxed ? $tax->resolve($line, $context)->amount : $line),
            $zero,
        );
        $usage = array_map(fn (array $l): Money => Money::ofMinor($l['amount_minor'], $currency), $usageLines);
        $now = [...$settled, ...$usage, ...($billing === BillingMode::InAdvance ? $recurring : [])];

        return new TermSwitchPreview(
            closing: $closing,
            opening: $opening,
            unused: $unused,
            usage: $sum($usage),
            recurring: $sum($recurring),
            usageLines: $usageLines,
            settlement: $sum($settled),
            billing: $billing,
            nowTax: $sum($now, true),
            recurringTax: $sum($recurring, true),
        );
    }

    /**
     * The item's metered usage in $period, rated but not billed, one entry per
     * dimension. None for an item whose usage the UsageGate does not bill.
     *
     * @return list<array{dimension:string,used:float,unit:?string,amount_minor:int}>
     */
    private function rateUsage(SubscriptionItem $item, Period $period): array
    {
        if (! $this->usage->bills($item)) {
            return [];
        }

        return array_map(fn (array $rated): array => [
            'dimension' => $rated['dimension']->key,
            'used' => (float) $rated['used'],
            'unit' => $rated['dimension']->unit,
            'amount_minor' => $rated['amount']->getMinorAmount()->toInt(),
        ], $this->usage->rate($item, $period));
    }

    /**
     * The rest of the running period at today's rates, the period with its
     * options and addons before discounts. Metered usage pays for what has
     * already happened, and an in-arrears period is billed for what it ran,
     * so neither leaves anything unused.
     */
    private function unusedValue(SubscriptionItem $item, CarbonImmutable $at): Money
    {
        $gross = $this->accruer->gross($item, $item->price);

        return $this->accruer->inArrears($item) || $item->current_period === null
            ? $gross->multipliedBy(0)
            : $this->prorator->for($item->current_period, $at, $gross)->amount();
    }

    /** The end of the item's billed windows inside $period, or null when none is billed. */
    private function billedThrough(SubscriptionItem $item, Period $period): ?CarbonImmutable
    {
        $through = Models::query(BillingPeriod::class)
            ->where('item_id', $item->id)
            ->whereNull('dimension_id')
            ->whereRaw('covers && ?::tstzrange', [$period->toRange()])
            ->selectRaw('max(upper(covers)) as through')
            ->value('through');

        return $through === null ? null : CarbonImmutable::parse($through);
    }

    /** Whether a window the item has already billed starts on or after $at. */
    private function periodBilledFrom(SubscriptionItem $item, Period $window, CarbonImmutable $at): bool
    {
        return Models::query(BillingPeriod::class)
            ->where('item_id', $item->id)
            ->whereNull('dimension_id')
            ->whereRaw('lower(covers) >= ?', [$at])
            ->whereRaw('covers && ?::tstzrange', [$window->toRange()])
            ->exists();
    }

    /** Shorten every billed window that runs past $at to end there, so what follows is open to bill. */
    private function closeReservations(SubscriptionItem $item, CarbonImmutable $at): void
    {
        $rows = Models::query(BillingPeriod::class)
            ->where('item_id', $item->id)
            ->whereRaw('lower(covers) < ? and upper(covers) > ?', [$at, $at])
            ->get();

        foreach ($rows as $row) {
            $row->forceFill(['covers' => new Period($row->covers->start, $at)])->save();
        }
    }

    /** What rebasePeriod() would write, without writing it. Same guards. */
    public function previewRebase(SubscriptionItem $item, CarbonImmutable $newEnd, ?CarbonImmutable $at = null): RebasePreview
    {
        $period = $item->current_period;

        if ($item->state !== ItemState::Active) {
            throw new PeriodNotRebasable("Item {$item->id} is {$item->state->value}; only an active item can be rebased.");
        }
        if ($period === null) {
            throw new PeriodNotRebasable("Item {$item->id} has no current period.");
        }
        if (! $item->price->isRecurring()) {
            throw new PeriodNotRebasable("Item {$item->id} is not recurring.");
        }
        if ($newEnd <= $period->start) {
            throw new PeriodNotRebasable("New end {$newEnd->toIso8601String()} is not after the period start {$period->start->toIso8601String()}.");
        }

        $target = new Period($period->start, $newEnd);
        $full = $item->periodAmount();

        // In arrears the moved period is billed for what it ran when it ends.
        if ($this->accruer->inArrears($item)) {
            return new RebasePreview($target, null, Money::ofMinor(0, $full->getCurrency()));
        }

        // A span the item's charges already cover, after a shortening in the
        // same period, is not billed again.
        $from = $period->end->max($this->chargedThrough($item, $period) ?? $period->end);

        if ($newEnd > $from) {
            return new RebasePreview($target, LineKind::Prorated, $this->spanAmount($item, new Period($from, $newEnd), $full));
        }
        if ($newEnd < $period->end) {
            return new RebasePreview($target, null, $this->spanAmount($item, new Period($newEnd, $period->end), $full));
        }

        return new RebasePreview($target, null, Money::ofMinor(0, $full->getCurrency()));
    }

    /** The end of the item's billed base charges that reach into $period. */
    private function chargedThrough(SubscriptionItem $item, Period $period): ?CarbonImmutable
    {
        $through = Models::query(Charge::class)
            ->where('origin_type', 'subscription_item')
            ->where('origin_id', $item->id)
            ->where('state', '<>', ChargeState::Void->value)
            ->whereIn('kind', [LineKind::Recurring->value, LineKind::Prorated->value, LineKind::FullPeriod->value])
            ->whereRaw('covers && ?::tstzrange', [$period->toRange()])
            ->selectRaw('max(upper(covers)) as through')
            ->value('through');

        return $through === null ? null : CarbonImmutable::parse($through);
    }

    /**
     * A span priced at the full period rate: whole cycles at the full amount,
     * then the remainder as the used part of the cycle it starts, prorated
     * through the configured unit so it matches every other proration.
     */
    private function spanAmount(SubscriptionItem $item, Period $span, Money $full): Money
    {
        $rule = $item->price->recurrence();
        $amount = Money::ofMinor(0, $full->getCurrency());

        if ($rule->isWhole($span)) {
            return $full;
        }

        $cycle = $rule->period($span->start);

        while ($cycle->end <= $span->end) {
            $amount = $amount->plus($full);
            $cycle = $rule->after($cycle);
        }

        if ($cycle->start < $span->end) {
            $unused = $this->prorator->for($cycle, $span->end, $full)->amount();
            $amount = $amount->plus($full->minus($unused));
        }

        return $amount;
    }

    /**
     * Every caller of this is a plan change settling mid-cycle, never a
     * renewal: the charge it writes is for a swap already delivered into
     * a period already paid, not for a period not yet bought. $from is the
     * instant inside $covers it bills from.
     */
    private function prorationCharge(SubscriptionItem $item, Money $amount, string $desc, Period $covers, CarbonImmutable $from): void
    {
        $charge = Charge::pendingForItem($item, [
            'kind' => LineKind::Prorated,
            'description' => $desc,
            'quantity' => $item->quantity,
            'unit' => $item->price->interval?->value,
            'unit_minor' => $amount->getMinorAmount()->toInt(),
            'amount_minor' => $amount->getMinorAmount()->toInt(),
            'covers' => $covers,
            'metadata' => ['from' => $from->toIso8601String()],
            'idempotency_key' => 'prorate_'.Str::uuid()->toString(),
        ], ChargeReason::Change);

        $this->accruer->discountChange($item, [$charge]);
    }

    private function earliestPeriod(Subscription $sub): ?Period
    {
        $periods = $sub->items()->where('state', ItemState::Active->value)->get()
            ->map(fn (SubscriptionItem $i) => $i->current_period)->filter();

        if ($periods->isEmpty()) {
            return $sub->current_period;
        }

        return $periods->sortBy(fn ($p) => $p->end->getTimestamp())->first();
    }
}
