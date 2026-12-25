<?php

declare(strict_types=1);

namespace Meteric\Charges;

use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Meteric\Anchoring\BillingPlan;
use Meteric\Anchoring\PlannedPeriod;
use Meteric\Enums\BillingMode;
use Meteric\Enums\ChargeReason;
use Meteric\Enums\ChargeState;
use Meteric\Enums\DiscountKind;
use Meteric\Enums\DiscountState;
use Meteric\Enums\DiscountTarget;
use Meteric\Enums\ItemState;
use Meteric\Enums\LineKind;
use Meteric\Exceptions\AccrualNotRepriceable;
use Meteric\Models\Addon;
use Meteric\Models\BillingPeriod;
use Meteric\Models\Charge;
use Meteric\Models\Discount;
use Meteric\Models\ItemOption;
use Meteric\Models\Price;
use Meteric\Models\SubscriptionItem;
use Meteric\Proration\Prorator;
use Meteric\Support\Models;
use Meteric\Support\Period;
use Meteric\Support\RecurrenceRule;

/**
 * Turns a BillingPlan into pending Charge rows for a subscription item, guarded
 * by meteric_billing_periods so a window is never billed twice. Sets the item's
 * current_period to the plan's ongoing period (drives the next renewal).
 */
final class ChargeAccruer
{
    public function __construct(private Prorator $prorator) {}

    /**
     * $reason travels to the charges and on to a configured LineLabeller: the
     * same plan is accrued for a renewal and for the opening period of a plan
     * change, and only the caller knows which this is.
     *
     * @return list<Charge> the charges created (free periods produce none)
     */
    public function accrue(SubscriptionItem $item, BillingPlan $plan, ChargeReason $reason = ChargeReason::Renewal): array
    {
        if ($this->inArrears($item)) {
            $this->open($item, $plan);

            return [];
        }

        $price = $item->price;
        $full = $item->periodAmount();

        return DB::transaction(function () use ($item, $plan, $price, $full, $reason): array {
            $created = [];

            foreach ($plan->charges as $pp) {
                if (! $this->reserve($item, $pp->period)) {
                    continue; // window already billed → skip (idempotent)
                }
                if ($pp->free) {
                    continue; // reserved so it won't re-bill, but nothing owed
                }

                $amount = $pp->prorated ? $this->prorate($pp, $price, $full) : $full;
                $created = array_merge($created, $this->billWindow($item, $pp, $amount, $reason));
            }

            $item->forceFill(['current_period' => $plan->ongoing])->save();

            return $created;
        });
    }

    /** A fixed recurring price billed in arrears: each period is charged when it has been delivered. */
    public function inArrears(SubscriptionItem $item): bool
    {
        return $item->billingMode() === BillingMode::InArrears
            && $item->price->isRecurring()
            && ! $item->price->pricing_model->isUsageBased();
    }

    /**
     * Start an in-arrears plan without charging it: free windows are reserved so
     * they never bill, and the item runs its first planned period, which
     * settle() charges once it has passed.
     */
    public function open(SubscriptionItem $item, BillingPlan $plan): void
    {
        DB::transaction(function () use ($item, $plan): void {
            foreach ($plan->charges as $pp) {
                if ($pp->free) {
                    $this->reserve($item, $pp->period);
                }
            }

            $item->forceFill(['current_period' => ($plan->charges !== [] ? $plan->charges[0]->period : $plan->ongoing)])->save();
        });
    }

    /**
     * Charge an in-arrears item for what its running period delivered up to
     * $until, from the end of the last window billed in it. That window is the
     * marker: a period charged at its start before arrears timing existed, or
     * by an order, is already billed through its end and settles nothing.
     * Options and addons are billed with it over the same share of the period.
     * $closes says the period ends at $until, so a fixed discount takes only
     * the share of it that ran.
     *
     * @return list<Charge>
     */
    public function settle(SubscriptionItem $item, CarbonImmutable $until, ChargeReason $reason = ChargeReason::Renewal, bool $closes = false): array
    {
        $period = $item->current_period;
        if ($period === null || ! $this->inArrears($item)) {
            return [];
        }

        $from = $this->billedThrough($item, $period);
        $to = $until->min($period->end);
        if ($to->lessThanOrEqualTo($from)) {
            return [];
        }

        return $this->billPart($item, $period, new Period($from, $to), $reason, $closes ? $to : null);
    }

