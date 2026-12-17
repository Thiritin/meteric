<?php

declare(strict_types=1);

namespace Meteric\Usage;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Meteric\Contracts\UsageAllowance;
use Meteric\Contracts\UsageGate;
use Meteric\Enums\Aggregation;
use Meteric\Enums\BillingMode;
use Meteric\Enums\ChargeReason;
use Meteric\Enums\ChargeState;
use Meteric\Enums\LineKind;
use Meteric\Models\BillingPeriod;
use Meteric\Models\Charge;
use Meteric\Models\MeterDimension;
use Meteric\Models\SubscriptionItem;
use Meteric\Models\UsageRecord;
use Meteric\Support\Models;
use Meteric\Support\Period;

/**
 * Metered/hourly billing. Usage is reported as UsageRecords, then rolled up at
 * period close into in-arrears Charges (one per dimension), applying the
 * dimension's included allowance and cap. The billing-period guard (keyed by
 * dimension) prevents billing the same window twice.
 */
final class UsageRollup
{
    /** Report usage for a metered dimension. Idempotent on the supplied key. */
    public function record(
        SubscriptionItem $item,
        string $dimensionKey,
        float $quantity,
        ?CarbonImmutable $occurredAt = null,
        ?string $idempotencyKey = null,
        ?string $source = null,
    ): UsageRecord {
        $dimension = $this->dimension($item, $dimensionKey);

        return Models::query(UsageRecord::class)->firstOrCreate(
            ['idempotency_key' => $idempotencyKey ?? (string) Str::uuid()],
            [
                'item_id' => $item->id,
                'dimension_id' => $dimension->id,
                'quantity' => $quantity,
                'occurred_at' => $occurredAt ?? now(),
                'source' => $source,
            ],
        );
    }

    /**
     * Close a usage window for an item: aggregate unbilled records per dimension,
     * bill the overage, and stamp the records as billed. An item the UsageGate
     * refuses is not billed and its records stay unbilled.
     *
     * @return list<Charge>
     */
    public function rollup(SubscriptionItem $item, Period $period): array
    {
        if (! $this->bills($item)) {
            return [];
        }

        $created = [];

        return DB::transaction(function () use ($item, $period, &$created): array {
            foreach ($this->rate($item, $period) as $rated) {
                /** @var MeterDimension $dimension */
                $dimension = $rated['dimension'];
                $records = $rated['records'];
                $used = $rated['used'];

                if (! $this->reserve($item, $dimension->id, $period)) {
                    $late = $this->billLate($item, $dimension, $period, $records);
                    if ($late !== null) {
                        $created[] = $late;
                    }

                    continue;
                }

                $amount = $rated['amount'];
                $charge = Charge::pendingForItem($item, [
                    'dimension_id' => $dimension->id,
                    'title' => $item->lineTitle($dimension->product),
                    'kind' => LineKind::Usage,
                    'billing_mode' => BillingMode::InArrears,
                    'description' => sprintf("%s: %s %s\n%s", ucfirst($dimension->key), $this->trim($used), $dimension->unit, $period->label()),
                    'quantity' => $dimension->billedUnits($used),  // blocks when block_size set, else overage units
                    'unit' => $dimension->unit,                    // GB, hours, ...
                    'unit_rate' => $this->unitRate($item, $dimension),
                    'amount_minor' => $amount->getMinorAmount()->toInt(),
                    'currency' => $dimension->currency,
                    'covers' => $period,
                    'metadata' => [
                        'dimension' => $dimension->key,
                        'used' => $used,
                        'unit' => $dimension->unit,
                        'included' => $dimension->included_qty,
                        'overage' => $dimension->overage($used),
                        'block_size' => $dimension->block_size,
                    ],
                    // Deterministic key: a retry of the same window+dimension
                    // collides on the unique index instead of billing a second
                    // charge, backing up the billing-period guard.
                    'idempotency_key' => 'usage_'.substr(hash('sha256', $item->id.$dimension->id.$period->toRange()), 0, 34),
                ], ChargeReason::Usage);

                Models::query(UsageRecord::class)->whereIn('id', $records->pluck('id'))->update(['charge_id' => $charge->id]);
                $created[] = $charge;
            }

            return $created;
        });
    }

