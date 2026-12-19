# Scenarios

The scenarios are end-to-end stories that run every flow a hosting panel drives
through the `Meteric` facade, at a fixed clock, and assert the money: each
invoice line with its kind and amount, net, tax and gross in minor units, the
subscription and period state, and the events fired. Every expected amount is
worked out by hand in the test. Where a flow behaves differently by billing
method, the same story runs as a dataset across the methods.

They live in `tests/Scenarios/` and run as their own suite:

```bash
vendor/bin/pest --testsuite=Scenarios
```

CI runs them as the `scenarios` job. The tables below say, per flow and billing
method, what happens to the money and which test file proves it. A claim on
this page or on the usage pages that a scenario exercises is checked against
the code by that scenario.

The stories use one catalogue: Server S at €10.00 a month, Server M at €20.00 or
€30.00, Extra IPv4, Backup slot and Storage GB as extras, sold to Acme GmbH. A US
account pays no VAT, so gross equals net unless the row says otherwise.

## Orders and checkout

| Flow | Billing method | What happens to the money | Test |
|------|----------------|---------------------------|------|
| Subscribe | Prepaid monthly | The first month is billed at signup; the period runs to the same day next month. | `tests/Scenarios/CheckoutScenarioTest.php` |
| Order and pay | Prepaid, monthly or yearly, with or without setup fee | One paid invoice for the period plus the setup fee; a retried payment changes nothing. | `tests/Scenarios/CheckoutScenarioTest.php` |
| Order with trial | Prepaid | Only the setup fee is due now (nothing without one); the subscription is trialing. | `tests/Scenarios/CheckoutScenarioTest.php` |
| Order trial end | Prepaid | The first paid period bills when the trial ends. | `tests/Scenarios/CheckoutScenarioTest.php` |
| Basket | Prepaid monthly or yearly, German VAT | Base, addon, options and a one-term discount on one invoice whose total equals the quote. | `tests/Scenarios/CheckoutScenarioTest.php` |
| Order | Postpaid | Nothing is owed at checkout except a setup fee; the period is billed at its end. | `tests/Scenarios/CheckoutScenarioTest.php` |
| Quote postpaid | Postpaid, German VAT | Nothing is due now; the recurring gross equals the invoice at period end. | `tests/Scenarios/CheckoutScenarioTest.php` |
| Materialize lines | Prepaid, invoiced by hand | Each order line becomes an item on a host subscription; the draft takes a Discount line and is finalized. | `tests/Scenarios/CheckoutScenarioTest.php` |
| Confirm unpaid order | Immediate or collective schedule | Immediate issues an open invoice; collective pools the charges to the collection date. | `tests/Scenarios/CheckoutScenarioTest.php` |
| Pay order | Collective schedule | Paying invoices at once, even on a collective account. | `tests/Scenarios/CheckoutScenarioTest.php` |
| Pay order with other pending charges | Prepaid | The order's invoice holds only its own subscription's charges; the rest stay pending. | `tests/Scenarios/CheckoutScenarioTest.php` |
| Quote, then subscribe | Prepaid monthly or yearly | The quote's due-now total equals the invoice issued at checkout. | `tests/Scenarios/QuoteOrderLifecycleScenarioTest.php` |
| Quote, order, pay, renew | Prepaid and postpaid, German, Dutch, reverse charge and no VAT | Tax is rounded on each part, so the quoted, charged and invoiced totals are the same to the cent, and a renewal bills the quoted recurring gross. | `tests/Scenarios/QuoteMatchesInvoiceScenarioTest.php` |
| Frozen price, expiry, cancel, complete, approval | Any | An order holds its price after a catalogue change, expires after a day, refuses conversion once canceled or expired, and a completed plan-change order charges nothing. | `tests/Scenarios/QuoteOrderLifecycleScenarioTest.php` |
| Account transfer | Any | Every record moves to the surviving account; no amount, number or state changes, and later billing lands there. | `tests/Scenarios/AccountTransferScenarioTest.php` |

## Renewal, cancellation and usage

