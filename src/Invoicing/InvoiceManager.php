<?php

declare(strict_types=1);

namespace Meteric\Invoicing;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Meteric\Contracts\Clock;
use Meteric\Contracts\InvoiceDraftAdjuster;
use Meteric\Contracts\InvoiceDriver;
use Meteric\Enums\BillingMode;
use Meteric\Enums\ChargeState;
use Meteric\Enums\CreditState;
use Meteric\Enums\InvoiceSchedule;
use Meteric\Enums\InvoiceSplit;
use Meteric\Enums\InvoiceState;
use Meteric\Enums\LineKind;
use Meteric\Enums\SubscriptionState;
use Meteric\Events\CreditNoteIssued;
use Meteric\Events\InvoiceIssued;
use Meteric\Events\InvoicePaid;
use Meteric\Events\InvoicePartiallyPaid;
use Meteric\Events\InvoiceVoided;
use Meteric\Events\PaymentReversed;
use Meteric\Exceptions\PaymentNotReversible;
use Meteric\Models\BillingAccount;
use Meteric\Models\Charge;
use Meteric\Models\CreditNote;
use Meteric\Models\CreditNoteLine;
use Meteric\Models\Discount;
use Meteric\Models\Invoice;
use Meteric\Models\InvoiceLine;
use Meteric\Models\Payment;
use Meteric\Models\PaymentAllocation;
use Meteric\Models\Refund;
use Meteric\Models\Subscription;
use Meteric\Support\Models;
use Throwable;

/**
 * The invoicing side of the engine: bills pending charges into invoices,
 * edits drafts, and records payments, credit notes, and voids.
 *
 * This flow is the heart of the charge-vs-invoice guarantee: charges accrue
 * as `pending`, and only a confirmed driver success flips them to `invoiced`.
 * A driver failure leaves everything `pending` for the next run.
 */
final class InvoiceManager
{
    public function __construct(
        private InvoiceDriver $driver,
        private LineComposer $lines,
        // Optional, and null by default: an engine with nothing bound bills
        // what accrued. See InvoiceDraftAdjuster.
        private ?InvoiceDraftAdjuster $adjuster = null,
    ) {}

    public function driver(): InvoiceDriver
    {
        return $this->driver;
    }

    /**
     * Add a one-off custom charge to an account. It accrues as `pending`, so the
     * next billing run (or invoicePending) bills it on the account's invoice. For
     * a standalone document right now, build one with createInvoice instead.
     *
     * A negative amount is accepted only as a LineKind::Discount.
     *
     * @throws \InvalidArgumentException
     */
    public function charge(BillingAccount $account, Money $amount, string $title, ?string $group = null, ?string $description = null, LineKind $kind = LineKind::OneOff): Charge
    {
        if ($amount->isNegative() && $kind !== LineKind::Discount) {
            throw new \InvalidArgumentException('meteric: only a discount charge may be negative.');
        }

        return Models::query(Charge::class)->create([
            'account_id' => $account->id,
            'origin_type' => 'manual',
            'origin_id' => (string) Str::uuid(),
            'kind' => $kind,
            'billing_mode' => BillingMode::InAdvance,
            'state' => ChargeState::Pending,
            'title' => $title,
            'group' => $group,
            'description' => $description,
            'quantity' => 1,
            'amount_minor' => $amount->getMinorAmount()->toInt(),
            'currency' => $amount->getCurrency()->getCurrencyCode(),
            'idempotency_key' => (string) Str::uuid(),
        ]);
    }

    /**
     * Collect an account's pending charges (one currency) and issue them via the
     * bound driver. Returns the issued Invoice, or null when nothing is pending.
     *
     * An account on a `collective` schedule returns null and keeps its charges
     * pending: its document is written on its collection date and not by
     * whatever raised the charge. Pass `force` for the caller that *is* that
     * date, and for a deliberate bill-now that overrides the schedule.
     *
     *
     * @param  list<string>|null  $subscriptionIds  bill only these subscriptions' charges
     *
     * @throws Throwable Re-thrown from the driver; charges remain `pending`.
     */
    public function invoicePending(BillingAccount $account, ?string $currency = null, bool $force = false, ?array $subscriptionIds = null): ?Invoice
    {
        if (! $force && $account->defersInvoicing()) {
            return null;
        }

        $currency ??= $account->currency;

        // Read the pending charges and issue them in one transaction with the
        // rows locked, so two concurrent runs can never bill the same charge
        // onto two invoices. Under READ COMMITTED the FOR UPDATE re-check drops
        // any charge a competing run flipped to invoiced while we waited.
        return DB::transaction(function () use ($account, $currency, $subscriptionIds): ?Invoice {
            $charges = $this->pendingCharges([$account->id], $currency, $subscriptionIds);

            return $this->issue($account, $currency, $charges);
        });
    }

    /**
     * Invoice one subscription's pending charges and nothing else of the
     * account, as an order's own document. Schedule and `force` behave as in
     * invoicePending().
     */
    public function invoiceSubscription(Subscription $sub, bool $force = false): ?Invoice
    {
        $account = Models::query(BillingAccount::class)->findOrFail($sub->account_id);
        if (! $force && $account->defersInvoicing()) {
            return null;
        }

        return DB::transaction(fn (): ?Invoice => $this->issue($account, $sub->currency, $this->pendingCharges([$account->id], $sub->currency)
            ->where('subscription_id', $sub->id)
            ->values()));
    }

    /**
     * Invoice every currency that has pending charges for the account, not just
     * the account's default. A subscription or usage dimension can carry its own
     * currency, so billing only the default currency would strand the rest as
     * permanently pending. Returns the issued invoices (one per currency).
     *
     * @return list<Invoice>
     */
    public function invoiceAllPending(BillingAccount $account, bool $force = false): array
    {
        if (! $force && $account->defersInvoicing()) {
            return [];
        }

        $currencies = Models::query(Charge::class)
            ->pending()
            ->where('account_id', $account->id)
            ->distinct()
            ->pluck('currency');

        $split = $account->invoice_split ?? InvoiceSplit::Pooled;

        $invoices = [];
        foreach ($currencies as $currency) {
            if ($split === InvoiceSplit::PerSubscription) {
                foreach ($this->invoicePerSubscription($account, $currency) as $invoice) {
                    $invoices[] = $invoice;
                }

                continue;
            }

            $invoice = $this->invoicePending($account, $currency, $force);
            if ($invoice !== null) {
                $invoices[] = $invoice;
            }
        }

        return $invoices;
    }