    /**
     * Usage recorded for a window that was already billed. The window is rated
     * again over all its records so the allowance, cap and blocks hold, and the
     * difference to what its earlier charges billed becomes a late charge on the
     * next document. With nothing more to bill the records join the existing
     * charge, so they leave the unbilled pool.
     *
     * @param  Collection<int, UsageRecord>  $late
     */
    private function billLate(SubscriptionItem $item, MeterDimension $dimension, Period $period, Collection $late): ?Charge
    {
        $earlier = Models::query(Charge::class)
            ->where('origin_id', $item->id)
            ->where('dimension_id', $dimension->id)
            ->where('kind', LineKind::Usage->value)
            ->where('state', '!=', ChargeState::Void->value)
            ->whereRaw('covers && ?::tstzrange', [$period->toRange()])
            ->orderBy('created_at')->orderBy('id')
            ->get();

        if ($earlier->isEmpty()) {
            return null;
        }

        $all = Models::query(UsageRecord::class)
            ->where('item_id', $item->id)
            ->where('dimension_id', $dimension->id)
            ->whereRaw('occurred_at >= ? AND occurred_at < ?', [$period->start, $period->end])
            ->orderBy('occurred_at')
            ->get();
        $used = $this->aggregate($all->pluck('quantity')->all(), $dimension->aggregation);
        $amount = $this->charged($item, $dimension->amountFor($used))->getMinorAmount()->toInt() - (int) $earlier->sum('amount_minor');

        if ($amount <= 0) {
            Models::query(UsageRecord::class)->whereIn('id', $late->pluck('id'))->update(['charge_id' => $earlier->first()->id]);

            return null;
        }

        $charge = Charge::pendingForItem($item, [
            'dimension_id' => $dimension->id,
            'title' => $item->lineTitle($dimension->product),
            'kind' => LineKind::Usage,
            'billing_mode' => BillingMode::InArrears,
            'description' => sprintf("%s: %s %s\n%s", ucfirst($dimension->key), $this->trim($used), $dimension->unit, $period->label()),
            'quantity' => max(0.0, $dimension->billedUnits($used) - (float) $earlier->sum('quantity')),
            'unit' => $dimension->unit,
            'unit_rate' => $this->unitRate($item, $dimension),
            'amount_minor' => $amount,
            'currency' => $dimension->currency,
            'covers' => $period,
            'metadata' => [
                'dimension' => $dimension->key,
                'used' => $used,
                'unit' => $dimension->unit,
                'included' => $dimension->included_qty,
                'overage' => $dimension->overage($used),
                'block_size' => $dimension->block_size,
                'late' => true,
            ],
            // Keyed on the late records, so a retry of the same batch collides
            // instead of billing twice.
            'idempotency_key' => 'usage_late_'.substr(hash('sha256', $item->id.$dimension->id.$period->toRange().$late->pluck('id')->sort()->implode(',')), 0, 29),
        ], ChargeReason::Usage);

        Models::query(UsageRecord::class)->whereIn('id', $late->pluck('id'))->update(['charge_id' => $charge->id]);

        return $charge;
    }