| Flow | Billing method | What happens to the money | Test |
|------|----------------|---------------------------|------|
| Renewal | Prepaid monthly or yearly | Each boundary bills the coming period. | `tests/Scenarios/RenewalScenarioTest.php` |
| Renewal | Postpaid monthly or yearly | Each boundary bills the period just delivered. | `tests/Scenarios/RenewalScenarioTest.php` |
| Renewal of a period charged at its start | Postpaid, billed before postpaid timing | A period already charged at its start is not charged again at its end. | `tests/Scenarios/RenewalScenarioTest.php` |
| Retry, early renewal, the billing run | Prepaid | A window is billed once; an early renewal bills the next period and the boundary adds nothing; a late run catches up every missed cycle. | `tests/Scenarios/RenewalScenarioTest.php` |
| Renewal | Immediate or collective schedule | Immediate issues one invoice per renewal; collective pools them until the collection day. | `tests/Scenarios/RenewalScenarioTest.php` |
| Late renewal, restarted | Prepaid monthly, on time, one day, ten days and two periods late | On time the month follows on from the old end; late it runs from the renewal and costs one month, the gap unbilled. The default catches up instead. | `tests/Scenarios/RenewalScenarioTest.php` |
| Late renewal, restarted | Prepaid, retried, restarted again, then the tick | The fresh period is billed once. | `tests/Scenarios/RenewalScenarioTest.php` |
| Late renewal, restarted | Prepaid, discount with terms left, deferred term change | The discount spends a term on the fresh period; the deferred yearly price lands on it. | `tests/Scenarios/RenewalScenarioTest.php` |
| Late renewal, restarted | Postpaid with usage | The period that ran bills with its usage, the gap's usage is never billed, the fresh period bills at its end. | `tests/Scenarios/RenewalScenarioTest.php` |
| Renewal gate | Two subscriptions, one refused | The tick renews the one the gate allows and leaves the other. | `tests/Scenarios/RenewalScenarioTest.php` |
| Overdue | Prepaid | An unpaid invoice is flagged once and the subscription goes past due, but still renews. | `tests/Scenarios/RenewalScenarioTest.php` |
| Trial end | Prepaid | The first paid period bills when the trial ends, and a plan change during the trial charges and refunds nothing. | `tests/Scenarios/RenewalScenarioTest.php` |
| Cancel at period end | Prepaid, postpaid flat or postpaid usage | The final window is billed and nothing after it. | `tests/Scenarios/CancellationScenarioTest.php` |
| Cancel now | Prepaid, postpaid flat or postpaid usage | Prepaid refunds nothing; postpaid bills the part of the period already run, and usage up to the cancellation. | `tests/Scenarios/CancellationScenarioTest.php` |
| Minimum term and notice | With or without a minimum term, with notice | The offered dates start after the term and the notice; `now` is always allowed. | `tests/Scenarios/CancellationScenarioTest.php` |
| Pause and resume | Prepaid | Nothing is billed while paused; resuming bills a fresh period, or only the part of it after a period already paid. | `tests/Scenarios/CancellationScenarioTest.php` |
| Scheduled cancel inside the next period | Prepaid | The next period is billed only up to the cancel date, as a prorated line. | `tests/Scenarios/CancellationScenarioTest.php` |
| Usage | Flat, usage-rated, flat plus usage | Usage is billed in arrears for each closed cycle, after the allowance, per unit or per block, capped. | `tests/Scenarios/UsageScenarioTest.php` |
| Late usage | Cap, allowance, canceled item | A reading for a window already billed is rated with the whole window and the difference is billed as a late charge. | `tests/Scenarios/UsageScenarioTest.php` |
| Usage readings | Sum, max or last, repeated keys | A reading is kept once per key and combined by the dimension's aggregation. | `tests/Scenarios/UsageScenarioTest.php` |

## Plan changes