    /**
     * Consolidated invoice: bill the payer's own + all child accounts' pending
     * charges onto a single invoice (AWS org / reseller). Itemized per account.
     */
    public function invoiceConsolidated(BillingAccount $payer, ?string $currency = null, bool $force = false): ?Invoice
    {
        if (! $force && $payer->defersInvoicing()) {
            return null;
        }

        $currency ??= $payer->currency;

        return DB::transaction(function () use ($payer, $currency): ?Invoice {
            $charges = $this->pendingCharges($payer->payerScopeIds(), $currency);

            return $this->issue($payer, $currency, $charges);
        });
    }

    /**
     * Put an account on a schedule. Switching to `collective` stamps the cycle
     * already running as collected, so opting in on the 15th does not bill on
     * the 15th: the account joins the run at its next whole boundary. Switching
     * back clears the stamp and invoices nothing by itself - the caller decides
     * what to do with a pool that accrued while the account was deferring, and
     * `invoiceAllPending` is no longer guarded for it.
     */
    public function setInvoiceSchedule(BillingAccount $account, InvoiceSchedule $schedule, ?int $day = null, ?CarbonImmutable $at = null): BillingAccount
    {
        if ($day !== null && ($day < 1 || $day > 31)) {
            throw new \InvalidArgumentException("A collection day must be between 1 and 31, got {$day}.");
        }

        $account->forceFill([
            'invoice_schedule' => $schedule,
            'invoice_day' => $schedule === InvoiceSchedule::Collective ? $day : null,
        ]);

        $account->forceFill([
            'collected_through' => $schedule === InvoiceSchedule::Collective
                ? $account->collectionBoundary($at)
                : null,
        ])->save();

        return $account->refresh();
    }

    /**
     * How many documents the billable pool becomes.
     *
     * Orthogonal to the schedule, which says *when* it becomes one: an account
     * can be billed monthly and still want one invoice per subscription. It is
     * honoured by `invoiceAllPending`, and therefore by the collective run;
     * `invoicePending` issues one document by definition and is unaffected.
     */
    public function setInvoiceSplit(BillingAccount $account, InvoiceSplit $split): BillingAccount
    {
        $account->forceFill(['invoice_split' => $split])->save();

        return $account->refresh();
    }

    /**
     * Bill one collective account for the cycle that has closed: every pending
     * charge in every currency onto one invoice each, then the stamp that says
     * the cycle is done.
     *
     * Idempotent, and that is the whole double-billing guard: an account whose
     * stamp already covers the boundary is not due and nothing is issued, so a
     * run repeated within the cycle bills nothing twice. The stamp is written
     * after the driver returned, so a driver failure leaves both the charges
     * and the stamp untouched and the next run bills the same cycle again.
     *
     * @return list<Invoice>
     */
    public function invoiceCollective(BillingAccount $account, ?CarbonImmutable $at = null): array
    {
        if (! $account->isDueForCollection($at)) {
            return [];
        }

        $invoices = $this->invoiceAllPending($account, force: true);

        $account->forceFill(['collected_through' => $account->collectionBoundary($at)])->save();

        return $invoices;
    }

    /**
     * The collective accounts a run should look at, oldest stamp first.
     * Returned as a query so a caller can cursor it and isolate a failing
     * account from the rest of the run; `invoiceCollective` decides per account
     * whether the boundary has actually passed.
     *
     * @return Builder<BillingAccount>
     */
    public function dueForCollection(?CarbonImmutable $at = null): Builder
    {
        return Models::query(BillingAccount::class)
            ->dueForCollection($at ?? app(Clock::class)->now());
    }

    /**
     * Issue a credit note against an invoice. This is the accounting reversal for
     * a correction or a refund. The actual money return is your gateway's job.
     */
    public function creditNote(Invoice $invoice, Money $amount, ?string $reason = null, array $meta = []): CreditNote
    {
        $net = $amount->getMinorAmount()->toInt();
        if ($net <= 0) {
            throw new \InvalidArgumentException('Credit note amount must be positive.');
        }
        if ($amount->getCurrency()->getCurrencyCode() !== $invoice->currency) {
            throw new \InvalidArgumentException("Credit currency {$amount->getCurrency()->getCurrencyCode()} does not match invoice currency {$invoice->currency}.");
        }

        return DB::transaction(function () use ($invoice, $amount, $reason, $meta, $net): CreditNote {
            $locked = Models::query(Invoice::class)->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            $this->guardCreditable($locked, $net);

            return $this->issueCreditNote($locked, new CreditNoteDraft($amount, $reason, $meta));
        });
    }

    /**
     * A credit note built line by line: each entry reverses part of one invoice
     * line, taxed as that line was taxed (its own tax in proportion), so a
     * mixed-rate invoice credits exactly the VAT it charged. A line cannot be
     * credited past its remaining net across every earlier non-void note, and
     * the invoice's cumulative guard still applies on top.
     *
     * @param  list<array{invoice_line_id:string,net_minor:int,title?:?string}>  $lines
     * @param  array<string,mixed>  $meta  stored on the note's metadata
     */
    public function creditNoteLines(Invoice $invoice, array $lines, ?string $reason = null, array $meta = []): CreditNote
    {
        if ($lines === []) {
            throw new \InvalidArgumentException('A line-level credit note needs at least one line.');
        }

        $requested = [];
        foreach ($lines as $row) {
            if ((int) $row['net_minor'] <= 0) {
                throw new \InvalidArgumentException('Credit note line amounts must be positive.');
            }
            $id = (string) $row['invoice_line_id'];
            $requested[$id] = ($requested[$id] ?? 0) + (int) $row['net_minor'];
        }

        return DB::transaction(function () use ($invoice, $lines, $requested, $reason, $meta): CreditNote {
            $locked = Models::query(Invoice::class)->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $invoiceLines = $locked->lines()->get()->keyBy('id');

            foreach ($requested as $id => $net) {
                if (! $invoiceLines->has($id)) {
                    throw new \InvalidArgumentException("Invoice line {$id} is not on invoice {$locked->id}.");
                }
                /** @var InvoiceLine $line */
                $line = $invoiceLines[$id];
                $remaining = $line->amount_minor - $this->creditedOnLine($line);
                if ($net > $remaining) {
                    throw new \InvalidArgumentException(
                        "Credit of {$net} on line {$line->title} exceeds its remaining creditable net of {$remaining}."
                    );
                }
            }

            $drafts = [];
            $total = 0;
            foreach ($lines as $row) {
                /** @var InvoiceLine $line */
                $line = $invoiceLines[(string) $row['invoice_line_id']];
                $net = (int) $row['net_minor'];
                $tax = $line->amount_minor > 0
                    ? BigDecimal::of($net)->multipliedBy($line->tax_minor)->dividedBy($line->amount_minor, 0, RoundingMode::HALF_UP)->toInt()
                    : 0;
                $drafts[] = [
                    'invoice_line_id' => $line->id,
                    'title' => $row['title'] ?? $line->title,
                    'net_minor' => $net,
                    'tax_minor' => $tax,
                    'tax_rate' => (float) $line->tax_rate,
                ];
                $total += $net;
            }

            $this->guardCreditable($locked, $total);

            return $this->issueCreditNote($locked, new CreditNoteDraft(Money::ofMinor($total, $locked->currency), $reason, $meta, $drafts));
        });
    }