    /**
     * Bill the part $window of $period now, with its options, addons and
     * discounts over the same share. The item runs $period afterwards. A
     * window already billed bills nothing.
     *
     * @return list<Charge>
     */
    public function billPart(SubscriptionItem $item, Period $period, Period $window, ChargeReason $reason = ChargeReason::Renewal, ?CarbonImmutable $endsAt = null): array
    {
        return DB::transaction(function () use ($item, $period, $window, $reason, $endsAt): array {
            if (! $this->reserve($item, $window)) {
                return [];
            }

            $rule = $item->price->recurrence();
            $whole = $window->start->equalTo($period->start) && $window->end->equalTo($period->end)
                && $rule->isWhole($period);
            $share = fn (Money $full): Money => $whole ? $full : $this->valueFrom($rule, $period, $window->start, $full)
                ->minus($this->valueFrom($rule, $period, $window->end, $full));

            $pp = new PlannedPeriod($window, $whole ? LineKind::Recurring : LineKind::Prorated, prorated: ! $whole);
            $created = $this->billWindow($item, $pp, $share($item->periodAmount()), $reason, $share, $period, $this->allowance($rule, $period, $endsAt));

            if ($item->current_period?->toRange() !== $period->toRange()) {
                $item->forceFill(['current_period' => $period])->save();
            }

            return $created;
        });
    }

    /**
     * Whether nothing billed from $from on stands: what was billed there was
     * voided, or the item is one that has billed nothing by then, free or in
     * arrears. An item billed at its start with no charge at all does not
     * count, since its period may have been billed before it was imported.
     */
    public function writtenOff(SubscriptionItem $item, CarbonImmutable $from): bool
    {
        $states = Models::query(Charge::class)
            ->where('line_group', $item->id)
            ->whereRaw('upper(covers) > ?', [$from])
            ->pluck('state');

        if ($states->isNotEmpty()) {
            return $states->every(fn (ChargeState $state): bool => $state === ChargeState::Void);
        }

        return $item->periodAmount()->isZero() || ($this->inArrears($item) && ! Models::query(BillingPeriod::class)
            ->where('item_id', $item->id)
            ->whereNull('dimension_id')
            ->whereRaw('upper(covers) > ?', [$from])
            ->exists());
    }

    /** Open every window from $from on to be billed again. Only for windows writtenOff() answers for. */
    public function release(SubscriptionItem $item, CarbonImmutable $from): void
    {
        $windows = fn () => Models::query(BillingPeriod::class)->where('item_id', $item->id)->whereNull('dimension_id');

        $windows()->whereRaw('lower(covers) >= ?', [$from])->delete();
        $windows()->whereRaw('upper(covers) > ?', [$from])->get()
            ->each(fn (BillingPeriod $row) => $row->forceFill(['covers' => new Period($row->covers->start, $from)])->save());

        // The same window accrues under the same key, which a voided charge still holds.
        Models::query(Charge::class)
            ->where('line_group', $item->id)
            ->where('state', ChargeState::Void->value)
            ->whereRaw('upper(covers) > ?', [$from])
            ->get()
            ->each(fn (Charge $charge) => $charge->update(['idempotency_key' => 'void_'.$charge->id]));
    }

    /** Reserve what is left of the running period without charging it, so an in-arrears item does not bill it either. */
    public function writeOff(SubscriptionItem $item): void
    {
        $from = $this->billedThrough($item, $item->current_period);

        if ($from < $item->current_period->end) {
            $this->reserve($item, new Period($from, $item->current_period->end));
        }
    }

    /**
     * The net lines settle() would write for $period up to $until, without
     * writing them. $spent carries the discount terms across the windows of
     * one preview: see windowLines().
     *
     * @param  array<string,int>  $spent
     * @return list<Money>
     */
    public function previewSettle(SubscriptionItem $item, Period $period, CarbonImmutable $until, bool $closes, array &$spent): array
    {
        $from = $this->billedThrough($item, $period);
        $to = $until->min($period->end);
        if ($to->lessThanOrEqualTo($from)) {
            return [];
        }

        $rule = $item->price->recurrence();

        return $this->windowLines($item, $item->price, $item->periodAmount(), $period, new Period($from, $to), $closes ? $this->allowance($rule, $period, $to) : null, $spent);
    }

    /**
     * The net lines billing $window of $period at $term would raise, in the
     * order billWindow() writes them: the base on $full a period, the options
     * and addons, then each discount off what they came to. Writes nothing; a
     * discount that would spend a term is counted in $spent, and one whose
     * terms $spent has used up is left out. $discounts false leaves every
     * discount out, as for a term opening after they end. $loaded reads the
     * item's loaded `addons` and `discounts` relations where present, so a
     * quote over many items can eager load them; billing leaves it off.
     *
     * @param  array<string,int>  $spent
     * @return list<Money>
     */
    public function windowLines(SubscriptionItem $item, Price $term, Money $full, Period $period, Period $window, ?\Closure $allowance, array &$spent, bool $discounts = true, bool $loaded = false): array
    {
        $rule = $term->recurrence();
        $whole = $window->start->equalTo($period->start) && $window->end->equalTo($period->end)
            && $rule->isWhole($period);
        $share = $whole ? null : fn (Money $f): Money => $this->valueFrom($rule, $period, $window->start, $f)
            ->minus($this->valueFrom($rule, $period, $window->end, $f));

        $base = $share === null ? $full : $share($full);
        $lines = $base->isZero() ? [] : [$base];
        foreach ($this->extraAmounts($item, $term, $full, $share, $window->end->equalTo($period->end), $loaded) as ['amount' => $amount]) {
            $lines[] = $amount;
        }

        $remaining = $discounts ? array_sum(array_map(fn (Money $m): int => $m->getMinorAmount()->toInt(), $lines)) : 0;
        foreach ($this->discountOffs($item, $remaining, $period, true, $allowance, $spent, loaded: $loaded) as ['off' => $off]) {
            if ($off > 0) {
                $lines[] = Money::ofMinor(-$off, $full->getCurrency());
            }
        }

        return $lines;
    }