| Flow | Billing method | What happens to the money | Test |
|------|----------------|---------------------------|------|
| Upgrade | Prepaid monthly or yearly, Prorate | One prorated line for the price difference over the rest of the period. | `tests/Scenarios/UpgradeScenarioTest.php` |
| Upgrade | Prepaid, renewed ahead | One line for the rest of the running period and one for each later period already paid. | `tests/Feature/PaidAheadChangeTest.php` |
| Upgrade | Prepaid, Defer | Nothing now; the renewal bills the new plan. A pending change can be withdrawn. | `tests/Scenarios/UpgradeScenarioTest.php` |
| Upgrade | Prepaid, Discard | Nothing now; the item moves at once and the renewal bills the new plan. | `tests/Scenarios/UpgradeScenarioTest.php` |
| Upgrade or downgrade | Postpaid flat | The old price is billed at the change for the part already run, the new price for the rest at the period end. | `tests/Scenarios/UpgradeScenarioTest.php` |
| Upgrade | Postpaid hourly, every policy | The price swaps at once; usage before the change bills at the old rate under the old plan's name. | `tests/Scenarios/UpgradeScenarioTest.php` |
| Upgrade over a queued downgrade | Prepaid | An immediate upgrade drops the deferred downgrade, and the renewal bills the upgraded plan. | `tests/Scenarios/UpgradeScenarioTest.php` |
| Plan change onto another cycle | Prepaid | Refused unless deferred; a cycle change that applies now is a term switch. | `tests/Scenarios/UpgradeScenarioTest.php`, `tests/Scenarios/TermSwitchScenarioTest.php` |
| Upgrade after a missed renewal | Prepaid | The due renewal is billed first, then the upgrade is prorated from its own date. | `tests/Scenarios/UpgradeScenarioTest.php` |
| Downgrade | Prepaid, Defer or Discard | Nothing comes back; the renewal bills the cheaper plan. | `tests/Scenarios/DowngradeScenarioTest.php` |
| Downgrade | Prepaid, Refund | Line-level credit notes for the unused difference against the invoice that billed the period; nothing invoiced swaps with no note. | `tests/Scenarios/DowngradeScenarioTest.php` |
| Refund downgrade, discounted or already credited | Prepaid, percent discount or an earlier note | The note is reduced in the share the period was discounted and capped at what the invoice still holds; a fully discounted period returns nothing. | `tests/Scenarios/DowngradeScenarioTest.php` |
| Downgrade | Postpaid hourly, every policy | The price swaps at once; no credit notes. | `tests/Scenarios/DowngradeScenarioTest.php` |
| Term switch | Prepaid, monthly to yearly or yearly to monthly, Refund or Discard | The running period closes, its unused rest is returned by credit note or forfeited, and a whole period on the new term is billed. Defer is refused. | `tests/Scenarios/TermSwitchScenarioTest.php` |
| Term switch | Postpaid, monthly to yearly on day 10, yearly to monthly in month 5, German VAT | The part already run is billed now and the new term at its end. Every document is asserted line by line, and the ledger adds up to the delivered days at each price, each day billed once. | `tests/Scenarios/TermSwitchScenarioTest.php` |
| Term switch | Postpaid, flat plus usage | Usage up to the switch is billed with the part that ran; usage after it bills with the new period. | `tests/Scenarios/TermSwitchScenarioTest.php` |
| Term switch | Postpaid, percent or fixed discount, one term or several | Each billed period spends a term. A fixed discount on the part that ran takes only its share of the period. | `tests/Scenarios/TermSwitchScenarioTest.php` |
| Term switch | Prepaid and postpaid, percent or fixed discount with terms left, discounts ended, refunded or forfeited, now or deferred | The closing window keeps its share of the discount; the new term and its renewals are billed without it, and the discount is canceled. | `tests/Scenarios/TermSwitchScenarioTest.php` |
| Term switch | Postpaid, with an addon | The addon bills with the part that ran, then scaled to the new term. | `tests/Scenarios/TermSwitchScenarioTest.php` |
| Term change | Catalog addon and option, 30 days to a month and a month to a year, now or deferred | Each moves to its price for the new term; a missing price refuses the change, or holds a deferred one at the renewal. | `tests/Feature/TermItemsTest.php` |
| Term switch | Postpaid, at the renewal boundary | The renewal bills the period that ended; the switch bills nothing now. | `tests/Scenarios/TermSwitchScenarioTest.php` |
| Term switch | Postpaid, cancelled now the next day | The day the new term ran is billed at cancellation. | `tests/Scenarios/TermSwitchScenarioTest.php` |
| Term switch | Postpaid, plan change in the new period | The new period bills in two parts, at the old plan up to the change and at the new plan at its end. | `tests/Scenarios/TermSwitchScenarioTest.php` |
| Term switch | Postpaid, renewal lagging | The due renewal runs first: the elapsed period bills whole with its usage, then the part that ran. | `tests/Scenarios/TermSwitchScenarioTest.php` |
| Term switch | Postpaid, collective invoice schedule | The part that ran waits for the collective invoice. | `tests/Scenarios/TermSwitchScenarioTest.php` |
| Term switch preview | Prepaid and postpaid, every story above | `previewTermSwitch()` states what the switch invoices now and what the new period bills, net, tax and gross, equal to the documents issued. | `tests/Scenarios/TermSwitchScenarioTest.php` |
| Term change at the renewal | Prepaid and postpaid, monthly to yearly or yearly to monthly, Defer | Nothing moves inside the period. The renewal bills the period that ran on the old term and opens the next on the new one, billed whole at its start (prepaid) or its end (postpaid). | `tests/Scenarios/TermSwitchScenarioTest.php` |
| Term change at the renewal, overtaken | Prepaid | Dropped by `cancelPendingChange()` or an immediate change, or never applied when the subscription ends at the period end. | `tests/Scenarios/TermSwitchScenarioTest.php` |
| Term switch after earlier notes or an upgrade | Prepaid, Refund | The refund is capped at what the month's invoices still hold, an upgrade's invoice included. | `tests/Scenarios/TermSwitchScenarioTest.php` |
| Billing-date rebase | Prepaid, extend or shorten, prorated or not, Refund or Discard | An extension is charged at the full rate and a shortening refunded or forfeited, or the dates move free; the renewal bills a full period from the new end. | `tests/Scenarios/RebaseScenarioTest.php` |
| Billing-date rebase | Postpaid | Only the dates move; the new end bills the period as it ran. | `tests/Scenarios/RebaseScenarioTest.php` |
| Rebase back and forth | Prepaid | Extending back over days already paid for bills nothing. | `tests/Scenarios/RebaseScenarioTest.php` |
| Price override | Prepaid | The item bills the custom amount from its next accrual, or the current one when repriced; a plan or term change drops it. | `tests/Scenarios/PriceOverrideScenarioTest.php` |