    /**
     * Record money returned against a payment: a refund row, nothing else. The
     * payment and its allocations stay as they were. Refuses more than the
     * payment's unrefunded remainder, so a payment can never be refunded twice.
     */
    public function recordRefund(Payment $payment, Money $amount, ?CreditNote $creditNote = null, ?string $reference = null): Refund
    {
        $minor = $amount->getMinorAmount()->toInt();
        $currency = $amount->getCurrency()->getCurrencyCode();
        if ($minor <= 0) {
            throw new \InvalidArgumentException('Refund amount must be positive.');
        }
        if ($currency !== $payment->currency) {
            throw new \InvalidArgumentException("Refund currency {$currency} does not match payment currency {$payment->currency}.");
        }

        return DB::transaction(function () use ($payment, $minor, $currency, $creditNote, $reference): Refund {
            $locked = Models::query(Payment::class)->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $remaining = $locked->amount_minor - $locked->refundedMinor();
            if ($minor > $remaining) {
                throw new \InvalidArgumentException(
                    "Refund of {$minor} exceeds the payment's unrefunded remainder of {$remaining}."
                );
            }

            $refund = Models::query(Refund::class)->create([
                'payment_id' => $locked->id,
                'credit_note_id' => $creditNote?->id,
                'amount_minor' => $minor,
                'currency' => $currency,
                'reference' => $reference,
            ]);

            // Money back without a matching credit note reopens the claim.
            $invoiceIds = $locked->allocations()->applications()->pluck('invoice_id');
            foreach (Models::query(Invoice::class)->whereKey($invoiceIds)->lockForUpdate()->get() as $invoice) {
                if (in_array($invoice->state, [InvoiceState::Paid, InvoiceState::PartiallyPaid], true)) {
                    $this->applyBalance($invoice);
                }
            }

            return $refund;
        });
    }

    /** Net already credited against one invoice line across its non-void notes. */
    private function creditedOnLine(InvoiceLine $line): int
    {
        return (int) Models::query(CreditNoteLine::class)
            ->where('invoice_line_id', $line->id)
            ->whereIn('credit_note_id', Models::query(CreditNote::class)
                ->where('invoice_id', $line->invoice_id)
                ->where('state', '!=', CreditState::Void->value)
                ->select('id'))
            ->sum('net_minor');
    }

    /**
     * A cumulative guard: the net credited across all notes for an invoice can
     * never exceed the invoice's net. Without it an invoice can be credited
     * repeatedly and refunded past what was billed. A credit note answers an
     * issued claim, so a draft and a void invoice have nothing to credit.
     */
    private function guardCreditable(Invoice $invoice, int $net): void
    {
        if (in_array($invoice->state, [InvoiceState::Draft, InvoiceState::Void], true)) {
            throw new \LogicException("Invoice {$invoice->id} is {$invoice->state->value} and has nothing to credit.");
        }

        $alreadyCredited = (int) Models::query(CreditNote::class)
            ->where('invoice_id', $invoice->id)
            ->where('state', '!=', CreditState::Void->value)
            ->sum('amount_minor');
        if ($alreadyCredited + $net > $invoice->subtotal_minor) {
            $remaining = max(0, $invoice->subtotal_minor - $alreadyCredited);
            throw new \InvalidArgumentException(
                "Credit of {$net} exceeds the invoice's remaining creditable net of {$remaining} (net {$invoice->subtotal_minor}, already credited {$alreadyCredited})."
            );
        }
    }

    private function issueCreditNote(Invoice $invoice, CreditNoteDraft $draft): CreditNote
    {
        $issued = new IssuedInvoice($invoice->id, $invoice->number, $invoice->external_id, $invoice->external_url);
        $result = $this->driver->creditNote($issued, $draft);
        $note = Models::query(CreditNote::class)->findOrFail($result->creditNoteId);
        CreditNoteIssued::dispatch($note);

        // A note reduces what is owed; one that clears it settles the invoice.
        if (in_array($invoice->state, [InvoiceState::Open, InvoiceState::PartiallyPaid], true) && $this->applyBalance($invoice)) {
            InvoicePaid::dispatch($invoice, null, $note);
        }

        return $note;
    }

    /**
     * Put an issued invoice in the state its balance says, settle or unsettle
     * its charges to match, and return a subscription it held past due to
     * active. Saves paid_minor as set by the caller.
     *
     * @return bool whether this call settled it
     */
    private function applyBalance(Invoice $invoice): bool
    {
        $wasPaid = $invoice->state === InvoiceState::Paid;
        $settled = $invoice->balanceMinor() <= 0;

        $invoice->forceFill([
            'state' => match (true) {
                $settled => InvoiceState::Paid,
                $invoice->paid_minor > $invoice->refundedMinor() => InvoiceState::PartiallyPaid,
                default => InvoiceState::Open,
            },
            'paid_at' => $settled ? ($wasPaid ? $invoice->paid_at : now()) : null,
        ])->save();

        if ($settled === $wasPaid) {
            return false;
        }

        $chargeIds = $invoice->lines()->whereNotNull('charge_id')->pluck('charge_id')->unique();
        foreach (Models::query(Charge::class)->whereIn('id', $chargeIds)->get() as $charge) {
            $settled ? $charge->markSettled() : $charge->unsettle();
        }

        if ($settled) {
            $this->recoverPastDue($invoice);
        }

        return $settled;
    }

