<?php

declare(strict_types=1);

namespace Meteric\Subscriptions;

use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Meteric\Charges\ChargeAccruer;
use Meteric\Charges\UnusedCharges;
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
use Meteric\Support\Period;

/**
 * Mid-cycle item mutations: addons, configurable options, quantity. An increase
 * is prorated over the item's remaining period as its own itemized charge,
 * discounted as the period was. A reduction takes $downgrade, null reading
 * `meteric.proration.downgrade`: Discard forfeits the unused value, Refund
 * returns it by credit note against the invoice that billed it. Defer is a
 * plan-change policy and is refused here.
 */
final class ItemManager
{
    public function __construct(
        private Clock $clock,
        private Prorator $prorator,
        private ChargeAccruer $accruer,
        private UnusedRefund $refund,
        private UnusedCharges $unused,
    ) {}

    /**
     * Book an addon. If it belongs to a group, the active one in that group is
     * swapped out under $downgrade. Under Refund the replaced member's unused
     * value is returned by credit note. Under Discard the swap is settled as one
     * difference, as an option change is: the new member is charged only what
     * it costs above the one it replaces for the rest of the cycle, and a
     * cheaper member costs nothing until the renewal. An override price
     * (`Price::override()`) books the addon at its amount.
     */
    public function addAddon(SubscriptionItem $item, Price $price, ?string $group = null, float $qty = 1, ?CarbonImmutable $at = null, ?DowngradePolicy $downgrade = null): Addon
    {
        $at ??= $this->clock->now();
        $this->catchUp($item, $at);
        $this->guardRelative($item, $price);
        $discard = $this->policy($downgrade) === DowngradePolicy::Discard;

        return DB::transaction(function () use ($item, $price, $group, $qty, $at, $downgrade, $discard): Addon {
            $replaced = null;

            if ($group !== null) {
                foreach ($item->addons()->where('group_key', $group)->where('state', ItemState::Active->value)->get() as $old) {
                    if ($discard) {
                        $value = $this->addonFull($item, $old->price, (float) $old->quantity);
                        $replaced = $replaced?->plus($value) ?? $value;
                        $this->unused->discard($item, 'addon', $old->id, $this->addonFull($item, $price, $qty), $at);
                        $old->forceFill(['state' => ItemState::Canceled])->save();

                        continue;
                    }
                    $this->removeAddon($old, $at, $downgrade);
                }
            }

            $addon = Models::query(Addon::class)->create([
                'item_id' => $item->id,
                'product_id' => $price->product_id,
                ...$price->placement(),
                'group_key' => $group,
                'quantity' => $qty,
                'state' => ItemState::Active,
            ]);

            $desc = $price->isRelative() ? $price->percentLabel().'% of '.($item->product->name ?? 'plan') : ($price->product->name ?? 'Addon');
            $delta = $this->addonFull($item, $price, $qty);
            $delta = $replaced === null ? $delta : $delta->minus($replaced);

            if ($delta->isPositive()) {
                $this->chargeChange($item, 'addon', $addon->id, LineKind::Addon, $delta, $desc, $at);
            }

            // One-time setup fee, charged once when the addon is booked.
            if ($price->hasSetupFee()) {
                $this->charge($item, 'addon', $addon->id, LineKind::Setup, $price->setupFee(), ($price->product->name ?? 'Addon').' setup');
            }

            return $addon;
        });
    }