    /** Where the item's billing in $period ends: its start when nothing in it is billed yet. */
    private function billedThrough(SubscriptionItem $item, Period $period): CarbonImmutable
    {
        $reserved = Models::query(BillingPeriod::class)
            ->where('item_id', $item->id)
            ->whereNull('dimension_id')
            ->whereRaw('covers && ?::tstzrange', [$period->toRange()])
            ->selectRaw('max(upper(covers)) as through')
            ->value('through');

        $charged = Models::query(Charge::class)
            ->where('origin_type', 'subscription_item')
            ->where('origin_id', $item->id)
            ->where('state', '<>', ChargeState::Void->value)
            ->whereIn('kind', [LineKind::Recurring->value, LineKind::Prorated->value, LineKind::FullPeriod->value])
            ->whereRaw('covers && ?::tstzrange', [$period->toRange()])
            ->selectRaw('max(upper(covers)) as through')
            ->value('through');

        $through = $period->start;
        foreach ([$reserved, $charged] as $end) {
            if ($end !== null) {
                $through = $through->max(CarbonImmutable::parse($end));
            }
        }

        return $through;
    }

    /**
     * A period that ends early at $endsAt, closed by a term switch or a
     * cancellation, gives a fixed discount only the share of it that ran.
     */
    private function allowance(RecurrenceRule $rule, Period $period, ?CarbonImmutable $endsAt): ?\Closure
    {
        return $endsAt === null || $endsAt->greaterThanOrEqualTo($period->end)
            ? null
            : fn (Money $full): Money => $full->minus($this->valueFrom($rule, $period, $endsAt, $full));
    }

    /**
     * What [$at, end of $period) is worth at $full a cycle. A whole cycle is
     * prorated over itself; any other period (a stub, a rebased end) counts
     * whole cycles back from its end and prorates the cycle $at falls in.
     */
    private function valueFrom(RecurrenceRule $rule, Period $period, CarbonImmutable $at, Money $full): Money
    {
        if ($rule->isWhole($period)) {
            return $this->prorator->for($period, $at, $full)->amount();
        }

        $value = $full->multipliedBy(0);
        $cursor = $period->end;
        while ($cursor->greaterThan($at) && ($start = $rule->previousStart($cursor))->greaterThanOrEqualTo($at)) {
            $value = $value->plus($full);
            $cursor = $start;
        }

        return $cursor->greaterThan($at)
            ? $value->plus($this->prorator->for(new Period($rule->previousStart($cursor), $cursor), $at, $full)->amount())
            : $value;
    }

    /**
     * The base line of one billed window, then its options and addons, then
     * the discounts on what it billed. $share scales an extra's full-period
     * amount to the window; null bills extras whole.
     *
     * @return list<Charge>
     */
    private function billWindow(SubscriptionItem $item, PlannedPeriod $pp, Money $amount, ChargeReason $reason, ?\Closure $share = null, ?Period $context = null, ?\Closure $allowance = null): array
    {
        $price = $item->price;

        // A free price raises no base line, as an order does not, so a
        // renewal of nothing writes no zero invoice. Extras still bill.
        $period = $amount->isZero() ? [] : [Charge::pendingForItem($item, [
            'kind' => $pp->kind,
            'description' => $pp->period->label(),    // the service period, on its own line
            'quantity' => $item->quantity,
            'unit' => $price->interval?->value,   // month, year, ...
            'unit_minor' => $price->unit_rate === null ? $price->amount_minor : null,
            'unit_rate' => $price->unit_rate,
            'amount_minor' => $amount->getMinorAmount()->toInt(),
            'covers' => $pp->period,
            'idempotency_key' => $this->key($item, $pp),
        ], $reason)];

        // Configurable options and addons recur with the item: bill each
        // for the same period. Gated by the base reservation, so a re-run
        // of an already-billed period skips these too.
        $period = array_merge($period, $this->billExtras($item, $pp->period, $reason, $share, $pp->period->end->equalTo(($context ?? $pp->period)->end)));

        // A discount comes off what the period actually billed, so it
        // is raised last and reads the figures above it.
        return array_merge($period, $this->billDiscounts($item, $pp->period, $period, $reason, $context ?? $pp->period, allowance: $allowance));
    }