    /** Past due subscriptions this invoice billed go active once none of their invoices is overdue. */
    private function recoverPastDue(Invoice $invoice): void
    {
        foreach ($invoice->billedSubscriptions() as $subscription) {
            if ($subscription->state !== SubscriptionState::PastDue) {
                continue;
            }

            $overdue = Models::query(Invoice::class)
                ->whereKeyNot($invoice->id)
                ->whereIn('state', [InvoiceState::Open->value, InvoiceState::PartiallyPaid->value])
                ->whereNotNull('overdue_at')
                ->whereHas('lines', fn (Builder $q) => $q->whereIn('charge_id', Models::query(Charge::class)->where('subscription_id', $subscription->id)->select('id')))
                ->exists();

            if (! $overdue) {
                $subscription->forceFill(['state' => SubscriptionState::Active])->save();
            }
        }
    }

    /**
     * Void (cancel) an issued, unpaid invoice: an invoice made in error, before
     * any money moved. Refuses if a payment was ever allocated to it, reversed
     * or not (issue a credit note instead), and if a non-void credit note
     * answers it, since voiding would bill the full amount again while the note
     * stands. Routes through the driver, which may void a draft/remote record or
     * refuse (an external accounting system may forbid voiding a finalized
     * document).
     *
     * Each charge this invoice's lines referenced returns to the billable pool
     * (pending) unless it still has a line on another non-void invoice, or it was
     * discarded (soft-deleted) or already settled. This is the never-lose-a-charge
     * half of the guarantee: voiding a wrong invoice re-bills its work.
     *
     * With $voidCharges the charges are voided instead of reverted, for a
     * cancellation that must not re-bill: the work is written off with the
     * document. Settled and discarded charges are left alone either way.
     */
    public function voidInvoice(Invoice $invoice, bool $voidCharges = false): Invoice
    {
        // Read against the row rather than the caller's copy. A model handed in
        // from before a payment was collected still says nothing is paid, and
        // voiding on that reads a settled document out of the books; the seal
        // refuses it, which is a database error where this is the rule.
        // A payment reversed in full leaves paid_minor at zero and its
        // allocations standing, and the seal refuses those too.
        $paid = (int) Models::query(Invoice::class)->whereKey($invoice->id)->value('paid_minor');

        if ($paid > 0 || Models::query(PaymentAllocation::class)->where('invoice_id', $invoice->id)->exists()) {
            throw new \LogicException('Cannot void an invoice with payments. Issue a credit note instead.');
        }

        if ($invoice->creditNotes()->where('state', '!=', CreditState::Void->value)->exists()) {
            throw new \LogicException('Cannot void an invoice with a credit note. Credit the rest instead.');
        }

        // If the driver throws (e.g. lexoffice refusing a finalized document),
        // nothing below runs and the invoice is left untouched.
        $this->driver->void(new IssuedInvoice($invoice->id, $invoice->number, $invoice->external_id, $invoice->external_url));

        DB::transaction(function () use ($invoice, $voidCharges): void {
            // Release the batch key so the same charge set can be re-billed onto
            // a fresh invoice once these charges revert to pending.
            $invoice->forceFill(['state' => InvoiceState::Void, 'idempotency_key' => null])->save();

            $chargeIds = $invoice->lines()->whereNotNull('charge_id')->pluck('charge_id')->unique();
            foreach (Models::query(Charge::class)->withTrashed()->whereIn('id', $chargeIds)->get() as $charge) {
                if ($this->chargeHasLiveLine($charge)) {
                    continue;
                }
                if ($voidCharges && ! $charge->trashed() && $charge->state !== ChargeState::Settled) {
                    $charge->void();
                    // The period it discounted is written off, so the term it spent comes back.
                    if ($charge->origin_type === 'discount' && ($charge->metadata['term'] ?? false)) {
                        Models::query(Discount::class)->find($charge->origin_id)?->restoreTerm();
                    }
                } else {
                    $charge->revertToPending();
                }
            }
        });

        InvoiceVoided::dispatch($invoice->refresh());

        return $invoice;
    }

    /**
     * Open an empty editable Draft invoice for an account: a header with no
     * charges, no lines, and zero totals. Add lines by hand with addLine /
     * addSubLine, then finalize with finalizeInvoice.
     */
    public function createInvoice(BillingAccount $account, ?string $currency = null): Invoice
    {
        return Models::query(Invoice::class)->create([
            'account_id' => $account->id,
            'customer_type' => $account->owner_type,
            'customer_id' => $account->owner_id,
            'driver' => config('meteric.invoice.driver', 'database'),
            'state' => InvoiceState::Draft,
            'currency' => $currency ?? $account->currency,
        ]);
    }

    /**
     * Open an editable Draft invoice for an account from its pending charges
     * (one currency): pulls them, builds the lines, and flips each to invoiced so
     * it leaves the pending pool. No document is sent and no due date or
     * InvoiceIssued event is set. An account with nothing pending yields an empty
     * draft with zero totals. Finalize it later with finalizeInvoice.
     *
     * @param  list<string>|null  $subscriptionIds  bill only these subscriptions' charges
     */
    public function draftInvoice(BillingAccount $account, ?string $currency = null, ?array $subscriptionIds = null): Invoice
    {
        $currency ??= $account->currency;

        return DB::transaction(function () use ($account, $currency, $subscriptionIds): Invoice {
            $invoice = $this->createInvoice($account, $currency);

            $charges = $this->pendingCharges([$account->id], $currency, $subscriptionIds);
            $this->lines->rebuild($invoice, $charges);

            return $invoice->refresh();
        });
    }

