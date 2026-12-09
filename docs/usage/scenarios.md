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
| Basket | Prepaid monthly or yearly, German VAT | Base, addon, options and a one-term discount on one invoice whose total equals the quote. | `tests/Scenarios/CheckoutScenarioTest.php` |
| Order | Postpaid | Nothing is owed at checkout except a setup fee; the period is billed at its end. | `tests/Scenarios/CheckoutScenarioTest.php` |
| Materialize lines | Prepaid, invoiced by hand | Each order line becomes an item on a host subscription; the draft takes a Discount line and is finalized. | `tests/Scenarios/CheckoutScenarioTest.php` |
| Confirm unpaid order | Immediate or collective schedule | Immediate issues an open invoice; collective pools the charges to the collection date. | `tests/Scenarios/CheckoutScenarioTest.php` |
| Pay order | Collective schedule | Paying invoices at once, even on a collective account. | `tests/Scenarios/CheckoutScenarioTest.php` |
| Quote, then subscribe | Prepaid monthly or yearly | The quote's due-now total equals the invoice issued at checkout. | `tests/Scenarios/QuoteOrderLifecycleScenarioTest.php` |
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
| Overdue | Prepaid | An unpaid invoice is flagged once and the subscription goes past due, but still renews. | `tests/Scenarios/RenewalScenarioTest.php` |
| Cancel at period end | Prepaid, postpaid flat or postpaid usage | The final window is billed and nothing after it. | `tests/Scenarios/CancellationScenarioTest.php` |
| Cancel now | Prepaid, postpaid flat or postpaid usage | Prepaid refunds nothing; postpaid bills the part of the period already run, and usage up to the cancellation. | `tests/Scenarios/CancellationScenarioTest.php` |
| Minimum term and notice | With or without a minimum term, with notice | The offered dates start after the term and the notice; `now` is always allowed. | `tests/Scenarios/CancellationScenarioTest.php` |
| Pause and resume | Prepaid | Nothing is billed while paused; resuming bills a fresh period. | `tests/Scenarios/CancellationScenarioTest.php` |
| Usage | Flat, usage-rated, flat plus usage | Usage is billed in arrears for each closed cycle, after the allowance, per unit or per block, capped. | `tests/Scenarios/UsageScenarioTest.php` |
| Late usage | Cap, allowance, canceled item | A reading for a window already billed is rated with the whole window and the difference is billed as a late charge. | `tests/Scenarios/UsageScenarioTest.php` |
| Usage readings | Sum, max or last, repeated keys | A reading is kept once per key and combined by the dimension's aggregation. | `tests/Scenarios/UsageScenarioTest.php` |

## Plan changes

| Flow | Billing method | What happens to the money | Test |
|------|----------------|---------------------------|------|
| Upgrade | Prepaid monthly or yearly, Prorate | One prorated line for the price difference over the rest of the period. | `tests/Scenarios/UpgradeScenarioTest.php` |
| Upgrade | Prepaid, Defer | Nothing now; the renewal bills the new plan. A pending change can be withdrawn. | `tests/Scenarios/UpgradeScenarioTest.php` |
| Upgrade | Prepaid, Discard | Nothing now; the item moves at once and the renewal bills the new plan. | `tests/Scenarios/UpgradeScenarioTest.php` |
| Upgrade or downgrade | Postpaid flat | The old price is billed at the change for the part already run, the new price for the rest at the period end. | `tests/Scenarios/UpgradeScenarioTest.php` |
| Upgrade | Postpaid hourly, every policy | The price swaps at once; usage before the change bills at the old rate. | `tests/Scenarios/UpgradeScenarioTest.php` |
| Downgrade | Prepaid, Defer or Discard | Nothing comes back; the renewal bills the cheaper plan. | `tests/Scenarios/DowngradeScenarioTest.php` |
| Downgrade | Prepaid, Credit | The unused difference is a credit line on the next invoice. | `tests/Scenarios/DowngradeScenarioTest.php` |
| Downgrade | Prepaid, Refund | A credit note for the unused difference, or a pending credit when nothing is invoiced yet. | `tests/Scenarios/DowngradeScenarioTest.php` |
| Downgrade | Postpaid hourly, every policy | The price swaps at once; no credit notes. | `tests/Scenarios/DowngradeScenarioTest.php` |
| Term switch | Prepaid, monthly to yearly or yearly to monthly | The running period closes, its unused value is credited or forfeited, and a whole period on the new term is billed. | `tests/Scenarios/TermSwitchScenarioTest.php` |
| Term switch | Postpaid, monthly to yearly | The part already run is billed now; the new term is billed at its end. | `tests/Scenarios/TermSwitchScenarioTest.php` |
| Billing-date rebase | Prepaid, extend or shorten, prorated or not | The span is charged or credited at the full rate, or free; the renewal bills a full period from the new end. | `tests/Scenarios/RebaseScenarioTest.php` |
| Billing-date rebase | Postpaid | Only the dates move; the new end bills the period as it ran. | `tests/Scenarios/RebaseScenarioTest.php` |
| Price override | Prepaid | The item bills the custom amount from its next accrual, or the current one when repriced; a plan or term change drops it. | `tests/Scenarios/PriceOverrideScenarioTest.php` |

## Addons, options and discounts

| Flow | Billing method | What happens to the money | Test |
|------|----------------|---------------------------|------|
| Addons | Prepaid monthly or yearly, Credit or Discard | An increase is charged now, prorated; a decrease is credited to the next invoice or forfeited; the renewal bills base plus addons. | `tests/Scenarios/AddonOptionScenarioTest.php` |
| Relative addon | Prepaid monthly or yearly | Priced as a share of the base, prorated when booked. | `tests/Scenarios/AddonOptionScenarioTest.php` |
| Quantity option | Monthly, yearly scaled, yearly term price | Same rule as addons; options scale to the item's term. | `tests/Scenarios/AddonOptionScenarioTest.php` |
| Addon on a postpaid item | Postpaid | Billed once with the period at its end. | `tests/Scenarios/AddonOptionScenarioTest.php` |
| Discount | Percent or fixed, monthly or yearly, prepaid or postpaid | Comes off base, options and addons on each billed period until its terms run out. | `tests/Scenarios/DiscountScenarioTest.php` |
| Discount at checkout | Prepaid, 100% Setup plus a percent | The setup fee is waived and the first period discounted. | `tests/Scenarios/DiscountScenarioTest.php` |
| Cancel a discount | Prepaid, German VAT | Later invoices bill the full price; earlier invoices are untouched. | `tests/Scenarios/DiscountScenarioTest.php` |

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

## Known gaps

These stories are written and marked `todo` until meteric covers them.

| Gap | Test |
|-----|------|
| A prepaid trial never bills the period from the trial end to the first renewal, and the subscription stays trialing. | `tests/Scenarios/RenewalScenarioTest.php`, `tests/Scenarios/CheckoutScenarioTest.php` |
| `payOrder()` invoices every pending charge of the account, so a charge unrelated to the order lands on its invoice. | `tests/Scenarios/CheckoutScenarioTest.php` |
| Usage run before a plan change is titled with the new plan's name. | `tests/Scenarios/UpgradeScenarioTest.php` |

## Keeping this page current

`tests/Scenarios/ScenarioDocsTest.php` fails when a test file named on this page
does not exist, or when a file in `tests/Scenarios/` is not named here. A new
scenario file gets a row in the same commit.