    /**
     * Restate the pending charges of a period already accrued at what the item
     * would bill today. The figures a charge froze at accrual are the figures it
     * keeps, so an amount agreed after the accrual (a price override, a
     * corrected quantity) reaches the running period only through this call.
     *
     * What moves: the base line, at `periodAmount()` and re-prorated over the
     * same window when it was prorated; any relative addon, which is a
     * percentage of that base; and the discounts already raised against the
     * period, recomputed in their own order off the new figure. No term is
     * spent again, because the period spent its terms when it accrued.
     *
     * What does not move: an option or addon priced in its own right, and
     * anything added since the accrual. Adding one is its own operation and
     * bills from the next accrual, exactly as it does without this call.
     *
     * It never touches money that has left the ledger: a period with a charge
     * that is invoiced, settled or void is refused, because a document has
     * stated that figure to a customer and the way back from that is a credit
     * note.
     *
     * @return list<Charge> the charges whose amount changed
     *
     * @throws AccrualNotRepriceable
     */
    public function reprice(SubscriptionItem $item): array
    {
        $period = $item->current_period
            ?? throw new AccrualNotRepriceable("Item {$item->id} has no current period to reprice.");

        $charges = Models::query(Charge::class)
            ->where('line_group', $item->id)
            ->whereRaw('covers = ?::tstzrange', [$period->toRange()])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $settled = $charges->first(fn (Charge $charge) => $charge->state !== ChargeState::Pending);

        if ($settled !== null) {
            throw new AccrualNotRepriceable(
                "Item {$item->id} has a {$settled->state->value} charge for {$period->label()}; an accrual that has been invoiced cannot be repriced.",
            );
        }

        $base = $charges->first(fn (Charge $charge) => $charge->kind->isBaseLine());

        if ($base === null) {
            throw new AccrualNotRepriceable("Item {$item->id} has no accrued base charge for {$period->label()}.");
        }

        return DB::transaction(function () use ($item, $charges, $base): array {
            $price = $item->price;
            $full = $item->periodAmount();
            $amount = $base->kind === LineKind::Prorated
                ? $this->prorator->for(
                    new Period($price->recurrence()->previousStart($base->covers->end), $base->covers->end),
                    $base->covers->start,
                    $full,
                )->amount()
                : $full;

            $changed = $this->restate($base, $amount->getMinorAmount()->toInt(), [
                'quantity' => $item->quantity,
                'unit' => $price->interval?->value,
                'unit_minor' => $price->unit_rate === null ? $price->amount_minor : null,
                'unit_rate' => $price->unit_rate,
            ]) ? [$base] : [];

            $remaining = $base->amount_minor;

            foreach ($charges as $charge) {
                if ($charge->is($base) || $charge->kind === LineKind::Discount) {
                    continue;
                }

                if ($charge->kind === LineKind::Addon && $charge->origin_type === 'addon') {
                    $addon = Models::query(Addon::class)->find($charge->origin_id);

                    if ($addon !== null && $addon->price->isRelative()) {
                        $relative = $addon->price->amountOfBase($amount)->getMinorAmount()->toInt();

                        if ($this->restate($charge, $relative, ['unit_minor' => $relative])) {
                            $changed[] = $charge;
                        }
                    }
                }

                $remaining += $charge->amount_minor;
            }

            foreach ($charges as $charge) {
                if ($charge->kind !== LineKind::Discount) {
                    continue;
                }

                $discount = Models::query(Discount::class)->find($charge->origin_id);

                $off = $discount === null
                    ? min(-$charge->amount_minor, max(0, $remaining))
                    : $discount->reduce(Money::ofMinor(max(0, $remaining), $charge->currency))->getMinorAmount()->toInt();

                $off = max(0, min($off, max(0, $remaining)));
                $remaining -= $off;

                if ($this->restate($charge, -$off)) {
                    $changed[] = $charge;
                }
            }

            return $changed;
        });
    }

    /**
     * Write a new amount onto an accrued charge, with the columns that describe
     * it. Returns whether the amount moved, so a caller can report what changed
     * rather than what it looked at.
     *
     * @param  array<string, mixed>  $columns
     */
    private function restate(Charge $charge, int $amountMinor, array $columns = []): bool
    {
        $moved = $charge->amount_minor !== $amountMinor;

        $charge->forceFill([...$columns, 'amount_minor' => $amountMinor])->save();

        return $moved;
    }