    /**
     * Re-issue an invoice: clone its header and lines into a fresh Draft. The
     * lines (and their sub-line hierarchy) come over keeping their charge_id, so
     * the same charges are billed; no charge is duplicated and no charge state
     * changes. The canonical wrong-address re-issue is
     * copyInvoice($source) -> voidInvoice($source) -> finalizeInvoice($copy).
     */
    public function copyInvoice(Invoice $source): Invoice
    {
        return DB::transaction(function () use ($source): Invoice {
            $copy = Models::query(Invoice::class)->create(array_filter([
                'account_id' => $source->account_id,
                'customer_type' => $source->customer_type,
                'customer_id' => $source->customer_id,
                'driver' => $source->driver,
                'state' => InvoiceState::Draft,
                'currency' => $source->currency,
                'metadata' => $source->metadata,
                // The clone's lines carry the source's rates, so it carries the
                // source's tax profile too. Repricing them against today's
                // account would leave a document whose stated rates and stated
                // inputs disagree.
                'tax_profile' => $source->tax_profile,
            ], fn ($v): bool => $v !== null));

            // Two-pass clone so a child never references a not-yet-cloned parent:
            // parents first (recording old id -> new id), then children remapped.
            $map = [];
            $lines = $source->lines()->get();

            foreach ($lines->whereNull('parent_id') as $line) {
                $map[$line->id] = $this->cloneLine($line, $copy->id, null)->id;
            }
            foreach ($lines->whereNotNull('parent_id') as $line) {
                $this->cloneLine($line, $copy->id, $map[$line->parent_id] ?? null);
            }

            $this->recomputeTotals($copy);

            return $copy->refresh();
        });
    }

    /**
     * Add a manual top-level line to a Draft invoice (no charge behind it). The
     * line's tax is resolved from the account's context. Recomputes the totals.
     */
    public function addLine(Invoice $invoice, string $title, Money $amount, ?string $description = null, ?string $group = null, LineKind $kind = LineKind::OneOff): InvoiceLine
    {
        if ($invoice->state !== InvoiceState::Draft) {
            throw new \LogicException('Can only add lines to a draft invoice.');
        }

        return DB::transaction(function () use ($invoice, $title, $amount, $description, $group, $kind): InvoiceLine {
            $line = $this->writeManualLine($invoice, null, $title, $amount, $description, $group, $kind);
            $this->recomputeTotals($invoice);

            return $line;
        });
    }

    /**
     * Add a line somebody typed, priced by the engine.
     *
     * The caller states quantity, unit price and discount; the amount is
     * computed here so there is one implementation of what a line costs. The
     * multiplication happens in decimal and is rounded **once**, to the
     * currency's minor unit, at the line total: rounding the unit price first
     * and multiplying after makes a ten-of-something line disagree with its own
     * unit price by a cent.
     *
     * A gross unit price is converted to net first, using the rate this
     * invoice's own tax context resolves to, so the same intent typed either
     * way produces the same document.
     */
    public function addManualLine(Invoice $invoice, ManualLine $line): InvoiceLine
    {
        if ($invoice->state !== InvoiceState::Draft) {
            throw new \LogicException('Can only add lines to a draft invoice.');
        }

        return DB::transaction(function () use ($invoice, $line): InvoiceLine {
            $written = $this->writeTypedLine($invoice, $line);
            $this->recomputeTotals($invoice);

            return $written;
        });
    }

    /**
     * Add a manual sub-line nested under an existing line on a Draft invoice.
     * Recomputes the totals (every line, parent and child, counts toward them).
     */
    public function addSubLine(InvoiceLine $parent, string $title, Money $amount, ?string $description = null, LineKind $kind = LineKind::Option): InvoiceLine
    {
        $invoice = $parent->invoice;
        if ($invoice->state !== InvoiceState::Draft) {
            throw new \LogicException('Can only add lines to a draft invoice.');
        }

        return DB::transaction(function () use ($invoice, $parent, $title, $amount, $description, $kind): InvoiceLine {
            $line = $this->writeManualLine($invoice, $parent->id, $title, $amount, $description, $parent->group, $kind);
            $this->recomputeTotals($invoice);

            return $line;
        });
    }

    /**
     * Remove a line from a Draft invoice (its sub-lines cascade away). If the line
     * was the charge's last live line, the charge returns to the billable pool.
     * Recomputes the totals.
     */
    public function removeLine(InvoiceLine $line): void
    {
        $invoice = $line->invoice;
        if ($invoice->state !== InvoiceState::Draft) {
            throw new \LogicException('Can only remove lines from a draft invoice.');
        }

        DB::transaction(function () use ($invoice, $line): void {
            $chargeIds = collect([$line->charge_id])
                ->merge($line->children()->pluck('charge_id'))
                ->filter()
                ->unique();

            $line->delete();   // cascades sub-lines

            foreach (Models::query(Charge::class)->withTrashed()->whereIn('id', $chargeIds)->get() as $charge) {
                if (! $this->chargeHasLiveLine($charge)) {
                    $charge->revertToPending();
                }
            }

            $this->recomputeTotals($invoice);
        });
    }

    /**
     * Finalize a Draft invoice: send its current lines via the driver, set the
     * due date (config meteric.invoice.net_days, default 14), and fire
     * InvoiceIssued. The charges are already invoiced and attached, so payment
     * and overdue tracking apply from here; a zero total is paid at once. A driver failure leaves the draft
     * untouched.
     */
    public function finalizeInvoice(Invoice $draft): Invoice
    {
        if ($draft->state !== InvoiceState::Draft) {
            throw new \LogicException('Only a draft invoice can be finalized.');
        }

        if ($draft->total_minor < 0) {
            throw new \LogicException('meteric: invoice '.$draft->id.' totals below zero; issue a credit note to give money back.');
        }

        // Driver call is the failure boundary. If it throws, nothing below runs.
        $this->driver->finalize($draft);

        $invoice = $draft->refresh();
        if ($invoice->due_at === null) {
            $net = (int) config('meteric.invoice.net_days', 14);
            $invoice->forceFill(['due_at' => ($invoice->issued_at ?? now())->addDays($net)])->save();
        }

        $invoice->refresh();
        $this->announce($invoice);

        return $invoice;
    }

