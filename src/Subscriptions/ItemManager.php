<?php

declare(strict_types=1);

namespace Meteric\Subscriptions;

use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Meteric\Charges\ChargeAccruer;
use Meteric\Contracts\Clock;
use Meteric\Enums\ChargeReason;
use Meteric\Enums\DowngradePolicy;
use Meteric\Enums\ItemState;
use Meteric\Enums\LineKind;
use Meteric\Exceptions\CatalogRowInactive;
use Meteric\Models\Addon;
use Meteric\Models\Charge;
use Meteric\Models\ItemOption;
use Meteric\Models\Price;
use Meteric\Models\ProductOptionValue;
use Meteric\Models\SubscriptionItem;
use Meteric\Proration\Prorator;
use Meteric\Support\Models;

/**
 * Mid-cycle item mutations — addons, configurable options, quantity. Each change
 * is prorated over the item's remaining period and produces its own itemized
 * charge (or credit), so the invoice breakdown stays line-by-line.
 *
 * A reduction credits the unused value by default. Passing
 * DowngradePolicy::Discard drops the credit instead, so the unused value is
 * forfeited. Defer and Refund are plan-change policies and are refused here.
 */
final class ItemManager
{
    public function __construct(
        private Clock $clock,
        private Prorator $prorator,
        private ChargeAccruer $accruer,
    ) {}

    /**
     * Book an addon. If it belongs to a group, the active one in that group is
     * swapped out under $downgrade. Under Discard the swap is settled as one
     * difference, as an option change is: the new member is charged only what
     * it costs above the one it replaces for the rest of the cycle, and a
     * cheaper member costs nothing until the renewal.
     */
    public function addAddon(SubscriptionItem $item, Price $price, ?string $group = null, float $qty = 1, ?CarbonImmutable $at = null, ?DowngradePolicy $downgrade = null): Addon
    {
        $at ??= $this->clock->now();
        $this->accruer->settle($item, $at, ChargeReason::Change);
        $this->guardRelative($item, $price);
        $credits = $this->credits($downgrade);

        return DB::transaction(function () use ($item, $price, $group, $qty, $at, $downgrade, $credits): Addon {
            $replaced = null;

            if ($group !== null) {
                foreach ($item->addons()->where('group_key', $group)->where('state', ItemState::Active->value)->get() as $old) {
                    if (! $credits) {
                        $value = $this->prorate($item, $this->addonFull($item, $old->price, (float) $old->quantity), $at);
                        $replaced = $replaced === null ? $value : $replaced->plus($value);
                    }
                    $this->removeAddon($old, $at, $downgrade);
                }
            }

            $addon = Models::query(Addon::class)->create([
                'item_id' => $item->id,
                'product_id' => $price->product_id,
                'price_id' => $price->id,
                'group_key' => $group,
                'quantity' => $qty,
                'state' => ItemState::Active,
            ]);

            $desc = $price->isRelative() ? $price->percentLabel().'% of '.($item->product->name ?? 'plan') : ($price->product->name ?? 'Addon');
            $owed = $this->prorate($item, $this->addonFull($item, $price, $qty), $at);

            if ($replaced === null) {
                $this->charge($item, 'addon', $addon->id, LineKind::Addon, $owed, $desc, from: $at);
            } elseif ($owed->isGreaterThan($replaced)) {
                $this->charge($item, 'addon', $addon->id, LineKind::Addon, $owed->minus($replaced), $desc, from: $at);
            }

            // One-time setup fee, charged once when the addon is booked.
            if ($price->hasSetupFee()) {
                $this->charge($item, 'addon', $addon->id, LineKind::Setup, $price->setupFee(), ($price->product->name ?? 'Addon').' setup', covers: false);
            }

            return $addon;
        });
    }

    /** An addon's value for one full period: a share of the base when relative. */
    private function addonFull(SubscriptionItem $item, Price $price, float $qty): Money
    {
        return $price->isRelative() ? $price->amountOfBase($item->periodAmount()) : $price->amountForQuantity($qty);
    }

    /** A relative addon needs a recurring base in the same currency to take a percentage of. */
    private function guardRelative(SubscriptionItem $item, Price $price): void
    {
        if (! $price->isRelative()) {
            return;
        }
        if ($item->price->pricing_model->isUsageBased()) {
            throw new \InvalidArgumentException('A relative addon needs a recurring base price, not a usage-based one.');
        }
        if ($price->currency !== $item->price->currency) {
            throw new \InvalidArgumentException("Relative addon currency {$price->currency} must match the base {$item->price->currency}.");
        }
    }