## Addons, options and discounts

| Flow | Billing method | What happens to the money | Test |
|------|----------------|---------------------------|------|
| Addons | Prepaid monthly or yearly, Refund or Discard | An increase is charged now, prorated; a decrease is refunded by credit note or forfeited; the renewal bills base plus addons. | `tests/Scenarios/AddonOptionScenarioTest.php` |
| Relative addon | Prepaid monthly or yearly | Priced as a share of the base, prorated when booked. | `tests/Scenarios/AddonOptionScenarioTest.php` |
| Quantity option | Monthly, yearly scaled, yearly term price | Same rule as addons; options scale to the item's term. | `tests/Scenarios/AddonOptionScenarioTest.php` |
| Addon on a postpaid item | Postpaid | Billed once with the period at its end. | `tests/Scenarios/AddonOptionScenarioTest.php` |
| Quantity change | Prepaid, volume tiers, Refund | Priced as the difference between the two volume totals, prorated. | `tests/Scenarios/AddonOptionScenarioTest.php` |
| Remove an addon twice | Prepaid | The second removal is refused. | `tests/Scenarios/AddonOptionScenarioTest.php` |
| Discount | Percent or fixed, monthly or yearly, prepaid or postpaid | Comes off base, options and addons on each billed period until its terms run out. | `tests/Scenarios/DiscountScenarioTest.php` |
| Discount at checkout | Prepaid, 100% Setup plus a percent | The setup fee is waived and the first period discounted. | `tests/Scenarios/DiscountScenarioTest.php` |
| Cancel a discount | Prepaid, German VAT | Later invoices bill the full price; earlier invoices are untouched. | `tests/Scenarios/DiscountScenarioTest.php` |
| Discount on a mid-period change | Prepaid upgrade or addon booking | The running discount comes off the prorated charge and spends no term. | `tests/Scenarios/DiscountScenarioTest.php` |
| Preview of a discounted change | No, one or stacked discounts, ended or not started | `changeLines()` states the lines the invoice then carries. | `tests/Scenarios/DiscountScenarioTest.php` |
| Discount on a period billed in parts | Postpaid, plan change mid-period | The period is discounted once across its parts. | `tests/Scenarios/DiscountScenarioTest.php` |
| Void with charges | Prepaid, one-term discount | Voiding the invoice that spent the term gives the term back. | `tests/Scenarios/DiscountScenarioTest.php` |

## Invoices, payments and tax

| Flow | Billing method | What happens to the money | Test |
|------|----------------|---------------------------|------|
| Payments | Any | Partially paid, then paid; charges settle when paid in full; an overpayment stays on the invoice. | `tests/Scenarios/PaymentScenarioTest.php` |
| Reversal and return fee | Any | The invoice reopens, the claim stands, a payment reverses once and only what it holds after refunds, in part or whole, and a return fee is a new one-off invoice. | `tests/Scenarios/PaymentScenarioTest.php` |
| Credit notes | Single amount or per line | Net plus the tax that was charged, per line at each line's own rate, never above the invoice. A note lowers what is owed, so a note and a payment, or a note alone, settle the invoice and bring a past due subscription back. | `tests/Scenarios/CreditNoteScenarioTest.php` |
| Void | With or without voiding charges | Charges go back to pending for re-billing, or are written off; an invoice with a credit note is refused. | `tests/Scenarios/CreditNoteScenarioTest.php` |
| Manual invoice and charge | Any | A typed draft prices quantity, gross entry and discounts, rounding once per line; a custom charge rides the next invoice. A discount that does not fit waits for the next invoice without holding the charges, an adjuster's discount is capped at zero, and a negative charge or invoice is refused. | `tests/Scenarios/ManualInvoiceScenarioTest.php` |
| Schedule and split | Immediate or collective, pooled or per subscription | The schedule decides when pending charges become a document, the split how many. | `tests/Scenarios/CollectiveScenarioTest.php` |
| Consolidated billing | Payer with child accounts | One invoice for the payer's subtree, taxed on the payer's profile. | `tests/Scenarios/CollectiveScenarioTest.php` |
| Tax | DE, other EU consumer, EU business, non-EU, exempt | Destination rate, reverse charge with a VAT id, zero outside the EU, frozen on the invoice. | `tests/Scenarios/TaxScenarioTest.php` |

## Keeping this page current

`tests/Scenarios/ScenarioDocsTest.php` fails when a test file named on this page
does not exist, or when a file in `tests/Scenarios/` is not named here. A new
scenario file gets a row in the same commit.