    /** Record an inbound payment against an invoice and advance its state. */
    public function recordPayment(Invoice $invoice, Money $amount, ?string $reference = null): Payment
    {
        $paymentCurrency = $amount->getCurrency()->getCurrencyCode();
        if ($paymentCurrency !== $invoice->currency) {
            throw new \InvalidArgumentException(
                "Payment currency {$paymentCurrency} does not match invoice currency {$invoice->currency}."
            );
        }

        $payment = DB::transaction(function () use ($invoice, $amount, $reference): Payment {
            // Lock the invoice row so concurrent payments (e.g. gateway webhook
            // retries) serialize instead of both reading a stale paid_minor and
            // clobbering each other's write.
            $locked = Models::query(Invoice::class)->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            $payment = Models::query(Payment::class)->create([
                'account_id' => $locked->account_id,
                'amount_minor' => $amount->getMinorAmount()->toInt(),
                'currency' => $amount->getCurrency()->getCurrencyCode(),
                'reference' => $reference,
            ]);

            Models::query(PaymentAllocation::class)->create([
                'payment_id' => $payment->id,
                'invoice_id' => $locked->id,
                'amount_minor' => $amount->getMinorAmount()->toInt(),
            ]);

            $locked->paid_minor += $amount->getMinorAmount()->toInt();
            $this->applyBalance($locked);

            // Reflect the committed state onto the caller's model so the event
            // dispatch below and the returned invoice see the new paid state.
            $invoice->setRawAttributes($locked->getAttributes(), true);

            return $payment;
        });

        if ($invoice->state === InvoiceState::Paid) {
            InvoicePaid::dispatch($invoice, $payment);
        } else {
            InvoicePartiallyPaid::dispatch($invoice, $payment);
        }

        return $payment;
    }

    /**
     * Take a payment back off the invoices it paid.
     *
     * The money did not stay: a direct debit the bank returned, a card payment
     * charged back, a transfer recalled. What is owed never changed, so this is
     * not a refund and not a credit note. Each allocation the payment made is
     * answered by a negative allocation of its own, the invoice's `paid_minor`
     * falls by the same amount, and the invoice returns to `partially_paid` or
     * `open` with the charges it billed unsettled. Moving the money is the
     * gateway's; recording that it went is this.
     *
     * Only the money still held is taken back: what the payment applied, less
     * what was reversed and refunded already. $amount takes back part of that,
     * and more than is held is refused. A payment with nothing left to take
     * back is refused, so a redelivered gateway event cannot reverse the same
     * money twice.
     *
     * @throws PaymentNotReversible
     */
    public function reversePayment(Payment $payment, string $reason, ?Money $amount = null): Payment
    {
        $reversals = DB::transaction(function () use ($payment, $reason, $amount): array {
            $locked = Models::query(Payment::class)->whereKey($payment->id)->lockForUpdate()->firstOrFail();

            $applications = $locked->allocations()->applications()->get();

            if ($applications->isEmpty()) {
                throw new PaymentNotReversible("Payment {$locked->id} is allocated to no invoice.");
            }

            // Refunds are not tied to an allocation, so they come off the first ones.
            $refunded = $locked->refundedMinor();
            $held = [];
            foreach ($applications as $application) {
                $remaining = (int) $application->amount_minor - $application->reversedMinor();
                $off = min($refunded, max(0, $remaining));
                $refunded -= $off;
                $held[] = [$application, $remaining - $off];
            }

            $heldMinor = array_sum(array_column($held, 1));
            $wanted = $amount === null ? $heldMinor : $amount->getMinorAmount()->toInt();

            if ($heldMinor <= 0) {
                throw new PaymentNotReversible("Payment {$locked->id} has nothing left to reverse.");
            }
            if ($amount !== null && $amount->getCurrency()->getCurrencyCode() !== $locked->currency) {
                throw new \InvalidArgumentException("Reversal currency {$amount->getCurrency()->getCurrencyCode()} does not match payment currency {$locked->currency}.");
            }
            if ($wanted <= 0 || $wanted > $heldMinor) {
                throw new PaymentNotReversible("Reversal of {$wanted} is outside the {$heldMinor} payment {$locked->id} still holds.");
            }

            $written = [];

            foreach ($held as [$application, $remaining]) {
                $take = min($wanted, $remaining);

                if ($take <= 0) {
                    continue;
                }

                $written[] = $this->reverseAllocation($application, $take, $reason);
                $wanted -= $take;
            }

            return $written;
        });

        foreach ($reversals as [$invoice, $allocation]) {
            PaymentReversed::dispatch($payment, $invoice, $reason, $allocation);
        }

        return $payment->refresh();
    }

    /**
     * One invoice's share of a reversal: the counter row, the paid total, the
     * state and the charges, under the same row lock a payment takes.
     *
     * @return array{0:Invoice,1:PaymentAllocation}
     */
    private function reverseAllocation(PaymentAllocation $application, int $amount, string $reason): array
    {
        $invoice = Models::query(Invoice::class)
            ->whereKey($application->invoice_id)
            ->lockForUpdate()
            ->firstOrFail();

        if ($amount > (int) $invoice->paid_minor) {
            throw new PaymentNotReversible(
                "Reversal of {$amount} exceeds the {$invoice->paid_minor} recorded as paid on invoice {$invoice->id}."
            );
        }

        $allocation = Models::query(PaymentAllocation::class)->create([
            'payment_id' => $application->payment_id,
            'invoice_id' => $application->invoice_id,
            'amount_minor' => -$amount,
            'reverses_allocation_id' => $application->id,
            'reason' => $reason,
        ]);

        $invoice->paid_minor -= $amount;
        $this->applyBalance($invoice);

        return [$invoice, $allocation];
    }

    /** @param  Collection<int,Charge>  $charges */
    private function issue(BillingAccount $account, string $currency, Collection $charges): ?Invoice
    {
        if ($charges->isEmpty()) {
            return null;
        }

        // The application's last word on what goes on this document, before the
        // driver sees it. Above the weighing, because what it adds is usually a
        // discount and has to be weighed against the document as issued.
        $pendingIds = $charges->pluck('id')->flip();
        $charges = $this->billable($this->adjusted($account, $currency, $charges), $pendingIds);

        if ($charges === null) {
            return null;
        }

        $draft = new InvoiceDraft(
            account: $account,
            currency: $currency,
            charges: $charges,
            idempotencyKey: $this->batchKey($charges),
            dueDays: (int) config('meteric.invoice.net_days', 14),
        );

        // Driver call is the failure boundary. If it throws, nothing below runs.
        // The driver builds the lines and flips each billed charge to invoiced.
        $issued = $this->driver->issue($draft);

        $invoice = Models::query(Invoice::class)->findOrFail($issued->invoiceId);
        if ($invoice->due_at === null) {
            $net = (int) config('meteric.invoice.net_days', 14);
            $invoice->forceFill(['due_at' => ($invoice->issued_at ?? now())->addDays($net)])->save();
        }

        $this->announce($invoice);

        return $invoice;
    }