    /**
     * What the window's unbilled usage is worth, per dimension, writing
     * nothing. rollup() bills exactly this, so a preview and the charge that
     * follows it are one calculation.
     *
     * Dimensions are discovered from the usage itself, not the item's current
     * product, so usage recorded before a plan change still rates.
     *
     * @return list<array{dimension:MeterDimension,records:Collection<int,UsageRecord>,used:float,amount:Money}>
     */
    public function rate(SubscriptionItem $item, Period $period): array
    {
        $dimensionIds = Models::query(UsageRecord::class)->unbilled()
            ->where('item_id', $item->id)
            ->whereRaw('occurred_at >= ? AND occurred_at < ?', [$period->start, $period->end])
            ->distinct()->pluck('dimension_id');

        $rated = [];

        foreach ($dimensionIds as $dimensionId) {
            $dimension = $this->allowed($item, Models::query(MeterDimension::class)->findOrFail($dimensionId));
            $records = Models::query(UsageRecord::class)->unbilled()
                ->where('item_id', $item->id)
                ->where('dimension_id', $dimension->id)
                ->whereRaw('occurred_at >= ? AND occurred_at < ?', [$period->start, $period->end])
                ->orderBy('occurred_at')   // so 'last' aggregation takes the latest report
                ->get();

            if ($records->isEmpty()) {
                continue;
            }

            $used = $this->aggregate($records->pluck('quantity')->all(), $dimension->aggregation);

            $rated[] = [
                'dimension' => $dimension,
                'records' => $records,
                'used' => $used,
                'amount' => $this->charged($item, $dimension->amountFor($used)),
            ];
        }

        return $rated;
    }

    /** A rated amount at the share of usage the item's price pays (`Price::override()`). */
    private function charged(SubscriptionItem $item, Money $amount): Money
    {
        $percent = $item->price?->usagePercent();

        return $percent === null ? $amount : $amount->multipliedBy(BigDecimal::of($percent)->dividedBy(100, 10), RoundingMode::HALF_UP);
    }

    /** The dimension's unit rate at the share of usage the item's price pays. */
    private function unitRate(SubscriptionItem $item, MeterDimension $dimension): ?string
    {
        $rate = $dimension->unitRate();
        $percent = $item->price?->usagePercent();
        if ($rate === null || $percent === null) {
            return $rate;
        }

        return (string) BigDecimal::of($rate)->multipliedBy($percent)->dividedBy(100, 8, RoundingMode::HALF_UP);
    }

    /** The dimension carrying the allowance the bound UsageAllowance gives this item. Never saved. */
    private function allowed(SubscriptionItem $item, MeterDimension $dimension): MeterDimension
    {
        if (app()->bound(UsageAllowance::class)) {
            $dimension->included_qty = app(UsageAllowance::class)->includedFor($item, $dimension);
        }

        return $dimension;
    }

    /** Whether the bound UsageGate lets the item's usage be charged. */
    public function bills(SubscriptionItem $item): bool
    {
        return ! app()->bound(UsageGate::class) || app(UsageGate::class)->billsUsage($item);
    }

    private function dimension(SubscriptionItem $item, string $key): MeterDimension
    {
        return Models::query(MeterDimension::class)
            ->where('product_id', $item->product_id)
            ->where('key', $key)
            ->firstOrFail();
    }

    /** Format a usage quantity without trailing zeros: 1500.000000 → "1500". */
    private function trim(float $value): string
    {
        return rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');
    }

    /** @param list<float|string> $values */
    private function aggregate(array $values, Aggregation $how): float
    {
        $nums = array_map('floatval', $values);

        return match ($how) {
            Aggregation::Sum => array_sum($nums),
            Aggregation::Max => $nums === [] ? 0.0 : max($nums),
            Aggregation::Last => $nums === [] ? 0.0 : end($nums),
        };
    }

    private function reserve(SubscriptionItem $item, string $dimensionId, Period $period): bool
    {
        $overlaps = Models::query(BillingPeriod::class)
            ->where('item_id', $item->id)
            ->where('dimension_id', $dimensionId)
            ->whereRaw('covers && ?::tstzrange', [$period->toRange()])
            ->exists();

        if ($overlaps) {
            return false;
        }

        Models::query(BillingPeriod::class)->create(['item_id' => $item->id, 'dimension_id' => $dimensionId, 'covers' => $period]);

        return true;
    }
}
