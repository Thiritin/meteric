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
 * already returned on its invoice line. Reads only.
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
            ->whereNotIn('kind', [LineKind::Usage->value, LineKind::Discount->value, LineKind::Credit->value])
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
            $minor = min($billed, $this->after($charge, $at)) - (int) ($credited[$line->id] ?? 0);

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
            );
        }

        return $unused;
    }

    private function after(Charge $charge, CarbonImmutable $at): int
    {
        $amount = Money::ofMinor((int) $charge->amount_minor, $charge->currency);
        $ratio = $this->prorator->for($charge->covers, $at, $amount)->ratio();

        // A mid-period charge bills from the change that raised it; older
        // proration lines without the instant fall back to their creation.
        $from = $charge->metadata['from'] ?? ($charge->kind === LineKind::Prorated ? $charge->created_at : null);

        if ($from !== null) {
            $from = CarbonImmutable::parse($from);
            $billedRatio = $this->prorator->for($charge->covers, $from, $amount)->ratio();
            $ratio = $billedRatio > 0 ? min(1.0, $ratio / $billedRatio) : 0.0;
        }

        return $amount->multipliedBy((string) $ratio, RoundingMode::HALF_UP)->getMinorAmount()->toInt();
    }
}