    /** Remove an addon mid-cycle, crediting the unused portion unless $downgrade discards it. */
    public function removeAddon(Addon $addon, ?CarbonImmutable $at = null, ?DowngradePolicy $downgrade = null): void
    {
        $at ??= $this->clock->now();
        $this->accruer->settle($addon->item, $at, ChargeReason::Change);
        $item = $addon->item;
        $price = $addon->price;
        $full = $this->addonFull($item, $price, (float) $addon->quantity);

        if ($this->credits($downgrade)) {
            $this->charge($item, 'addon', $addon->id, LineKind::Credit,
                $this->prorate($item, $full, $at)->negated(),
                'Removed '.($price->product->name ?? 'addon'), from: $at);
        }

        $addon->forceFill(['state' => ItemState::Canceled])->save();
    }

    /**
     * Change a booked addon's quantity. The difference between the two period
     * totals is prorated over what is left of the cycle: a charge going up, a
     * credit going down unless $downgrade discards it. A relative addon
     * ignores its quantity, so only the row changes.
     */
    public function setAddonQuantity(Addon $addon, float $qty, ?CarbonImmutable $at = null, ?DowngradePolicy $downgrade = null): Addon
    {
        $at ??= $this->clock->now();
        $this->accruer->settle($addon->item, $at, ChargeReason::Change);
        $credits = $this->credits($downgrade);

        if ($addon->state !== ItemState::Active) {
            throw new \InvalidArgumentException("Addon {$addon->id} is not active.");
        }

        return DB::transaction(function () use ($addon, $qty, $at, $credits): Addon {
            $item = $addon->item;
            $price = $addon->price;

            if (! $price->isRelative()) {
                $delta = $price->amountForQuantity($qty)->minus($price->amountForQuantity((float) $addon->quantity));

                if ($delta->isPositive() || ($delta->isNegative() && $credits)) {
                    $prorated = $this->prorate($item, $delta->abs(), $at);
                    $up = $delta->isPositive();
                    $this->charge($item, 'addon', $addon->id, $up ? LineKind::Addon : LineKind::Credit,
                        $up ? $prorated : $prorated->negated(), $price->product->name ?? 'Addon', from: $at);
                }
            }

            $addon->forceFill(['quantity' => $qty])->save();

            return $addon->refresh();
        });
    }

    /**
     * Set a configurable option (e.g. gameserver slots). Prorates the price delta
     * for the current cycle; the option then recurs every renewal via the accruer.
     * Quantity options honour optional min/max bounds. A one-time setup fee on the
     * price is charged once, when the option is first added.
     */
    public function setOption(SubscriptionItem $item, string $key, string $value, string $type, ?Price $price = null, float $qty = 1, ?CarbonImmutable $at = null, ?float $min = null, ?float $max = null, ?string $label = null, ?DowngradePolicy $downgrade = null): ItemOption
    {
        $at ??= $this->clock->now();
        $this->accruer->settle($item, $at, ChargeReason::Change);
        $credits = $this->credits($downgrade);

        if ($min !== null && $qty < $min) {
            throw new \InvalidArgumentException("Option {$key} quantity {$qty} is below the minimum {$min}.");
        }
        if ($max !== null && $qty > $max) {
            throw new \InvalidArgumentException("Option {$key} quantity {$qty} is above the maximum {$max}.");
        }

        return DB::transaction(function () use ($item, $key, $value, $type, $price, $qty, $at, $min, $max, $label, $credits): ItemOption {
            $existing = $item->options()->where('key', $key)->first();
            $oldQty = (float) ($existing->quantity ?? 0);

            // What the option costs now, and what it cost before. The old total
            // comes from the price the option was actually on, not from the new
            // price at the old quantity: a choice option changes price when its
            // value changes, and reading the old total off the new price would
            // find no difference and charge nothing.
            $was = $existing?->price?->amountForTerm($oldQty, $item->price);
            $now = $price?->amountForTerm($qty, $item->price);

            $option = Models::query(ItemOption::class)->updateOrCreate(
                ['item_id' => $item->id, 'key' => $key],
                ['type' => $type, 'value' => $value, 'label' => $label, 'price_id' => $price?->id, 'quantity' => $qty, 'min_qty' => $min, 'max_qty' => $max],
            );

            // One-time setup fee, charged once when the option is first added.
            if ($price !== null && $existing === null && $price->hasSetupFee()) {
                $this->charge($item, 'item_option', $option->id, LineKind::Setup, $price->setupFee(), ucfirst($key).' setup', covers: false);
            }

            // The difference between the two totals (correct for volume tiers,
            // allowance, and blocks), prorated over what is left of the cycle.
            $delta = match (true) {
                $now !== null && $was !== null => $now->minus($was),
                $now !== null => $now,
                $was !== null => $was->negated(),
                default => null,
            };

            if ($delta !== null && ($delta->isPositive() || ($delta->isNegative() && $credits))) {
                $prorated = $this->prorate($item, $delta->abs(), $at);
                $up = $delta->isPositive();
                $this->charge($item, 'item_option', $option->id, $up ? LineKind::Option : LineKind::Credit, $up ? $prorated : $prorated->negated(), ucfirst($key), from: $at);
            }

            return $option;
        });
    }