    /**
     * Recurring charges for an item's active configurable options and addons,
     * priced through the same Price engine (tiers included) for one period.
     *
     * @return list<Charge>
     */
    private function billExtras(SubscriptionItem $item, Period $period, ChargeReason $reason, ?\Closure $share, bool $completes): array
    {
        $created = [];
        $this->endCompletedAddons($item);

        foreach ($this->extraAmounts($item, $item->price, $item->periodAmount(), $share, $completes) as $extra) {
            $amount = $extra['amount'];
            if (isset($extra['option'])) {
                $option = $extra['option'];
                $price = $option->price;
                $scaled = $price->termRatio($item->price) !== null;

                $created[] = Charge::pendingForItem($item, [
                    'origin_type' => 'item_option',
                    'origin_id' => $option->id,
                    'kind' => LineKind::Option,
                    'description' => ucfirst($option->key),
                    'quantity' => $option->quantity,
                    'unit' => ($scaled ? $item->price : $price)->interval?->value,
                    'unit_minor' => $price->unit_rate === null
                        ? $price->scaleToTerm(Money::ofMinor($price->amount_minor, $price->currency), $item->price)->getMinorAmount()->toInt()
                        : null,
                    'unit_rate' => $scaled ? null : $price->unit_rate,
                    'amount_minor' => $amount->getMinorAmount()->toInt(),
                    'covers' => $period,
                    'idempotency_key' => 'opt_'.substr(hash('sha256', $option->id.$period->toRange()), 0, 36),
                ], $reason);

                continue;
            }

            ['addon' => $addon, 'relative' => $relative] = $extra;
            $price = $addon->price;
            $amountMinor = $amount->getMinorAmount()->toInt();
            $scaled = ! $relative && $price->termRatio($item->price) !== null;

            $created[] = Charge::pendingForItem($item, [
                'origin_type' => 'addon',
                'origin_id' => $addon->id,
                'kind' => LineKind::Addon,
                'description' => $relative
                    ? $price->percentLabel().'% of '.($item->product->name ?? 'plan')
                    : ($addon->product->name ?? 'Addon'),
                'quantity' => $relative ? 1 : $addon->quantity,
                'unit' => ($scaled ? $item->price : $price)->interval?->value,
                'unit_minor' => match (true) {
                    $relative => $amountMinor,
                    $price->unit_rate !== null => null,
                    default => $price->scaleToTerm(Money::ofMinor($price->amount_minor, $price->currency), $item->price)->getMinorAmount()->toInt(),
                },
                'unit_rate' => $relative || $scaled ? null : $price->unit_rate,
                'amount_minor' => $amountMinor,
                'covers' => $period,
                'idempotency_key' => 'addon_'.substr(hash('sha256', $addon->id.$period->toRange()), 0, 34),
            ], $reason);
        }

        return $created;
    }

    /** An addon sold for a number of periods stays booked through its last one and ends with the next accrual. */
    private function endCompletedAddons(SubscriptionItem $item): void
    {
        $item->addons()
            ->where('state', ItemState::Active->value)
            ->whereNotNull('periods')
            ->get()
            ->filter(fn (Addon $addon): bool => $addon->periodsLeft() === 0)
            ->each(fn (Addon $addon) => $addon->forceFill(['state' => ItemState::Canceled])->save());
    }

    /**
     * The item's options, then its addons, for one period of $term on a base of
     * $base, each scaled to the window by $share (whole when null). $completes
     * says the window ends the period. Extras that
     * come to nothing are left out, as billExtras() writes no line for them.
     *
     * @return list<array{amount:Money,option?:ItemOption,addon?:Addon,relative?:bool}>
     */
    private function extraAmounts(SubscriptionItem $item, Price $term, Money $base, ?\Closure $share, bool $completes, bool $loaded = false): array
    {
        $extras = [];

        foreach ($this->optionAmounts($item, $term) as ['option' => $option, 'amount' => $amount]) {
            $extras[] = ['option' => $option, 'amount' => $share === null ? $amount : $share($amount)];
        }
        foreach ($this->addonAmounts($item, $base, $term, $loaded) as ['addon' => $addon, 'amount' => $amount, 'relative' => $relative]) {
            // One of a number of periods is billed whole, once, by the window that completes the period.
            if ($addon->periods !== null) {
                if ($completes) {
                    $extras[] = ['addon' => $addon, 'relative' => $relative, 'amount' => $amount];
                }

                continue;
            }

            $extras[] = ['addon' => $addon, 'relative' => $relative, 'amount' => $share === null ? $amount : $share($amount)];
        }

        return array_values(array_filter($extras, fn (array $e): bool => ! $e['amount']->isZero()));
    }

    /**
     * What a change worth $full per period costs from $at on: the rest of the
     * running period, then every period already paid ahead, one entry each.
     * Nothing in arrears or on trial, where the period end bills the change.
     *
     * @return list<WindowAmount>
     */
    public function changeWindows(SubscriptionItem $item, Money $full, CarbonImmutable $at): array
    {
        if ($this->inArrears($item) || $item->subscription->onTrialAt($at)) {
            return [];
        }
        if ($item->current_period === null) {
            return $full->isZero() ? [] : [new WindowAmount(null, $full)];
        }

        $windows = array_map(
            fn (Period $period): WindowAmount => new WindowAmount($period, $this->windowAmount($item, $period, $full, $at)),
            $this->paidWindows($item, $at),
        );

        return array_values(array_filter($windows, fn (WindowAmount $window): bool => ! $window->amount->isZero()));
    }