    /**
     * Book an addon that bills $periods whole periods and then ends, such as an
     * instalment. Nothing is billed now: the first comes with the next period
     * billed whole or to its end, which in arrears is the running one.
     */
    public function addAddonForPeriods(SubscriptionItem $item, Price $price, int $periods, ?string $group = null, float $qty = 1, ?CarbonImmutable $at = null): Addon
    {
        if ($periods < 1) {
            throw new \InvalidArgumentException('An addon has to run for at least one period.');
        }
        if (! $price->isRecurring() || $price->isRelative() || $price->hasSetupFee()) {
            throw new \InvalidArgumentException('An addon with a number of periods needs a recurring price of its own without a setup fee.');
        }
        if ($price->currency !== $item->price->currency || $price->interval !== $item->price->interval || $price->interval_count !== $item->price->interval_count) {
            throw new \InvalidArgumentException("An addon with a number of periods has to be priced on the item's currency and term.");
        }

        $this->renewDue($item, $at ?? $this->clock->now());

        if ($group !== null && $item->addons()->where('group_key', $group)->where('state', ItemState::Active->value)->exists()) {
            throw new \InvalidArgumentException("The item already has an addon in the group {$group}.");
        }

        return Models::query(Addon::class)->create([
            'item_id' => $item->id,
            'product_id' => $price->product_id,
            ...$price->placement(),
            'group_key' => $group,
            'quantity' => $qty,
            'periods' => $periods,
            'state' => ItemState::Active,
        ]);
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

    /** Remove an addon mid-cycle. Its unused value is refunded or forfeited under $downgrade. */
    public function removeAddon(Addon $addon, ?CarbonImmutable $at = null, ?DowngradePolicy $downgrade = null): void
    {
        if ($addon->state !== ItemState::Active) {
            throw new \InvalidArgumentException("Addon {$addon->id} is not active.");
        }

        $at ??= $this->clock->now();
        $item = $addon->item;
        $this->catchUp($item, $at);
        $price = $addon->price;

        if ($this->policy($downgrade) === DowngradePolicy::Refund) {
            $this->refund->issue($item, $this->prorate($item, $this->addonFull($item, $price, (float) $addon->quantity), $at),
                'Removed '.($price->product->name ?? 'addon'));
        } else {
            $this->unused->discard($item, 'addon', $addon->id, null, $at);
        }

        $addon->forceFill(['state' => ItemState::Canceled])->save();
    }

    /**
     * Change a booked addon's quantity. The difference between the two period
     * totals is prorated over what is left of the cycle: a charge going up,
     * refunded or forfeited under $downgrade going down. A relative addon
     * ignores its quantity, so only the row changes.
     */
    public function setAddonQuantity(Addon $addon, float $qty, ?CarbonImmutable $at = null, ?DowngradePolicy $downgrade = null): Addon
    {
        if ($addon->state !== ItemState::Active) {
            throw new \InvalidArgumentException("Addon {$addon->id} is not active.");
        }

        $at ??= $this->clock->now();
        $this->catchUp($addon->item, $at);
        $refund = $this->policy($downgrade) === DowngradePolicy::Refund;

        return DB::transaction(function () use ($addon, $qty, $at, $refund): Addon {
            $item = $addon->item;
            $price = $addon->price;

            if (! $price->isRelative()) {
                $delta = $price->amountForQuantity($qty)->minus($price->amountForQuantity((float) $addon->quantity));

                if ($delta->isPositive()) {
                    $this->chargeChange($item, 'addon', $addon->id, LineKind::Addon, $delta, $price->product->name ?? 'Addon', $at);
                } elseif ($delta->isNegative() && $refund) {
                    $this->refund->issue($item, $this->prorate($item, $delta->abs(), $at), $price->product->name ?? 'Addon');
                } elseif ($delta->isNegative()) {
                    $this->unused->discard($item, 'addon', $addon->id, $price->amountForQuantity($qty), $at);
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
        $this->catchUp($item, $at);
        $refund = $this->policy($downgrade) === DowngradePolicy::Refund;

        if ($min !== null && $qty < $min) {
            throw new \InvalidArgumentException("Option {$key} quantity {$qty} is below the minimum {$min}.");
        }
        if ($max !== null && $qty > $max) {
            throw new \InvalidArgumentException("Option {$key} quantity {$qty} is above the maximum {$max}.");
        }

        return DB::transaction(function () use ($item, $key, $value, $type, $price, $qty, $at, $min, $max, $label, $refund): ItemOption {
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
                ['type' => $type, 'value' => $value, 'label' => $label, ...($price?->placement() ?? ['price_id' => null, 'price_override_id' => null]), 'quantity' => $qty, 'min_qty' => $min, 'max_qty' => $max],
            );

            // One-time setup fee, charged once when the option is first added.
            if ($price !== null && $existing === null && $price->hasSetupFee()) {
                $this->charge($item, 'item_option', $option->id, LineKind::Setup, $price->setupFee(), ucfirst($key).' setup');
            }

            // The difference between the two totals (correct for volume tiers,
            // allowance, and blocks), prorated over what is left of the cycle.
            $delta = match (true) {
                $now !== null && $was !== null => $now->minus($was),
                $now !== null => $now,
                $was !== null => $was->negated(),
                default => null,
            };

            if ($delta?->isPositive()) {
                $this->chargeChange($item, 'item_option', $option->id, LineKind::Option, $delta, ucfirst($key), $at);
            } elseif ($delta?->isNegative() && $refund) {
                $this->refund->issue($item, $this->prorate($item, $delta->abs(), $at), ucfirst($key));
            } elseif ($delta?->isNegative()) {
                $this->unused->discard($item, 'item_option', $option->id, $now, $at);
            }

            return $option;
        });
    }

    /**
     * Remove a configurable option from an item. Its prorated unused value is
     * refunded or forfeited under $downgrade, and the row is deleted so no later
     * renewal bills it. Charges already billed keep their origin id.
     */
    public function removeOption(SubscriptionItem $item, string $key, ?CarbonImmutable $at = null, ?DowngradePolicy $downgrade = null): void
    {
        $option = $item->options()->where('key', $key)->first();
        if ($option === null) {
            throw new \InvalidArgumentException("Option {$key} is not set on item {$item->id}.");
        }

        $at ??= $this->clock->now();
        $this->catchUp($item, $at);
        $refund = $this->policy($downgrade) === DowngradePolicy::Refund;

        DB::transaction(function () use ($item, $option, $key, $at, $refund): void {
            $was = $option->price?->amountForTerm((float) $option->quantity, $item->price);

            if ($refund && $was?->isPositive()) {
                $this->refund->issue($item, $this->prorate($item, $was, $at), ucfirst($key));
            } elseif (! $refund) {
                $this->unused->discard($item, 'item_option', $option->id, null, $at);
            }

            $option->delete();
        });
    }

    /**
     * Select a catalog option value (dropdown/radio/quantity/toggle). Resolves
     * the option's key, type, bounds, and the value's Price, then sets it.
     * $overrideMinor bills that amount per period of the value's price instead.
     */
    public function chooseOption(SubscriptionItem $item, ProductOptionValue $value, float $qty = 1, ?CarbonImmutable $at = null, ?DowngradePolicy $downgrade = null, ?int $overrideMinor = null): ItemOption
    {
        $option = $value->option;
        $price = $value->priceFor($item->price);
        if (! $value->isBookable()) {
            throw new CatalogRowInactive("Option {$option->key} value {$value->value} is no longer offered.");
        }

        return $this->setOption(
            $item, $option->key, $value->value, $option->type->value,
            $overrideMinor === null ? $price : $price?->override($overrideMinor), $qty, $at, $option->min_qty, $option->max_qty, $value->label ?? $value->value, $downgrade,
        );
    }

    /**
     * Change the base quantity of an item. The difference between the two
     * period totals, so tiers price both sides, is prorated over what is left
     * of the cycle: charged going up, refunded or forfeited under $downgrade
     * going down.
     */
    public function setQuantity(SubscriptionItem $item, float $newQty, ?CarbonImmutable $at = null, ?DowngradePolicy $downgrade = null): SubscriptionItem
    {
        $at ??= $this->clock->now();
        $this->catchUp($item, $at);
        $refund = $this->policy($downgrade) === DowngradePolicy::Refund;

        return DB::transaction(function () use ($item, $newQty, $at, $refund): SubscriptionItem {
            $delta = $item->price->amountFor($newQty)->minus($item->price->amountFor((float) $item->quantity));

            if ($delta->isPositive()) {
                $this->chargeChange($item, 'subscription_item', $item->id, LineKind::Prorated, $delta, 'Quantity change', $at);
            } elseif ($delta->isNegative() && $refund) {
                $this->refund->issue($item, $this->prorate($item, $delta->abs(), $at), 'Quantity change');
            } elseif ($delta->isNegative()) {
                $this->unused->discard($item, 'subscription_item', $item->id, $item->price->amountFor($newQty), $at);
            }

            $item->forceFill(['quantity' => $newQty])->save();

            return $item->refresh();
        });
    }

    /** The policy a reduction takes. Null reads `meteric.proration.downgrade`. */
    private function policy(?DowngradePolicy $policy): DowngradePolicy
    {
        $policy ??= DowngradePolicy::configured();

        if (! in_array($policy, [DowngradePolicy::Discard, DowngradePolicy::Refund], true)) {
            throw new \InvalidArgumentException("Item changes take Discard or Refund, not {$policy->value}.");
        }

        return $policy;
    }

    /**
     * A renewal that is due runs first, so the change lands in the period it
     * happens in; then an in-arrears item bills what it delivered up to $at.
     */
    private function catchUp(SubscriptionItem $item, CarbonImmutable $at): void
    {
        $this->renewDue($item, $at);
        $this->accruer->settle($item, $at, ChargeReason::Change);
    }

    private function renewDue(SubscriptionItem $item, CarbonImmutable $at): void
    {
        if ($item->current_period !== null && $item->current_period->end <= $at) {
            app(SubscriptionManager::class)->renew($item->subscription, $at);
            $item->refresh();
        }
    }

    /** The rest of `current_period`, which is as far as a Refund reaches. */
    private function prorate(SubscriptionItem $item, Money $full, CarbonImmutable $at): Money
    {
        // In arrears a change bills nothing now: settle() charged the old setup up to
        // $at, and the period end bills the new one from there. A trial has billed
        // nothing, and its first period bills the item as it then stands.
        if ($this->accruer->inArrears($item) || $item->subscription->onTrialAt($at)) {
            return $full->multipliedBy(0);
        }

        $period = $item->current_period;
        if ($period === null) {
            return $full;
        }

        return $this->prorator->for($period, $at, $full)->amount();
    }

    /**
     * Charge a change worth $full per period, one charge per paid period. Each
     * keeps the whole period as `covers`, so repricing and the invoice read it
     * as that period's, and records in `metadata.from` the instant it bills
     * from, which is what `unusedCharges()` prorates over.
     */
    private function chargeChange(SubscriptionItem $item, string $originType, string $originId, LineKind $kind, Money $full, string $desc, CarbonImmutable $at): void
    {
        foreach ($this->accruer->changeWindows($item, $full, $at) as $window) {
            $this->accruer->discountChange($item, [
                $this->charge($item, $originType, $originId, $kind, $window->amount, $desc, $window->covers, ['from' => $at->toIso8601String()]),
            ]);
        }
    }

    /** @param  array<string, mixed>  $metadata */
    private function charge(SubscriptionItem $item, string $originType, string $originId, LineKind $kind, Money $amount, string $desc, ?Period $covers = null, array $metadata = []): Charge
    {
        return Charge::pendingForItem($item, [
            ...($metadata === [] ? [] : ['metadata' => $metadata]),
            'origin_type' => $originType,
            'origin_id' => $originId,
            'kind' => $kind,
            'description' => $desc,
            'quantity' => 1,
            'unit_minor' => $amount->getMinorAmount()->toInt(),
            'amount_minor' => $amount->getMinorAmount()->toInt(),
            'covers' => $covers,
            'idempotency_key' => 'item_'.Str::uuid()->toString(),
        ], ChargeReason::Change);
    }
}