    /**
     * Select a catalog option value (dropdown/radio/quantity/toggle). Resolves
     * the option's key, type, bounds, and the value's Price, then sets it.
     */
    public function chooseOption(SubscriptionItem $item, ProductOptionValue $value, float $qty = 1, ?CarbonImmutable $at = null, ?DowngradePolicy $downgrade = null): ItemOption
    {
        $option = $value->option;
        if (! $value->isBookable()) {
            throw new CatalogRowInactive("Option {$option->key} value {$value->value} is no longer offered.");
        }

        return $this->setOption(
            $item, $option->key, $value->value, $option->type->value,
            $value->priceFor($item->price), $qty, $at, $option->min_qty, $option->max_qty, $value->label ?? $value->value, $downgrade,
        );
    }

    /** Change the base quantity of an item, prorating the difference. A decrease credits unless $downgrade discards it. */
    public function setQuantity(SubscriptionItem $item, float $newQty, ?CarbonImmutable $at = null, ?DowngradePolicy $downgrade = null): SubscriptionItem
    {
        $at ??= $this->clock->now();
        $this->accruer->settle($item, $at, ChargeReason::Change);
        $delta = $newQty - (float) $item->quantity;
        $credits = $this->credits($downgrade);

        return DB::transaction(function () use ($item, $newQty, $delta, $at, $credits): SubscriptionItem {
            if ($delta > 0 || ($delta < 0 && $credits)) {
                $deltaFull = $item->price->amountFor(abs($delta));
                $prorated = $this->prorate($item, $deltaFull, $at);
                $amount = $delta > 0 ? $prorated : $prorated->negated();
                $kind = $delta > 0 ? LineKind::Prorated : LineKind::Credit;
                $this->charge($item, 'subscription_item', $item->id, $kind, $amount, 'Quantity change', from: $at);
            }

            $item->forceFill(['quantity' => $newQty])->save();

            return $item->refresh();
        });
    }

    /** Whether a reduction writes a credit. Null reads `meteric.proration.downgrade`. */
    private function credits(?DowngradePolicy $policy): bool
    {
        $policy ??= DowngradePolicy::configured();

        return match ($policy) {
            DowngradePolicy::Credit => true,
            DowngradePolicy::Discard => false,
            default => throw new \InvalidArgumentException("Item changes take Credit or Discard, not {$policy->value}."),
        };
    }

    private function prorate(SubscriptionItem $item, Money $full, CarbonImmutable $at): Money
    {
        // In arrears a change bills nothing now: settle() charged the old setup up to
        // $at, and the period end bills the new one from there.
        if ($this->accruer->inArrears($item)) {
            return $full->multipliedBy(0);
        }

        $period = $item->current_period;
        if ($period === null) {
            return $full;
        }

        return $this->prorator->for($period, $at, $full)->amount();
    }

    /**
     * A mid-period charge keeps the whole period as `covers`, so repricing and
     * the invoice read it as that period's, and records in `metadata.from` the
     * instant it bills from, which is what `unusedCharges()` prorates over.
     */
    private function charge(SubscriptionItem $item, string $originType, string $originId, LineKind $kind, Money $amount, string $desc, bool $covers = true, ?CarbonImmutable $from = null): void
    {
        if ($amount->isZero()) {
            return;
        }

        Charge::pendingForItem($item, [
            ...($covers && $from !== null ? ['metadata' => ['from' => $from->toIso8601String()]] : []),
            'origin_type' => $originType,
            'origin_id' => $originId,
            'kind' => $kind,
            'description' => $desc,
            'quantity' => 1,
            'unit_minor' => $amount->getMinorAmount()->toInt(),
            'amount_minor' => $amount->getMinorAmount()->toInt(),
            'covers' => $covers ? $item->current_period : null,
            'idempotency_key' => 'item_'.Str::uuid()->toString(),
        ], ChargeReason::Change);
    }
}
