<?php

declare(strict_types=1);

namespace Meteric\Subscriptions;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Brick\Money\Money;
use Meteric\Enums\CreditState;
use Meteric\Enums\InvoiceState;
use Meteric\Enums\LineKind;
use Meteric\Meteric;
use Meteric\Models\Charge;
use Meteric\Models\CreditNote;
use Meteric\Models\CreditNoteLine;
use Meteric\Models\Invoice;
use Meteric\Models\InvoiceLine;
use Meteric\Models\SubscriptionItem;
use Meteric\Support\Models;

/**
 * Value of an item's running period given back under DowngradePolicy::Refund:
 * line-level credit notes against the invoices that billed the period.
 *
 * The value a caller passes is priced before discounts. It is reduced in the
 * proportion the period's invoiced lines were discounted and capped at what
 * those lines still hold after earlier notes, so a note never returns more
 * than was collected for the period. Nothing invoiced, or nothing left,
 * issues no note.
 */
final class UnusedRefund
{
    /** @return list<CreditNote> */
    public function issue(SubscriptionItem $item, Money $value, string $reason): array
    {
        $notes = [];

        foreach ($this->plan($item, $value) as $invoiceId => $lines) {
            $notes[] = app(Meteric::class)->creditNoteLines(Models::query(Invoice::class)->findOrFail($invoiceId), $lines, $reason);
        }

        return $notes;
    }

    /** What issue() would credit, writing nothing. */
    public function amount(SubscriptionItem $item, Money $value): Money
    {
        $minor = 0;
        foreach ($this->plan($item, $value) as $lines) {
            $minor += array_sum(array_column($lines, 'net_minor'));
        }

        return Money::ofMinor($minor, $value->getCurrency());
    }

    /** @return array<string, list<array{invoice_line_id:string,net_minor:int}>> */
    private function plan(SubscriptionItem $item, Money $value): array
    {
        $period = $item->current_period;
        if ($period === null || ! $value->isPositive()) {
            return [];
        }

        $lines = Models::query(InvoiceLine::class)
            ->whereIn('charge_id', Models::query(Charge::class)
                ->where('line_group', $item->id)
                ->where('kind', '<>', LineKind::Usage->value)
                ->whereRaw('covers && ?::tstzrange', [$period->toRange()])
                ->select('id'))
            ->whereHas('invoice', fn ($q) => $q->whereNotIn('state', [InvoiceState::Void->value, InvoiceState::Draft->value]))
            ->orderByDesc(Models::query(Invoice::class)->select('created_at')->whereColumn('id', 'invoice_id')->limit(1))
            ->orderBy('sort')
            ->orderBy('id')
            ->get();

        $gross = (int) $lines->where('amount_minor', '>', 0)->sum('amount_minor');
        $net = (int) $lines->sum('amount_minor');
        if ($gross <= 0 || $net <= 0) {
            return [];
        }

        $credited = Models::query(CreditNoteLine::class)
            ->whereIn('invoice_line_id', $lines->pluck('id'))
            ->whereIn('credit_note_id', Models::query(CreditNote::class)->where('state', '<>', CreditState::Void->value)->select('id'))
            ->selectRaw('invoice_line_id, sum(net_minor) as net')
            ->groupBy('invoice_line_id')
            ->pluck('net', 'invoice_line_id');

        $target = min(
            BigDecimal::of($value->getMinorAmount()->toInt())->multipliedBy($net)->dividedBy($gross, 0, RoundingMode::HALF_UP)->toInt(),
            $net - (int) $credited->sum(),
        );

        $invoiceLeft = [];
        $plan = [];

        foreach ($lines as $line) {
            if ($target <= 0) {
                break;
            }
            if ($line->amount_minor <= 0) {
                continue;
            }

            $invoiceLeft[$line->invoice_id] ??= $this->invoiceLeft($line->invoice_id);
            $take = min($target, $line->amount_minor - (int) ($credited[$line->id] ?? 0), $invoiceLeft[$line->invoice_id]);
            if ($take <= 0) {
                continue;
            }

            $plan[$line->invoice_id][] = ['invoice_line_id' => (string) $line->id, 'net_minor' => $take];
            $invoiceLeft[$line->invoice_id] -= $take;
            $target -= $take;
        }

        return $plan;
    }

    /** The invoice's net not yet credited by any note, line-level or whole. */
    private function invoiceLeft(string $invoiceId): int
    {
        $invoice = Models::query(Invoice::class)->findOrFail($invoiceId);

        return (int) $invoice->subtotal_minor - (int) Models::query(CreditNote::class)
            ->where('invoice_id', $invoiceId)
            ->where('state', '<>', CreditState::Void->value)
            ->sum('amount_minor');
    }
}
