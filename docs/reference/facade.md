# Meteric facade

`Meteric\Facades\Meteric` is the entry point. It resolves `Meteric\Meteric` from
the container. Every method below is a static call on the facade.

```php
use Meteric\Facades\Meteric;
```

## Subscriptions

#### `subscribe(?Model $customer = null): SubscriptionBuilder`

Start building a subscription. Pass the billable customer model, or omit it and
set the account on the builder. End the chain with `->create()`, or with
`->checkout()` to create the subscription and immediately invoice the first
cycle. See [Subscriptions](/usage/subscriptions).

#### `renew(Subscription $sub, ?CarbonImmutable $at = null, ?LateRenewal $late = null): array`

Accrue the next cycle for every due item, rolling forward through elapsed
periods. Idempotent. Returns the created charges. `LateRenewal::Restart` opens one
period from `$at` on an item whose period ended before it, and the gap is never
billed. See [Renewing after the period ran out](/usage/subscriptions#renewing-after-the-period-ran-out).

#### `changePlan(SubscriptionItem $item, Price $newPrice, ?DowngradePolicy $downgrade = null, ?UpgradePolicy $upgrade = null, ?CarbonImmutable $at = null, ?DiscountsOnSwitch $discounts = null): SubscriptionItem`

Switch an item's plan. Direction is detected from the price. `$upgrade` picks the
upgrade policy, `$downgrade` the downgrade policy (`Defer`, `Discard` or
`Refund`). A price on another recurrence is queued for the renewal under `Defer`
and throws `InvalidArgumentException` under any other policy; that is
`switchTerm()`. `$discounts` `DiscountsOnSwitch::End` on such a queued change cancels
the item's discounts when it lands. See [Plan changes](/usage/plan-changes).

#### `cancelPendingChange(SubscriptionItem $item): SubscriptionItem`

Drop a deferred plan change before it lands; the next renewal bills the current
price.

#### `unusedCharges(SubscriptionItem $item, ?CarbonImmutable $at = null): list<UnusedCharge>`

Each invoiced charge of the item (period, options, addons) whose window runs
past `$at`, with the part after it that no credit note has returned and no
`Discard` change has given up. It reads only. See
[What is still unused](/usage/plan-changes#what-is-still-unused).

#### `forfeits(SubscriptionItem $item, string $originType, string $originId, ?Money $now = null, ?CarbonImmutable $at = null): Money`

What a reduction under `Discard` gives up, over every period already invoiced:
the unused value of one origin above `$now`, its new full-period amount, or all
of it when null. Writes nothing. See
[What a Discard change gives up](/usage/plan-changes#what-a-discard-change-gives-up).

#### `previewChange(SubscriptionItem $item, Money $full, ?CarbonImmutable $at = null): array`

What a change that adds `$full` to each period would charge from `$at`: one
`WindowAmount` (`covers`, `amount`) per period already paid, before discounts.
It is empty in arrears and on trial, where the period end bills the change.
Writes nothing. See
[Periods paid ahead](/usage/plan-changes#periods-paid-ahead).

#### `overridePrice(SubscriptionItem $item, int $amountMinor): SubscriptionItem`

Bill one item a custom amount from its next accrual. A plan change, a deferred
change landing and a term switch drop the override.

#### `clearPriceOverride(SubscriptionItem $item): SubscriptionItem`

Return to the product's own price from the next accrual. The override row stays
for history.

#### `repriceAccrual(SubscriptionItem $item): array`

Restate the running period's pending charges at what the item bills today: the
base line, relative addons, and the discounts already raised against it. Returns
the charges whose amount changed. Throws `AccrualNotRepriceable` once the period
holds an invoiced, settled or void charge. See
[Repricing a period that has already accrued](/usage/products-and-prices#repricing-a-period-that-has-already-accrued).

#### `switchTerm(SubscriptionItem $item, Price $newPrice, ?CarbonImmutable $at = null, ?DowngradePolicy $downgrade = null, ?DiscountsOnSwitch $discounts = null): SubscriptionItem`

Settle the running period and open a new one from `$at` on the new price's term.
A renewal that is due runs first, its period's usage included. The closing
window's usage is rolled up, an in-arrears period bills the part that ran, the
unused rest of a prepaid period is returned by credit note under `Refund` or
forfeited under `Discard` (null reads `meteric.proration.downgrade`), and the new
period is accrued whole, billed at its start or, in arrears, at its end. Throws
`TermNotSwitchable`, and `InvalidArgumentException` for `Defer`. `DiscountsOnSwitch::End`
cancels the item's discounts after the closing window is settled, so the new
period bills without them; `Keep` (null) carries their terms on. See [Term changes](/usage/plan-changes#term-changes).

#### `previewTermSwitch(SubscriptionItem $item, Price $newPrice, ?CarbonImmutable $at = null, ?DiscountsOnSwitch $discounts = null): TermSwitchPreview`

What `switchTerm()` would write, without writing it: the closing and opening
periods, the settlement billed now (the part of an in-arrears period that ran and
any renewal that is due), the rated usage with a line per dimension, what `Refund`
would return for the unused rest, the new period's amount and whether it bills at
its start or its end, and tax on what is billed now and on the new period. The
figures equal the documents the switch then issues. Same guards.

#### `rebasePeriod(SubscriptionItem $item, CarbonImmutable $newEnd, bool $prorate = false, ?CarbonImmutable $at = null, ?DowngradePolicy $downgrade = null): SubscriptionItem`

Move an item's period end, keeping its start. The subscription's period follows
the earliest active item. With `$prorate`, the span between the old end and the
new one is settled at the full period rate: an extension is one pending
`Prorated` line for the part not already billed, a shortening is returned by
credit note under `Refund` and forfeited under `Discard`. Null `$downgrade` reads
`meteric.proration.downgrade`; `Defer` throws `InvalidArgumentException`. Throws `PeriodNotRebasable` for an inactive
or one-off item, or an end not after the start. See
[Rebase a period](/usage/subscriptions#rebase-a-period).

#### `previewRebase(SubscriptionItem $item, CarbonImmutable $newEnd, ?CarbonImmutable $at = null): RebasePreview`

What `rebasePeriod()` would write, without writing it: the target period, the
line kind (`Prorated` for an extension, otherwise null) and the absolute amount,
for a shortening the value of the span given up. Same guards.

#### `billFrom(SubscriptionItem $item, CarbonImmutable $from): SubscriptionItem`

Bill an item from `$from`, which may lie before the start of its running period.
The next renewal opens and bills the period starting there. Throws
`PeriodNotRebasable` for an inactive or one-off item, or when a charge covering
`$from` or later still stands. See
[Bill a voided period from another date](/usage/subscriptions#bill-a-voided-period-from-another-date).

#### `previewBillFrom(SubscriptionItem $item, CarbonImmutable $from): Period`

The period `billFrom()` leaves for the next renewal to bill, without writing
anything. Same guards.

#### `cancel(Subscription $sub, string|CarbonImmutable $at = 'period_end', ?CarbonImmutable $when = null, array $meta = []): Subscription`

Cancel at `'period_end'` (default), `'now'`, or a future term boundary. No
automatic refund. `$meta` stores cancellation data (a reason, a survey answer) on
the subscription metadata under `cancellation`. See
[Subscriptions](/usage/subscriptions#cancel).

#### `cancellationOptions(Subscription $sub, int $count = 3): array`

The next `$count` term boundaries that fall at or after the minimum term and
still satisfy the product's notice window, as a `list<CarbonImmutable>`. Render
these as a "cancel at end of period N" choice.

#### `committedUntil(Subscription $sub): ?CarbonImmutable`

The moment the subscription stops being committed: the latest minimum term end
across its active items, or `null` where none was sold on a term. See
[Minimum term](/usage/subscriptions#minimum-term).

#### `processDueCancellations(?CarbonImmutable $at = null): int`

Enact scheduled cancellations whose boundary has passed: cancel the subscription
and fire `SubscriptionCanceled`. Returns the count. `meteric:run` calls this, so
you rarely call it directly.

#### `pause(Subscription $sub): Subscription`

Suspend billing (state → `paused`). `renew()` accrues nothing while paused.

#### `resume(Subscription $sub, ?CarbonImmutable $at = null): Subscription`

Resume billing (state → `active`) from `$at`, defaulting to now.

#### `reactivate(Subscription $sub): Subscription`

Take back a cancellation that has taken effect (state `canceled` → `active`).
Throws `NotReactivatable` for any other state. See
[Reactivate](/usage/subscriptions#reactivate).

## Orders

#### `createOrder(?Model $customer = null): OrderBuilder`

Open a persisted, immutable order. Build the cart with `add()` / `addon()` /
`option()`, end with `->create()` to store a pending order, then pay or confirm
it later. No subscription, charge, or invoice exists until the order is paid. See
[Orders](/usage/orders).

#### `payOrder(Order $order, Money $amount, ?string $ref = null): Order`

Pay an order in full and materialize its subscription and a paid invoice holding
only that subscription's charges.

#### `confirmOrder(Order $order): Order`

Convert a zero-total order with no payment, e.g. a fully trialed signup.

#### `materializeLine(Order $order, string $group, Subscription $subscription, ?Model $resource = null, ?CarbonImmutable $at = null): SubscriptionItem`

Materialize one frozen line, by group, onto a subscription the host owns: the
item, its addons and options, and that line's frozen charges. For hosts that
want one subscription per line. Throws `LineNotMaterializable` for a base price
that cannot renew exactly as an item. See
[One subscription per line](/usage/orders#one-subscription-per-line).

#### `completeOrder(Order $order, ?Subscription $subscription = null, array $meta = [], ?CarbonImmutable $at = null): Order`

Close a pending order as converted without materializing anything: stamps
`converted_at` and the subscription when given, merges `$meta` into the
metadata, fires `OrderConverted`. Throws for an order that is not pending. See
[Completing an order by other means](/usage/orders#completing-an-order-by-other-means).

#### `cancelOrder(Order $order): Order`

Cancel a pending order. No-op once terminal.

#### `expireOrders(?CarbonImmutable $at = null): int`

Expire pending orders past their expiry. Returns the count. `meteric:run` calls
this, so you rarely call it directly.

## Items: addons, options, quantity

#### `addAddon(SubscriptionItem $item, Price $price, ?string $group = null, float $qty = 1, ?CarbonImmutable $at = null, ?DowngradePolicy $downgrade = null): Addon`

Book a prorated addon. Members of the same `group` are swapped, the old one's
unused value settled under `$downgrade`.

#### `removeAddon(Addon $addon, ?CarbonImmutable $at = null, ?DowngradePolicy $downgrade = null): void`

Remove an addon mid-cycle. The prorated unused portion is returned by credit note
under `Refund` or forfeited under `Discard`. Throws `InvalidArgumentException`
for an addon that is not active.

#### `setAddonQuantity(Addon $addon, float $qty, ?CarbonImmutable $at = null, ?DowngradePolicy $downgrade = null): Addon`

Change an addon's quantity. An increase is charged now, prorated over the rest
of the period; a decrease follows `$downgrade`. See
[Addons and options](/usage/addons-and-options).

#### `setOption(SubscriptionItem $item, string $key, string $value, string $type, ?Price $price = null, float $qty = 1, ?CarbonImmutable $at = null, ?float $min = null, ?float $max = null, ?string $label = null, ?DowngradePolicy $downgrade = null): ItemOption`

Set a configurable option (slots, OS, toggle). Prorates the price delta when a
`price` is given; the option then recurs every renewal. `$min`/`$max` bound a
quantity and throw `InvalidArgumentException` when violated. `$value` is the raw
value the provisioning system reads (e.g. `1024`); `$label` is the display value
(e.g. `1 GB RAM`). Both snapshot onto the item, so deleting the catalog option
later does not change the selection.

#### `chooseOption(SubscriptionItem $item, ProductOptionValue $value, float $qty = 1, ?CarbonImmutable $at = null, ?DowngradePolicy $downgrade = null): ItemOption`

Apply a declared catalog option value. Reads the key, type, bounds, price, raw
value, and display label off the `ProductOptionValue`, then calls `setOption`.

#### `setQuantity(SubscriptionItem $item, float $qty, ?CarbonImmutable $at = null, ?DowngradePolicy $downgrade = null): SubscriptionItem`

Change an item's base quantity, prorating `amountFor(new) - amountFor(old)`. A
decrease follows `$downgrade`.

#### `applyDiscount(SubscriptionItem $item, DiscountSpec $spec): Discount`

Attach a discount to a live item. It comes off the item's renewals, one term
per billed period, until exhausted or canceled. See
[Discounts](/usage/discounts#a-discount-on-a-live-subscription).

#### `cancelDiscount(Discount $discount): Discount`

Stop a discount before its terms run out. Invoices already issued keep it.

## Usage

#### `billingCycle(SubscriptionItem $item): ?Period`

The current billing cycle window for an item. Query your usage API for this
range, then report the result with `recordUsage`.

#### `recordUsage(SubscriptionItem $item, string $dimension, float $quantity, ?CarbonImmutable $occurredAt = null, ?string $key = null): UsageRecord`

Report metered usage for a dimension. Idempotent on `key`.

#### `rollupUsage(SubscriptionItem $item, Period $period): array`

Roll up an item's usage window into in-arrears charges. Returns the created
charges. See [Usage billing](/usage/usage-billing).

## Quoting

#### `quote(): QuoteBuilder`

Start a read-only quote for checkout rendering. Nothing is persisted. See
[Quotes and checkout](/usage/quotes-and-checkout).

## Invoicing and payments

#### `charge(BillingAccount $account, Money $amount, string $title, ?string $group = null, ?string $description = null, LineKind $kind = LineKind::OneOff): Charge`

Add a one-off custom charge to an account; it accrues as `pending` and the next
billing run bills it. For a standalone document now, use `createInvoice`.
Throws `InvalidArgumentException` on a negative amount unless `$kind` is
`LineKind::Discount`.

#### `invoicePending(BillingAccount $account, ?string $currency = null, bool $force = false, ?array $subscriptionIds = null): ?Invoice`

Collect an account's pending charges in one currency and issue them via the
bound driver. Returns the invoice, or `null` when nothing is pending or nothing
positive is left to bill. A discount that does not fit whole stays pending for a
later invoice. Currency defaults to the account's. A collective account returns `null` until its
collection date; `force: true` bills it now.

#### `invoiceAllPending(BillingAccount $account, bool $force = false): array`

Invoice every currency that has pending charges for the account, not just the
account's default. A subscription or usage dimension can carry its own currency,
so billing only the default would strand the rest as permanently pending.
Returns the issued invoices, one per currency, as a `list<Invoice>`.

#### `invoiceConsolidated(BillingAccount $payer, ?string $currency = null, bool $force = false): ?Invoice`

Bill the payer's own and all child accounts' pending charges onto a single
invoice, itemized per account.

#### `setInvoiceSchedule(BillingAccount $account, InvoiceSchedule $schedule, ?int $day = null, ?CarbonImmutable $at = null): BillingAccount`

`Immediate` issues an invoice per billing event; `Collective` pools pending
charges and issues them on collection day `$day` (1 to 31). See
[Collective invoicing](/usage/invoicing#collective-invoicing).

#### `setInvoiceSplit(BillingAccount $account, InvoiceSplit $split): BillingAccount`

`Pooled` puts all pending charges on one invoice; `PerSubscription` issues one
invoice per subscription. See
[One invoice per subscription](/usage/invoicing#one-invoice-per-subscription).

#### `invoiceCollective(BillingAccount $account, ?CarbonImmutable $at = null): list<Invoice>`

Bill a collective account for the cycle that has closed. Idempotent: nothing is
issued while the account's stamp already covers the boundary.

#### `dueForCollection(?CarbonImmutable $at = null): Builder`

The collective accounts whose collection date has come, for a billing run.

#### `recordPayment(Invoice $invoice, Money $amount, ?string $reference = null): Payment`

Record an inbound payment against an invoice and advance its state.

#### `reversePayment(Payment $payment, string $reason, ?Money $amount = null): Payment`

Record a returned payment: the invoice reopens, its charges go back to
`invoiced`, and `PaymentReversed` fires. It reverses what the payment still
holds after earlier reversals and refunds, or `$amount` of it. Nothing left to
reverse, or an amount above what is held, throws `PaymentNotReversible`. See
[Reversing a payment](/usage/invoicing#reversing-a-payment).

#### `creditNote(Invoice $invoice, Money $amount, ?string $reason = null, array $meta = []): CreditNote`

Issue a credit note reversing `$amount` (net) of an invoice. The driver mirrors
the invoice's tax on top and fires `CreditNoteIssued`. Meteric does not refund;
your gateway does. A note that clears what an open or partly paid invoice owes
settles it and fires `InvoicePaid` with a null payment. See [Credit notes and refunds](/usage/invoicing#credit-notes-and-refunds).

#### `creditNoteLines(Invoice $invoice, array $lines, ?string $reason = null, array $meta = []): CreditNote`

Issue a credit note line by line: each entry is `['invoice_line_id' => ..., 'net_minor' => ..., 'title' => ?]`,
taxed as its invoice line was. Refuses a line above its remaining creditable net.
See [Credit note lines](/usage/invoicing#credit-note-lines).

#### `recordRefund(Payment $payment, Money $amount, ?CreditNote $creditNote = null, ?string $reference = null): Refund`

Record money returned against a payment, up to its unrefunded remainder. The
payment and its allocations do not change; a refund without a credit note
reopens what the invoice owes by the amount sent back. See
[Recording a refund](/usage/invoicing#recording-a-refund).

#### `voidInvoice(Invoice $invoice, bool $voidCharges = false): Invoice`

Void an unpaid invoice. Refuses once any payment or a non-void credit note
exists; correct a paid or finalized invoice with a credit note instead. Returns each referenced charge to
`pending` unless it still has a line on another non-void invoice, or is settled
or soft-deleted.

#### `draftInvoice(BillingAccount $account, ?string $currency = null, ?array $subscriptionIds = null): Invoice`

Open an editable draft from the account's pending charges. Builds the lines and
flips each charge to `invoiced`. No number, due date, or `InvoiceIssued`.

#### `createInvoice(BillingAccount $account, ?string $currency = null): Invoice`

Open an empty editable draft with no charges. Build it with `addLine` /
`addSubLine`.

#### `addLine(Invoice $invoice, string $title, Money $amount, ?string $description = null, ?string $group = null, LineKind $kind = LineKind::OneOff): InvoiceLine`

Add a top-level line (no charge) to a draft. Recomputes totals. Throws on a
non-draft.

#### `addManualLine(Invoice $invoice, ManualLine $line): InvoiceLine`

Add a typed line to a draft: quantity, unit price entered net or gross, and a
line discount. See [Lines somebody typed](/usage/invoicing#lines-somebody-typed).

#### `addSubLine(InvoiceLine $parent, string $title, Money $amount, ?string $description = null, LineKind $kind = LineKind::Option): InvoiceLine`

Add a sub-line nested under `$parent` on a draft. Recomputes totals.

#### `removeLine(InvoiceLine $line): void`

Remove a line from a draft (cascades its sub-lines). Returns the charge to
`pending` when the removed line was its last live line.

#### `copyInvoice(Invoice $source): Invoice`

Clone an invoice's header and lines (with the `parent_id` hierarchy) into a fresh
draft, keeping each line's `charge_id`. No charge is duplicated.

#### `finalizeInvoice(Invoice $draft): Invoice`

Send a draft's current lines through the driver, set the due date, flip to
`open`, and fire `InvoiceIssued`. Throws `LogicException` on a non-draft or a
draft whose total is below zero.

#### `markOverdue(?CarbonImmutable $at = null): int`

Mark invoices past their due date as `past_due` and fire `InvoiceOverdue`.
Returns the count. `meteric:run` calls this, so you rarely call it directly.

#### `driver(): InvoiceDriver`

The bound invoice driver instance.

## Tax

#### `currencyForCountry(?string $country): string`

The currency a buyer in this country is priced in, from the
`meteric.country_currencies` map, or the default currency. Nothing is converted.

#### `currencies(): list<string>`

Every currency this installation prices in, the default first.

#### `viesCheck(string $countryCode, string $vatNumber, array $trader = [], array $requester = []): ViesResult`

Qualified VIES check: validates an EU VAT id and, when `$trader` details are
passed, returns VIES's registered name and address plus per-field match flags for
a "details do not match" warning. The `consultationNumber` is your audit
reference. Tax computation runs the resolvers' own VIES check; this one is for
the UI warning and the record. Throws `ViesRequestFailed` when VIES answers
without a verdict. See [Tax](/usage/tax).