    /**
     * Fire InvoiceIssued for a just-issued invoice. One that owes nothing (its
     * discounts take the total to zero) is settled first and also fires
     * InvoicePaid, with no payment recorded, so it never sits open at 0.
     */
    private function announce(Invoice $invoice): void
    {
        $settled = $invoice->balanceMinor() <= 0 && $this->applyBalance($invoice);

        InvoiceIssued::dispatch($invoice);

        if ($settled) {
            InvoicePaid::dispatch($invoice, null);
        }
    }

    /**
     * Settle each open invoice issued at zero, firing InvoicePaid. Invoices
     * issued before announce() settled them stay open otherwise; a second run
     * finds none. Returns how many it settled.
     */
    public function settleNothingOwed(): int
    {
        $count = 0;

        $open = Models::query(Invoice::class)
            ->whereIn('state', [InvoiceState::Open->value, InvoiceState::PartiallyPaid->value])
            ->where('total_minor', '<=', 0)
            ->get();

        foreach ($open as $invoice) {
            if ($invoice->balanceMinor() <= 0 && $this->applyBalance($invoice)) {
                InvoicePaid::dispatch($invoice, null);
                $count++;
            }
        }

        return $count;
    }

    /**
     * The part of the pool this invoice bills without going negative.
     *
     * Each line group is weighed on its own, so one group's discount never
     * holds another's charges: a group netting zero or more is billed, one
     * netting below zero stays pending whole. Standalone negative lines then
     * offset what is billed. The adjuster's come first and are capped at what
     * is left, because they were written for this document; a pending one that
     * does not fit whole waits for a later invoice rather than being split.
     *
     * @param  Collection<int, Charge>  $charges
     * @param  Collection<string, int>  $pendingIds  pending before the adjuster ran
     * @return Collection<int, Charge>|null null when no group is left to bill
     */
    private function billable(Collection $charges, Collection $pendingIds): ?Collection
    {
        $group = fn (Charge $c): string => (string) ($c->line_group ?: 'charge:'.$c->id);
        $standalone = fn (Charge $c): bool => ($c->line_group ?? '') === '' && $c->amount_minor < 0;

        $nets = $charges->reject($standalone)->groupBy($group)->map(fn (Collection $g): int => (int) $g->sum('amount_minor'));
        $keep = $charges->filter(fn (Charge $c): bool => ! $standalone($c) && $nets[$group($c)] >= 0);

        if ($keep->isEmpty()) {
            return null;
        }

        $left = (int) $keep->sum('amount_minor');
        $offsets = $charges->filter($standalone)->sortBy(fn (Charge $c): int => $pendingIds->has($c->id) ? 1 : 0);

        foreach ($offsets as $charge) {
            if (-$charge->amount_minor > $left) {
                if ($pendingIds->has($charge->id)) {
                    continue;
                }

                $charge->forceFill(['amount_minor' => -$left, 'quantity' => 1, 'unit_minor' => $charge->unit_minor === null ? null : -$left])->save();
            }

            $left += $charge->amount_minor;
            $keep->push($charge);
        }

        $ids = $keep->keyBy('id');

        return $charges->filter(fn (Charge $c): bool => $ids->has($c->id))->values();
    }

    /**
     * Run the application's adjuster over what is about to be billed.
     *
     * Nothing bound means nothing happens, which is the default: the engine
     * bills what accrued. What comes back joins the same document, so it is
     * composed, taxed and keyed with the rest, and a driver refusal takes it
     * back with everything else - this runs inside the caller's transaction.
     *
     * An invoice is one account's claim in one currency, so a charge that is
     * not pending, not this account's or not this currency is refused. Billing
     * it anyway would put one customer's money on another's document, and a
     * loud failure is the only safe answer to that.
     *
     * @param  Collection<int, Charge>  $charges
     * @return Collection<int, Charge>
     */
    private function adjusted(BillingAccount $account, string $currency, Collection $charges): Collection
    {
        if ($this->adjuster === null) {
            return $charges;
        }

        $returned = Collection::make($this->adjuster->adjust($account, $currency, $charges->values()))->values();

        if ($returned->isEmpty()) {
            return $charges;
        }

        if ($returned->contains(fn (Charge $charge): bool => ! $charge->exists)) {
            throw new \LogicException('meteric: the invoice draft adjuster returned a charge that was never saved.');
        }

        $ids = $returned->map(fn (Charge $charge): string => $charge->id);

        // Read back rather than trust the models handed over. An adjuster works
        // with what it just wrote, and a model in memory is not always the row:
        // a column with a database default is null on the instance that created
        // it, and a charge a competing run has already billed still looks
        // pending on a copy read before it did.
        $extra = Models::query(Charge::class)->whereIn('id', $ids->all())->get()->keyBy('id');

        foreach ($ids as $id) {
            $charge = $extra->get($id);

            if ($charge === null
                || $charge->account_id !== $account->id
                || $charge->currency !== $currency
                || $charge->state !== ChargeState::Pending) {
                throw new \LogicException(
                    'meteric: the invoice draft adjuster returned charge '.$id
                    .', which is not a pending charge on account '.$account->id.' in '.$currency.'.'
                );
            }
        }

        return $charges->values()->concat($ids->map(fn (string $id): Charge => $extra->get($id)));
    }

    /** Does this charge still have a line on a non-void invoice? */
    private function chargeHasLiveLine(Charge $charge): bool
    {
        return Models::query(InvoiceLine::class)
            ->where('charge_id', $charge->id)
            ->whereHas('invoice', fn ($q) => $q->where('state', '<>', InvoiceState::Void->value))
            ->exists();
    }