    /**
     * The item's periods from the one running at $at through `current_period`,
     * which is the last one paid.
     *
     * @return list<Period>
     */
    private function paidWindows(SubscriptionItem $item, CarbonImmutable $at): array
    {
        $last = $item->current_period;
        if ($at >= $last->start) {
            return [$last];
        }

        $windows = [$last];
        $earlier = Models::query(BillingPeriod::class)
            ->where('item_id', $item->id)
            ->whereNull('dimension_id')
            ->whereRaw('lower(covers) < ?', [$last->start])
            ->orderByRaw('lower(covers) desc')
            ->get();

        foreach ($earlier as $row) {
            // rebasePeriod() moves a period's end without its row, so a period runs to the next one's start.
            $end = $windows[0]->start;
            if ($end <= $at) {
                break;
            }
            array_unshift($windows, new Period($row->covers->start, $end));
        }

        // An order reserves no row for its first period, an import none at all.
        $end = $windows[0]->start;
        if ($end > $at) {
            $covers = Models::query(Charge::class)
                ->where('origin_type', 'subscription_item')
                ->where('origin_id', $item->id)
                ->where('state', '!=', ChargeState::Void->value)
                ->whereRaw('covers @> ?::timestamptz', [$at])
                ->orderBy('created_at')
                ->first()?->covers;
            if ($covers !== null) {
                array_unshift($windows, new Period($covers->start, $end));
            }
        }

        $recurrence = $item->price->recurrence();
        while ($recurrence->isRecurring() && $windows[0]->start > $at) {
            $end = $windows[0]->start;
            array_unshift($windows, new Period($recurrence->previousStart($end), $end));
        }

        return $windows;
    }

    /**
     * $full is per period of the current price. An earlier period may have run
     * on another term, so its share is measured against the price's own cycle.
     */
    private function windowAmount(SubscriptionItem $item, Period $window, Money $full, CarbonImmutable $at): Money
    {
        $recurrence = $item->price->recurrence();
        $start = $window->start;
        $end = $window->end;

        if (
            $end == $item->current_period?->end
            || ! $recurrence->isRecurring()
            || $recurrence->isWhole($window)
        ) {
            return $this->prorator->for($window, $at, $full)->amount();
        }

        return $this->prorator->share($full, $window->remainingSecondsFrom($at), $recurrence->period($start)->totalSeconds());
    }

    /**
     * Discounts on charges a change raised inside one paid period of the item.
     * Only a discount that already reduced the period applies, as it did at
     * the renewal, and none spends a term.
     *
     * @param  list<Charge>  $charges  all of the same period
     * @return list<Charge>
     */
    public function discountChange(SubscriptionItem $item, array $charges): array
    {
        $period = $charges === [] ? null : $charges[0]->covers;

        return $period === null ? [] : $this->billDiscounts($item, $period, $charges, ChargeReason::Change, $period, opens: false);
    }

    /**
     * The net lines a change raising these charges now would put on the
     * invoice: each charge, then what discountChange() takes off it. Writes
     * nothing. Pass every charge of the change in one call and in order, so a
     * fixed discount the first uses up is not taken off the next.
     *
     * A setup fee is not discounted inside a period and stays with the caller.
     *
     * A `Money` belongs to `current_period`, a `WindowAmount` to its own.
     *
     * @param  list<Money|WindowAmount>  $charges
     * @return list<array{amount:Money,discount:?Discount}>
     */
    public function changeLines(SubscriptionItem $item, array $charges): array
    {
        $lines = $spent = $taken = [];

        foreach ($charges as $charge) {
            $charge = $charge instanceof Money ? new WindowAmount($item->current_period, $charge) : $charge;
            $period = $charge->covers;
            $key = $period?->toRange() ?? '';
            $lines[] = ['amount' => $charge->amount, 'discount' => null];
            $offs = $period === null ? [] : $this->discountOffs($item, $charge->amount->getMinorAmount()->toInt(), $period, false, null, $spent, $taken[$key] ?? []);

            foreach ($offs as ['discount' => $discount, 'off' => $off]) {
                if ($off > 0) {
                    $lines[] = ['amount' => Money::ofMinor(-$off, $charge->amount->getCurrency()), 'discount' => $discount];
                    $taken[$key][$discount->id] = ($taken[$key][$discount->id] ?? 0) + $off;
                }
            }
        }

        return $lines;
    }

