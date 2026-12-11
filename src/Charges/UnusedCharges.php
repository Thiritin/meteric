<?php

declare(strict_types=1);

namespace Meteric\Charges;

use Brick\Math\RoundingMode;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Meteric\Contracts\Clock;
use Meteric\Enums\ChargeState;
use Meteric\Enums\CreditState;
use Meteric\Enums\InvoiceState;
use Meteric\Enums\LineKind;
use Meteric\Models\Addon;
use Meteric\Models\Charge;
use Meteric\Models\CreditNote;
use Meteric\Models\CreditNoteLine;
use Meteric\Models\InvoiceLine;
use Meteric\Models\SubscriptionItem;
use Meteric\Proration\Prorator;
use Meteric\Support\Models;

/**
 * What an item has been invoiced for time after an instant: every billed
 * charge of the item (its period, options and addons) whose window runs past
 * $at, with the part of it that lies after $at, less what credit notes have
 * already returned on its invoice line and what a Discard change gave up.
 *
 * A proration charge is written with the whole period as its window but bills
 * only from the change that raised it, so its window starts at its creation.
 * Metered usage pays for what already happened and discounts belong to the
 * caller's own rule for a credit, so neither is listed.
 */
final class UnusedCharges
{
    public function __construct(
        private readonly Prorator $prorator,
        private readonly Clock $clock,
    ) {}

    /** @return list<UnusedCharge> */
    public function for(SubscriptionItem $item, ?CarbonImmutable $at = null): array
    {
        $at ??= $this->clock->now();

        $charges = Models::query(Charge::class)
            ->where('line_group', $item->id)
            ->where('state', '<>', ChargeState::Void->value)
            ->whereNotIn('kind', [LineKind::Usage->value, LineKind::Discount->value])
            ->where('amount_minor', '>', 0)
            ->whereNotNull('covers')
            ->whereRaw('upper(covers) > ?', [$at])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        if ($charges->isEmpty()) {
            return [];
        }

        $lines = Models::query(InvoiceLine::class)
            ->whereIn('charge_id', $charges->pluck('id'))
            ->whereHas('invoice', fn ($q) => $q->where('state', '<>', InvoiceState::Void->value))
            ->get()
            ->keyBy('charge_id');

        $credited = Models::query(CreditNoteLine::class)
            ->whereIn('invoice_line_id', $lines->pluck('id'))
            ->whereIn('credit_note_id', Models::query(CreditNote::class)->where('state', '<>', CreditState::Void->value)->select('id'))
            ->selectRaw('invoice_line_id, sum(net_minor) as net')
            ->groupBy('invoice_line_id')
            ->pluck('net', 'invoice_line_id');

        $unused = [];

        foreach ($charges as $charge) {
            $line = $lines->get($charge->id);

            if ($line === null) {
                continue;
            }

            $billed = (int) $charge->amount_minor;
            $minor = min($billed, $this->after($charge, $at)) - $this->discarded($charge, $at) - (int) ($credited[$line->id] ?? 0);

            if ($minor <= 0) {
                continue;
            }

            $unused[] = new UnusedCharge(
                (string) $charge->id,
                (string) $line->id,
                (string) $line->invoice_id,
                (string) $charge->origin_type,
                (string) $charge->origin_id,
                $charge->kind,
                $billed,
                $minor,
                $charge->covers,
            );
        }

        return $unused;
    }

    /**
     * What a change under Discard gives up of one origin: per billed window,
     * the unused part above what $now, the new full-period amount, is worth
     * there. Null is the component removed. An addon answers for its group, as
     * a swap leaves value on the charges of the member before. Keyed by charge id.
     *
     * @return array<string, int> minor units, net
     */
    public function beyond(SubscriptionItem $item, string $originType, string $originId, ?Money $now = null, ?CarbonImmutable $at = null): array
    {
        $at ??= $this->clock->now();
        $windows = [];
        $origins = $originType === 'addon' ? $this->groupOf($originId) : [$originId];

        foreach ($this->for($item, $at) as $unused) {
            if ($unused->originType === $originType && in_array($unused->originId, $origins, true)) {
                $windows[$unused->covers->toRange()][] = $unused;
            }
        }

        $lost = [];

        foreach ($windows as $charges) {
            $kept = $now === null ? 0 : $this->prorator->for($charges[0]->covers, $at, $now)->amount()->getMinorAmount()->toInt();

            foreach ($charges as $unused) {
                $stays = min($kept, $unused->unusedMinor);
                $kept -= $stays;

                if ($unused->unusedMinor > $stays) {
                    $lost[$unused->chargeId] = $unused->unusedMinor - $stays;
                }
            }
        }

        return $lost;
    }

    /** Writes what beyond() finds onto the charges, so no later credit returns it. */
    public function discard(SubscriptionItem $item, string $originType, string $originId, ?Money $now = null, ?CarbonImmutable $at = null): void
    {
        $at ??= $this->clock->now();
        $lost = $this->beyond($item, $originType, $originId, $now, $at);

        foreach (Models::query(Charge::class)->whereIn('id', array_keys($lost))->get() as $charge) {
            $charge->forceFill(['metadata' => [
                ...($charge->metadata ?? []),
                'discarded' => ['minor' => $this->discarded($charge, $at) + $lost[$charge->id], 'from' => $at->toIso8601String()],
            ]])->save();
        }
    }

    /** @return list<string> */
    private function groupOf(string $addonId): array
    {
        $addon = Models::query(Addon::class)->find($addonId);

        return $addon?->group_key === null ? [$addonId] : Models::query(Addon::class)
            ->where('item_id', $addon->item_id)->where('group_key', $addon->group_key)
            ->pluck('id')->map(strval(...))->all();
    }

    private function discarded(Charge $charge, CarbonImmutable $at): int
    {
        $discarded = $charge->metadata['discarded'] ?? null;

        return $discarded === null ? 0 : $this->left($charge, (int) $discarded['minor'], CarbonImmutable::parse($discarded['from']), $at);
    }

    private function after(Charge $charge, CarbonImmutable $at): int
    {
        // A mid-period charge bills from the change that raised it; older
        // proration lines without the instant fall back to their creation.
        $from = $charge->metadata['from'] ?? ($charge->kind === LineKind::Prorated ? $charge->created_at : null);

        return $this->left($charge, (int) $charge->amount_minor, $from === null ? null : CarbonImmutable::parse($from), $at);
    }

    /** The part after $at of an amount that pays for the charge's window, or for the rest of it after $from. */
    private function left(Charge $charge, int $minor, ?CarbonImmutable $from, CarbonImmutable $at): int
    {
        $amount = Money::ofMinor($minor, $charge->currency);
        $ratio = $this->prorator->for($charge->covers, $at, $amount)->ratio();

        if ($from !== null) {
            $whole = $this->prorator->for($charge->covers, $from, $amount)->ratio();
            $ratio = $whole > 0 ? min(1.0, $ratio / $whole) : 0.0;
        }

        return $amount->multipliedBy((string) $ratio, RoundingMode::HALF_UP)->getMinorAmount()->toInt();
    }
}
