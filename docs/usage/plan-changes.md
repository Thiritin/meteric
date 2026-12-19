# Plan changes

`Meteric::changePlan()` switches a subscription item to a new price. The
direction is detected from the money: a higher full-period amount is an upgrade,
a lower one is a downgrade. Each direction takes its own policy.

```php
use Meteric\Facades\Meteric;

$item = Meteric::changePlan($item, $newPrice);
```

The full signature:

```php
changePlan(
    SubscriptionItem $item,
    Price $newPrice,
    ?DowngradePolicy $downgrade = null,
    ?UpgradePolicy $upgrade = null,
    ?CarbonImmutable $at = null,
): SubscriptionItem
```

Pass the policy for the direction the change goes. An upgrade reads `$upgrade`, a
downgrade reads `$downgrade`. The other argument is ignored.

An immediate change must stay on the item's cycle. A price on another recurrence
is taken only under `Defer`, prepaid or postpaid: the change is queued and the
renewal opens the next period on the new price's term, so no money moves inside
the running period. Under any other policy it throws `InvalidArgumentException`
naming `switchTerm()`, which is the cycle change that applies now (see
[Term changes](#term-changes)). A renewal that is due at `$at` runs first, so the
change is prorated from `$at` inside the period it happens in. Every change that
takes effect immediately drops a deferred change still queued on the item.
During a trial a change charges nothing and refunds nothing; the first paid
period bills the plan the item is on when the trial ends.

## Upgrades

`UpgradePolicy` (`Meteric\Enums\UpgradePolicy`) controls when the swap happens
and how it is billed.

| Case | Effect |
|------|--------|
| `Prorate` (default) | Charge the difference between the new and the old plan, prorated over the rest of the cycle, as one line per period already paid. The item moves to the new price right away. |
| `Defer` | Swap at the next renewal. Keep the current plan until then. No money moves mid-cycle. |
| `Discard` | Swap now and charge nothing for the rest of the cycle. The customer keeps what they paid for the old plan and runs on the better one until the next renewal, which bills the new plan in full. |

The default prorated upgrade settles the difference for the rest of the period
as one `Prorated` line, rounded once. An item renewed ahead gets one line for
each [period already paid](#periods-paid-ahead). It writes no credit line for the unused old
plan, so the invoice carries no negative line for money that is not paid back.
The discounts that already reduced the running period apply to the line as they
did at renewal, and none spends a term:

```php
// €10 → €20 plan, halfway through the month:
// one line of ~€5, the €10 difference for half the cycle.
$item = Meteric::changePlan($item, $biggerPrice);
```

`Defer` swaps at the next renewal, keeping the current plan until then:

```php
use Meteric\Enums\UpgradePolicy;

Meteric::changePlan($item, $biggerPrice, upgrade: UpgradePolicy::Defer);
```

`Discard` is the free upgrade: the swap happens now and nothing is charged for
the rest of the cycle.

```php
Meteric::changePlan($item, $biggerPrice, upgrade: UpgradePolicy::Discard);
```

It is the mirror of `DowngradePolicy::Discard` and the same call underneath, so
the direction only decides who the remainder favours: downwards the customer
forfeits the unused value of the plan they leave, upwards they get the better
plan for what they already paid. Neither writes a proration line, so a free
upgrade produces no zero-amount rows on the next invoice. The renewal after it
bills the new plan in full.

### Periods paid ahead

An item can be renewed several periods ahead. `current_period` is then the last
period paid, and a change made today runs through all of them. Upgrades, booked
addons, dearer options and higher quantities charge the rest of the running period
and every later paid period in full, one charge each:

```php
// €10 → €20 plan on June 16, with July and August already paid:
// €5 for June, €10 for July, €10 for August.
$item = Meteric::changePlan($item, $biggerPrice);
```

Each charge has its own period in `covers` and takes the discounts that reduced
that period. Read the amounts before the change with `previewChange()`, where
`$full` is the difference for one whole period:

```php
$windows = Meteric::previewChange($item, $full);
$windows[0]->covers; // the running period
$windows[0]->amount; // Money, before discounts
```

A paid period that ran on another term, such as a running month before a renewed
year, costs its remaining time as a share of one period of the current price.

A refund under `DowngradePolicy::Refund` returns the unused value of
`current_period` alone.

## Downgrades

`DowngradePolicy` (`Meteric\Enums\DowngradePolicy`) controls when the cheaper
plan takes effect and what happens to the unused value of the higher plan.

| Case | Effect |
|------|--------|
| `Defer` (default for contracts) | Keep the current tier until the paid period ends, then renew lower. The change is stored as a pending change and applied at renewal. |
| `Discard` | Swap to the lower plan immediately. The unused value of the higher plan is forfeited. |
| `Refund` | Swap immediately and return the net of the rest of the cycle (the unused old value less the new plan's prorated remainder) as line-level credit notes against the invoices that billed the current period. A `CreditNoteIssued` listener in your app decides what the note becomes. |

```php
use Meteric\Enums\DowngradePolicy;

// Keep the current tier until the paid period ends, then renew lower.
Meteric::changePlan($item, $smallerPrice, DowngradePolicy::Defer);

// Switch immediately, issue a credit note for the unused value.
Meteric::changePlan($item, $smallerPrice, DowngradePolicy::Refund);
```

`Refund` is the mirror of a prorated upgrade: the customer is on the cheaper plan
for the rest of the cycle and pays for it. Downgrade a €30 plan to €10 halfway
through the month and the figure is €15 unused less €5 owed, €10 net, rounded
once. Equal prices write nothing. The next renewal bills the new plan in full.

The net is priced before discounts, so the note is reduced in the share the
period's invoiced lines were discounted, and it is capped at what those lines and
their invoice still hold after earlier notes. A note therefore never returns more
than was collected for the period. With nothing invoiced for the period, or
nothing left on it, no note is issued and the swap still happens.

Value going back to a customer is only ever a credit note against the invoice
that billed it. Whether the note becomes a card refund, an account balance or
something else is your app's decision, driven by events and hooks; this package
issues the documents and fires the events, and it neither moves money nor keeps
a credit balance.

When you do not pass a downgrade policy, Meteric uses the product's policy
(`config['downgrade']`), which itself defaults to `Defer`. The deferred change is
applied during [renewal](/usage/subscriptions#renew), which moves the item onto
the new price and its product, so the renewal line carries the new plan's name.
You can see it pending on the item:

```php
$item->hasPendingChange(); // true while a deferred change is queued
$item->pending_change;     // ['price_id' => ..., 'apply_at' => ...]
```

`Meteric::cancelPendingChange($item)` drops it, and the renewal bills the price the
item is on. Nothing was charged when the change was queued, so nothing is reversed.

A deferred change can also start the new price's minimum term at the renewal it
lands at: pass `recommit: true`. See
[minimum term](/usage/subscriptions#minimum-term) for the guard it passes and the
refusal on a change that applies now.

## Term changes

`changePlan()` prorates inside the period it is in and leaves the term alone, so
it refuses a price on another cycle. `Meteric::switchTerm()` is the cycle change. It settles the running period and
opens a new one from the switch instant on the new price's term:

```php
use Meteric\Facades\Meteric;

$item = Meteric::switchTerm($item, $yearlyPrice);
```

A renewal that is due at the switch instant runs first, with the usage of the
period it closes, as `meteric:run` would have. Then three things happen, in this
order:

1. **The closing window's usage is rolled up.** Metered usage recorded between
   the period start and the switch is rated and billed with the period it
   belongs to, rather than carried into the new one where it would bill against
   a window it did not happen in.
2. **The unused value of the running period is settled** under the downgrade
   policy. The value is the rest of the running period at today's rates, the
   period with its options and addons before discounts. `Refund` returns it as
   `Unused <plan>` credit notes in the same way as a
   [refund downgrade](#downgrades), discount share and cap included, and
   `Discard` forfeits it. An in-arrears period is billed now for the part that
   ran, with its options, addons and discounts over the same share, so it leaves
   nothing unused. A fixed discount takes only the share of the period that ran,
   since the period ends early.
3. **The new period is accrued whole** on the new term, `[at, at + term)`, with
   its options and addons at their prices for the term (see below), and discounts. A prepaid period is
   billed now; an in-arrears one is billed at its end by the renewal.

A switch at the very start of a period has nothing to close: `closing` is null and
an in-arrears item bills nothing now.

A discount spends one term on every period it reduces, whatever the length, so a
switch from monthly to yearly turns the next term into a year. To end the item's
discounts at the switch instead, pass `DiscountsOnSwitch::End`: the closing window
keeps its share (an in-arrears part that ran is billed with it, and a `Refund`
returns the unused rest net of it), every discount on the item is canceled, and
the new term is billed without them. `Keep` is the default. The same option on
`previewTermSwitch()` shows the new term without them, and on a deferred
`changePlan()` onto another cycle it cancels the discounts when the change lands.

```php
Meteric::switchTerm($item, $yearlyPrice, discounts: DiscountsOnSwitch::End);
Meteric::previewTermSwitch($item, $yearlyPrice, discounts: DiscountsOnSwitch::End);
Meteric::changePlan($item, $yearlyPrice, upgrade: UpgradePolicy::Defer, discounts: DiscountsOnSwitch::End);
```

Left out, the policy is `meteric.proration.downgrade` (`discard` unless
configured). `Defer` throws `InvalidArgumentException`, since a term switch that
waits is a renewal rather than a switch. To change the term at the renewal, call
`changePlan()` with `Defer`: the queued price lands at the boundary and the next
period runs on its term. A cancellation at the period end leaves it unapplied, and
`cancelPendingChange()` or any immediate change drops it.

### Addons and options on a new term

When the base price moves to another term, by `switchTerm()` or by a deferred
`changePlan()` landing, the item's addons and options move with it and bill as
an order of the new term would: a catalog addon on its `ProductAddon` price for
the term, a catalog option on its value's `priceFor()` the new price, so its term
price or else its base price scaled. A relative addon follows the base, and an
addon or option booked off the catalog keeps its price, scaled to the term. A
change on the same term leaves them as they are.

An extra that moves drops its override, as the base does. To bill the moved
extras at bespoke amounts, pass `extraPrice`, a closure that takes the catalog
price an extra moves onto and returns the price it bills at, usually an unsaved
`$price->override(...)`. `switchTerm()`, `previewTermSwitch()`,
`withExtrasOnTerm()` and `changePlan()` accept it. A deferred change saves the
overrides when it is made and puts them on the extras when it lands, as long as
each still overrides the catalog price the extra lands on.

```php
$extraPrice = fn (Price $price) => $price->override(intdiv($price->amount_minor, 2));

Meteric::switchTerm($item, $yearlyPrice, extraPrice: $extraPrice);
Meteric::changePlan($item, $yearlyPrice, upgrade: UpgradePolicy::Defer, extraPrice: $extraPrice);
```

When one of them has no price on the new term, `switchTerm()`,
`previewTermSwitch()` and a deferred `changePlan()` throw
`Meteric\Exceptions\TermNotPriced`, whose `unpriced()` lists their names, and
nothing is written. `Meteric::unpricedOnTerm($item, $newPrice)` returns the same
names without changing anything, to leave such a term out of a choice. If the price is gone by the time a deferred change lands,
the change does not land: the item renews on its current price, keeps its
`pending_change`, and the renewal dispatches `Meteric\Events\PlanChangeHeld`
with the item and the exception. The next renewal tries again.

```php
try {
    Meteric::changePlan($item, $yearlyPrice, upgrade: UpgradePolicy::Defer);
} catch (TermNotPriced $e) {
    $e->unpriced(); // ['Daily Backups']
}
```

To quote a period on a term the item has not moved to, read it inside
`Meteric::withExtrasOnTerm()`. The addons and options carry the prices the
change would give them while the closure runs, and are put back afterwards:

```php
$net = Meteric::withExtrasOnTerm($item, $yearlyPrice, fn () => $accruer->gross($item, $yearlyPrice));
```

The closing window bills and credits addons and options at the prices they
had, through the same settlement and unused value as the base.

```php
Meteric::switchTerm($item, $yearlyPrice, downgrade: DowngradePolicy::Refund);
```

The new period is a pending charge, so nothing is invoiced until you invoice it:

```php
Meteric::switchTerm($item, $yearlyPrice);
Meteric::invoicePending($item->subscription->account);
```

The window already billed keeps its guard, shortened to end at the switch, so
the period opening inside it still bills. A deferred plan change waiting on the
item is dropped: the switch happens now and supersedes it. A
[price override](/usage/products-and-prices#price-overrides-one-item-a-bespoke-amount)
is dropped too, so the new period bills the new price, unless the price passed is an
override itself.

Preview it before a person confirms:

```php
$preview = Meteric::previewTermSwitch($item, $yearlyPrice);

$preview->closing;             // ?Period the running period is cut to, null at its start
$preview->opening;             // Period that opens on the new term
$preview->settlement;          // Money, the part of an in-arrears period that ran, and any due renewal
$preview->usage;               // Money, the rated usage up to the switch
$preview->usageLines;          // one entry per dimension: dimension, used, unit, amount_minor
$preview->unused;              // Money, what Refund would return for the remainder
$preview->now();               // settlement + usage, plus recurring when prepaid
$preview->nowTax;              // Money, tax on what is billed now, per line
$preview->nowGross();          // now() + nowTax
$preview->billing;             // BillingMode the new period bills in
$preview->recurring;           // Money, the new period billed whole
$preview->recurringTax;        // Money, tax on it, per line
$preview->recurringGross();    // recurring + recurringTax
$preview->recurringBilledAt(); // opening start when prepaid, opening end in arrears
$preview->total();             // now() - unused
$preview->toArray();
```

`previewTermSwitch()` writes nothing, spends no discount term, and runs the same
guards. Both throw `Meteric\Exceptions\TermNotSwitchable` when the item is not
active, has no period, is not moving between recurring prices, when the instant
is before the running period, or when a window inside the period that would
open has already been billed. An instant past the period's end previews the
renewal that is due as part of the settlement.

`unused` is what a `Refund` switch would credit, whatever policy the switch then
takes, and it is zero for an in-arrears item or when nothing of the period was
invoiced, or when the renewal that is due has not been invoiced yet. The
settlement, the usage, the unused amount and the new period come from the same
calculations the switch and the renewal then write, line by line, and the tax is
resolved per line as the invoice resolves it, so a preview shown to a customer
and the documents they get cannot disagree. The scenarios in
`tests/Scenarios/TermSwitchScenarioTest.php` assert both side by side.

## Charges and credit notes

Every proration charge is a `pending` charge on the account and appears on the
next invoice. A change never writes a negative pending line for unused value.
`Refund` is the only policy that returns value: it issues credit notes against
the invoices that billed the current period and fires `CreditNoteIssued`. See
[Credit notes and refunds](/usage/invoicing#credit-notes-and-refunds).

Every charge a plan change writes carries `reason: Change` (`Meteric\Enums\ChargeReason`),
stored on the row rather than only used to word the line. A host that exempts
unpaid prepaid periods from collection (there is no claim to payment for a
period not yet bought) can read this to tell that case apart from a charge for
a change already delivered into the running period, which is owed whether or
not the next period ever gets bought.

## What is still unused

`unusedCharges()` answers what an item has already been invoiced for time after
an instant, so a host can return it as credit notes of its own. Issue them
before the change runs under `Discard`, which gives up whatever is left:

```php
foreach (Meteric::unusedCharges($item, now()) as $unused) {
    $unused->invoiceId;      // the invoice that billed it
    $unused->invoiceLineId;  // the line to credit
    $unused->originType;     // subscription_item, item_option or addon
    $unused->unusedMinor;    // net, after anything already credited on that line
}
```

It reads only. Each entry is one invoiced charge of the item (the period, an
option, an addon) whose window runs past the instant, with the part after it:

- A period, option or addon charge is prorated over its own window, through the
  configured `Prorator`, so the figure matches every other proration.
- A proration charge carries the whole period as its window but bills only from
  the change that raised it, so its window starts there: at the instant an
  addon, option or quantity change records in the charge's `metadata.from`, or,
  for a proration line written before that was recorded, at its creation. An
  upgrade billed on a second invoice is listed against that invoice.
- What non-void credit notes already returned on the line is subtracted, so the
  same time is never listed twice.
- What a change under `Discard` gave up (a smaller plan, a removed or reduced
  option, addon or quantity) is subtracted. The change records it in the
  charge's `metadata.discarded`, so no later credit returns it.
- A charge with no line on a live invoice is not listed: nothing was billed yet.
- Metered usage pays for what already happened and is never listed. Discounts
  are not listed either; how a discount share comes back is the host's rule.

### What a Discard change gives up

`forfeits()` answers that before the change runs. It covers every period already
invoiced, so an item renewed ahead counts the paid periods after the running one
too:

```php
Meteric::forfeits($item, 'subscription_item', $item->id, $newPrice->amountFor($item->quantity));
Meteric::forfeits($item, 'addon', $addon->id);          // removed
Meteric::forfeits($item, 'item_option', $option->id, $newPrice->amountForTerm($qty, $item->price));
```

The fourth argument is the new amount of one full period, net; leave it out for
a removal. An addon in a group answers for the whole group.

## Hourly and metered plans

Usage-based plans bill in arrears at the real rate. There is no prepaid value to
prorate or forfeit, so `changePlan()` ignores the policies for any in-arrears
item, `Defer` included: the price swaps at once and the change is rate-forward.
A fixed in-arrears price bills the share of the period it ran at the change,
and the new price bills the rest when the period ends. A period billed in parts
this way is discounted once across its parts: a fixed discount takes only what
it has not yet taken in that period, and a one-term discount covers the whole
period.
Usage recorded before the change stays on the old plan's dimension and bills at
the old rate when the window rolls up; usage after bills at the new one. See
[Usage billing](/usage/usage-billing).

See also: [Build a web hosting company's billing](/recipes/web-hosting-company)
walks an upgrade and a downgrade through to invoicing.