    /**
     * Negative `discount` charges for the item's line discounts, one per
     * discount, in the item's own line group so the invoice nests them under
     * the thing they reduce and the period's tax falls with them.
     *
     * The base is what was just billed, and each discount applies to what is
     * left after the ones before it, so a stack can zero a period but never
     * invert it. A base of nothing raises none and spends no term.
     *
     * $context is the period the billed charges belong to. A discount that
     * already reduced part of it applies again without spending a term, and a
     * fixed one takes only what it has not yet taken in that period, so a
     * period billed in parts is discounted once. Any other discount with terms
     * left spends one, unless $opens is false. The charge that spent a term
     * says so in `metadata.term`, so voiding it can give the term back.
     *
     * @param  list<Charge>  $billed
     * @return list<Charge>
     */
    private function billDiscounts(SubscriptionItem $item, Period $covers, array $billed, ChargeReason $reason, Period $context, bool $opens = true, ?\Closure $allowance = null): array
    {
        $remaining = 0;
        foreach ($billed as $charge) {
            $remaining += $charge->amount_minor;
        }

        $spent = [];
        $created = [];

        foreach ($this->discountOffs($item, $remaining, $context, $opens, $allowance, $spent) as ['discount' => $discount, 'off' => $off, 'spends' => $spends]) {
            if ($spends) {
                $discount->consume();
            }
            if ($off <= 0) {
                continue;
            }

            $created[] = Charge::pendingForItem($item, [
                ...($spends ? ['metadata' => ['term' => true]] : []),
                'origin_type' => 'discount',
                'origin_id' => $discount->id,
                'kind' => LineKind::Discount,
                'description' => $discount->label,
                'quantity' => 1,
                'amount_minor' => -$off,
                'covers' => $covers,
                'idempotency_key' => 'disc_'.substr(hash('sha256', $discount->id.$covers->toRange().implode(',', array_map(fn (Charge $c) => $c->id, $billed))), 0, 35),
            ], $reason);
        }

        return $created;
    }

    /**
     * What each line discount takes off $remaining billed inside $context, in
     * order, without writing. A discount that has not reduced $context yet
     * spends a term, counted in $spent, so a preview of several windows sees
     * the terms the earlier ones used. $allowance scales a fixed discount to
     * the share of $context that runs when the period ends early. $taken is
     * what each discount took off in $context that no charge records yet.
     * $loaded reads a loaded `discounts` relation, as only a quote may.
     *
     * @param  array<string,int>  $spent
     * @param  array<string,int>  $taken
     * @return list<array{discount:Discount,off:int,spends:bool}>
     */
    private function discountOffs(SubscriptionItem $item, int $remaining, Period $context, bool $opens, ?\Closure $allowance, array &$spent, array $taken = [], bool $loaded = false): array
    {
        if ($remaining <= 0) {
            return [];
        }

        $currency = $item->subscription->currency;
        $offs = [];

        $discounts = $loaded && $item->relationLoaded('discounts')
            ? $item->discounts
                ->filter(fn (Discount $discount): bool => $discount->state !== DiscountState::Canceled && $discount->target === DiscountTarget::Line)
                ->sortBy([['created_at', 'asc'], ['id', 'asc']])
                ->values()
            : Models::query(Discount::class)
                ->where('item_id', $item->id)
                ->where('state', '<>', DiscountState::Canceled->value)
                ->forTarget(DiscountTarget::Line)
                ->orderBy('created_at')
                ->orderBy('id')
                ->get();

        foreach ($discounts as $discount) {
            $prior = Models::query(Charge::class)
                ->where('origin_type', 'discount')
                ->where('origin_id', $discount->id)
                ->where('state', '<>', ChargeState::Void->value)
                ->whereRaw('covers && ?::tstzrange', [$context->toRange()]);
            $applied = $prior->exists();

            if (! $applied) {
                $left = $discount->termsLeft();
                if (! $opens || ! $discount->hasTermsLeft() || ($left !== null && $left <= ($spent[$discount->id] ?? 0))) {
                    continue;
                }
                $spent[$discount->id] = ($spent[$discount->id] ?? 0) + 1;
            }

            $off = $discount->reduce(Money::ofMinor($remaining, $currency))->getMinorAmount()->toInt();
            if ($discount->kind === DiscountKind::Fixed && ($applied || $allowance !== null)) {
                $cap = Money::ofMinor((int) $discount->amount_minor, $currency);
                $cap = $allowance === null ? $cap->getMinorAmount()->toInt() : $allowance($cap)->getMinorAmount()->toInt();
                $off = min($off, max(0, $cap + ($applied ? (int) $prior->sum('amount_minor') : 0) - ($taken[$discount->id] ?? 0)));
            }

            $offs[] = ['discount' => $discount, 'off' => $off, 'spends' => ! $applied];
            if ($off > 0) {
                $remaining -= $off;
            }
        }

        return $offs;
    }

    /**
     * What accruing one period at $price would bill this item: the period
     * itself, its options and addons, less its discounts. Writes nothing and
     * spends no discount term, so a preview can quote what accrue() will then
     * charge from the same arithmetic.
     */
    public function quote(SubscriptionItem $item, Price $price, Period $period): Money
    {
        $total = $this->gross($item, $price);
        $minor = $total->getMinorAmount()->toInt();

        if ($minor <= 0) {
            return $total;
        }

        foreach ($this->reductions($item, $minor) as ['off' => $off]) {
            $total = $total->minus(Money::ofMinor(max(0, $off), $total->getCurrency()));
        }

        return $total;
    }