    /** Clone one invoice line onto $invoiceId under $parentId, keeping charge_id. */
    private function cloneLine(InvoiceLine $line, string $invoiceId, ?string $parentId): InvoiceLine
    {
        return Models::query(InvoiceLine::class)->create([
            'invoice_id' => $invoiceId,
            'charge_id' => $line->charge_id,
            'parent_id' => $parentId,
            'kind' => $line->kind,
            'title' => $line->title,
            'group' => $line->group,
            'line_group' => $line->line_group,
            'description' => $line->description,
            'quantity' => $line->quantity,
            'unit' => $line->unit,
            'unit_minor' => $line->unit_minor,
            'unit_rate' => $line->unit_rate,
            'amount_minor' => $line->amount_minor,
            'tax_rate' => $line->tax_rate,
            'tax_minor' => $line->tax_minor,
            'tax_label' => $line->tax_label,
            'currency' => $line->currency,
            'covers' => $line->covers,
            'dimension_id' => $line->dimension_id,
            'metadata' => $line->metadata,
            'sort' => $line->sort,
        ]);
    }

    /** Persist one manual line (no charge) with account-context tax. */
    private function writeManualLine(Invoice $invoice, ?string $parentId, string $title, Money $amount, ?string $description, ?string $group, LineKind $kind): InvoiceLine
    {
        $taxResult = $this->lines->resolveTax($invoice, $amount);

        $next = (int) ($invoice->lines()->max('sort') ?? -1) + 1;

        return Models::query(InvoiceLine::class)->create([
            'invoice_id' => $invoice->id,
            'charge_id' => null,
            'parent_id' => $parentId,
            'kind' => $kind,
            'title' => $title,
            'group' => $group,
            'description' => $description,
            'quantity' => 1,
            'amount_minor' => $amount->getMinorAmount()->toInt(),
            'tax_rate' => $taxResult->rate,
            'tax_minor' => $taxResult->amount->getMinorAmount()->toInt(),
            'tax_label' => $taxResult->label,
            'currency' => $invoice->currency,
            'sort' => $next,
        ]);
    }

    /**
     * The line as typed, priced and stored.
     *
     * A line carrying no money is written with a zero amount and no tax, which
     * is what keeps it out of every total without `recomputeTotals` having to
     * know the kind exists.
     */
    private function writeTypedLine(Invoice $invoice, ManualLine $line): InvoiceLine
    {
        $currency = $invoice->currency;
        $next = (int) ($invoice->lines()->max('sort') ?? -1) + 1;

        $common = [
            'invoice_id' => $invoice->id,
            'charge_id' => null,
            'parent_id' => null,
            'kind' => $line->kind,
            'title' => $line->title,
            'description' => $line->description,
            'unit' => $line->unit,
            'currency' => $currency,
            'sort' => $next,
        ];

        if (! $line->carriesMoney()) {
            return Models::query(InvoiceLine::class)->create([
                ...$common,
                'quantity' => 0,
                'unit_minor' => null,
                'amount_minor' => 0,
                'tax_rate' => 0,
                'tax_minor' => 0,
                'tax_label' => null,
            ]);
        }

        // The rate first, because a gross entry is read through it. Resolving
        // on the stated price is safe: a rate is a property of the account's
        // treatment, not of the amount. The line's own tax class picks which of
        // the destination's rates applies within that treatment.
        $rate = $this->lines->resolveTax($invoice, $line->unitPrice, $line->taxCategory)->rate;

        $unitNet = $line->netUnitPrice($rate);
        $amount = $line->netTotal($rate);
        $tax = $this->lines->resolveTax($invoice, $amount, $line->taxCategory);

        return Models::query(InvoiceLine::class)->create([
            ...$common,
            'quantity' => $line->quantity,
            // In the currency's own minor unit, whatever scale the price was
            // stated at. A unit price may carry more decimals than the currency
            // does; the line total is computed from the unrounded figure above
            // and only this stored display value is brought back to cents.
            'unit_minor' => Money::of($unitNet->getAmount(), $currency, roundingMode: RoundingMode::HALF_UP)->getMinorAmount()->toInt(),
            'amount_minor' => $amount->getMinorAmount()->toInt(),
            'tax_rate' => $tax->rate,
            'tax_minor' => $tax->amount->getMinorAmount()->toInt(),
            'tax_label' => $tax->label,
            'metadata' => array_filter([
                'discount_percent' => $line->discountPercent > 0.0 ? $line->discountPercent : null,
                'tax_category' => $line->taxCategory === ManualLine::NOT_SUBJECT ? ManualLine::NOT_SUBJECT : null,
            ], fn ($v) => $v !== null),
        ]);
    }

    /** Recompute a draft's totals from its current lines (manual edits). */
    private function recomputeTotals(Invoice $invoice): void
    {
        $this->lines->total($invoice);
    }

    /**
     * @param  list<string>  $accountIds
     * @return Collection<int,Charge>
     */
    private function pendingCharges(array $accountIds, string $currency, ?array $subscriptionIds = null): Collection
    {
        return Models::query(Charge::class)
            ->pending()
            ->whereIn('account_id', $accountIds)
            ->where('currency', $currency)
            ->when($subscriptionIds !== null, fn ($query) => $query->whereIn('subscription_id', $subscriptionIds))
            ->orderBy('created_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * One invoice per subscription, for an account on `InvoiceSplit::PerSubscription`.
     *
     * The pool is read and locked once, so two concurrent runs cannot bill the
     * same charge onto two documents - the same guarantee `invoicePending`
     * gives, taken over the whole set rather than per group. Charges with no
     * subscription are one group of their own: they belong to no subscription
     * to be split by, and dropping them would strand them pending forever.
     *
     * @return list<Invoice>
     */
    private function invoicePerSubscription(BillingAccount $account, string $currency): array
    {
        return DB::transaction(function () use ($account, $currency): array {
            $groups = $this->pendingCharges([$account->id], $currency)
                ->groupBy(fn (Charge $charge): string => (string) $charge->subscription_id);

            $invoices = [];

            foreach ($groups as $charges) {
                $invoice = $this->issue($account, $currency, $charges);

                if ($invoice !== null) {
                    $invoices[] = $invoice;
                }
            }

            return $invoices;
        });
    }

    /** Deterministic batch key so a retried run reuses the same invoice. */
    private function batchKey(Collection $charges): string
    {
        return 'batch_'.substr(hash('sha256', $charges->pluck('id')->sort()->implode('|')), 0, 32);
    }
}