    /** One period at $price with the item's options and addons, before discounts. */
    public function gross(SubscriptionItem $item, Price $price): Money
    {
        $base = $price->amountFor((float) $item->quantity);
        $total = $base;

        foreach ($this->optionAmounts($item, $price) as ['amount' => $amount]) {
            $total = $total->plus($amount);
        }

        foreach ($this->addonAmounts($item, $base, $price, loaded: true) as ['amount' => $amount]) {
            $total = $total->plus($amount);
        }

        return $total;
    }

    /**
     * The item's configurable options priced for one period of $term.
     *
     * @return list<array{option:ItemOption,amount:Money}>
     */
    private function optionAmounts(SubscriptionItem $item, Price $term): array
    {
        $priced = [];

        foreach ($item->options->loadMissing(['price', 'priceOverride']) as $option) {
            if ($option->price_id === null) {
                continue;
            }

            $priced[] = ['option' => $option, 'amount' => $option->price->amountForTerm((float) $option->quantity, $term)];
        }

        return $priced;
    }

    /**
     * The item's active addons priced for one period. A relative addon is a
     * percentage of $base, the period's own base amount. Only a quote reads a
     * loaded `addons` relation; accrual queries, so an addon booked after the
     * load is still billed.
     *
     * @return list<array{addon:Addon,amount:Money,relative:bool}>
     */
    private function addonAmounts(SubscriptionItem $item, Money $base, Price $term, bool $loaded = false): array
    {
        $priced = [];
        $addons = $loaded && $item->relationLoaded('addons')
            ? $item->addons->filter(fn (Addon $addon): bool => $addon->state === ItemState::Active)->loadMissing(['price', 'priceOverride'])
            : $item->addons()->where('state', ItemState::Active->value)->with(['price', 'priceOverride'])->get();

        foreach ($addons as $addon) {
            if ($addon->periodsLeft() === 0) {
                continue;
            }

            $relative = $addon->price->isRelative();

            $priced[] = [
                'addon' => $addon,
                'amount' => $relative ? $addon->price->amountOfBase($base) : $addon->price->amountForTerm((float) $addon->quantity, $term),
                'relative' => $relative,
            ];
        }

        return $priced;
    }

    /**
     * What the item's line discounts take off a period that billed $remaining,
     * in order, each applied to what is left after the ones before it. A
     * discount with no terms left is not offered and spends nothing.
     *
     * @return list<array{discount:Discount,off:int}>
     */
    private function reductions(SubscriptionItem $item, int $remaining): array
    {
        $currency = $item->subscription->currency;
        $offs = [];

        $discounts = $item->relationLoaded('discounts')
            ? $item->discounts
                ->filter(fn (Discount $discount): bool => $discount->state === DiscountState::Active && $discount->target === DiscountTarget::Line)
                ->sortBy([['created_at', 'asc'], ['id', 'asc']])
                ->values()
            : Models::query(Discount::class)
                ->where('item_id', $item->id)
                ->active()
                ->forTarget(DiscountTarget::Line)
                ->orderBy('created_at')
                ->orderBy('id')
                ->get();

        foreach ($discounts as $discount) {
            if (! $discount->hasTermsLeft()) {
                continue;
            }

            $off = $discount->reduce(Money::ofMinor($remaining, $currency))->getMinorAmount()->toInt();
            $offs[] = ['discount' => $discount, 'off' => $off];

            if ($off > 0) {
                $remaining -= $off;
            }
        }

        return $offs;
    }

    /**
     * Reserve a window in the guard table. Returns false if it overlaps one
     * already billed. A pre-check keeps the surrounding transaction alive (a
     * raw EXCLUDE violation would poison it); the DB constraint remains the hard
     * backstop against concurrent races.
     */
    private function reserve(SubscriptionItem $item, Period $period): bool
    {
        $overlaps = Models::query(BillingPeriod::class)
            ->where('item_id', $item->id)
            ->whereNull('dimension_id')
            ->whereRaw('covers && ?::tstzrange', [$period->toRange()])
            ->exists();

        if ($overlaps) {
            return false;
        }

        Models::query(BillingPeriod::class)->create(['item_id' => $item->id, 'covers' => $period]);

        return true;
    }

    private function prorate(PlannedPeriod $pp, Price $price, Money $full): Money
    {
        $cycle = new Period($price->recurrence()->previousStart($pp->period->end), $pp->period->end);

        return $this->prorator->for($cycle, $pp->period->start, $full)->amount();
    }

    private function key(SubscriptionItem $item, PlannedPeriod $pp): string
    {
        return 'acc_'.substr(hash('sha256', $item->id.$pp->kind->value.$pp->period->toRange()), 0, 40);
    }
}
