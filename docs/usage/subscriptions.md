# Subscriptions

A subscription is created with the fluent builder returned by
`Meteric::subscribe()`. The builder persists the subscription and its items and
accrues the first cycle as pending charges.

## Subscribe

```php
use Meteric\Facades\Meteric;

$subscription = Meteric::subscribe($user)
    ->add($price)
    ->create();
```

`subscribe($user)` calls `for($user)` on the builder. When you call `create()`
without an explicit account, it resolves the billing account with
`firstOrCreate` keyed on the customer's morph type and id.

Manage the account yourself when you need a specific currency or a parent
account:

```php
use Meteric\Models\BillingAccount;

$account = BillingAccount::create([
    'owner_type' => $user->getMorphClass(),
    'owner_id' => $user->getKey(),
    'currency' => 'CHF',
]);

$subscription = Meteric::subscribe()
    ->account($account)
    ->add($price, qty: 1)
    ->create();
```

`account()` sets the currency from the account. Add several items before
`create()`; each becomes a `SubscriptionItem`.

## Attaching the provisioned resource

A subscription item can morph to the thing it pays for, the actual VPS, domain,
or gameserver record. Pass it as the third argument to `add()`:

```php
$subscription = Meteric::subscribe($user)
    ->add($price, qty: 1, resource: $vps)
    ->create();
```

The item stores `resource_type` and `resource_id`, so you can walk from a
billed line back to the provisioned resource and the other way.

## Trials

```php
$subscription = Meteric::subscribe($user)
    ->add($price)
    ->trialDays(14)
    ->create();
```

A trial sets the subscription state to `trialing` and `trial_end` to the start
instant plus the trial days. During a trial the first cycle is not billed. The builder
reserves the period but defers the charge. The subscription is due for renewal at
`trial_end`: the first paid period is then planned and billed as a signup would
plan it, anchor and first-period policy included, and the state becomes `active`.
A plan, term or item change during the trial charges nothing and refunds nothing,
so the first paid period bills the item as it stands when the trial ends.
`isOnTrial()` on the subscription tells you where you stand.

## A period paid elsewhere

A subscription moved over from another billing system starts part way through a
period the customer has already paid there.

```php
$subscription = Meteric::subscribe($user)
    ->at($paidFrom)
    ->paidThrough($paidUntil)
    ->add($price)
    ->create();
```

`paidThrough()` opens every recurring item on `[at, end)` and reserves that window
as free, so it raises no charge and is never billed later. The first renewal is due
at the end and bills a full period of the item's price from there, so a later
`overridePrice()` on the item is what that renewal charges. The window does not
have to be one cycle long. One-off items are charged as usual. It refuses an end
at or before the start and a subscription with a trial, with
`InvalidArgumentException`.

## Anchoring and the first period

Hosting billing rarely starts a customer's cycle on their signup minute. You
anchor the cycle to a calendar boundary and decide how to handle the stub
between signup and that boundary.

```php
use Meteric\Enums\{AnchorMode, FirstPeriodPolicy};

$subscription = Meteric::subscribe($user)
    ->add($price)
    ->anchor(AnchorMode::FixedDay, 1)                 // bill on the 1st
    ->firstPeriod(FirstPeriodPolicy::ProratePlusFull) // stub plus first full month
    ->create();
```

### Anchor modes

| `AnchorMode` | Cycle aligns to |
|--------------|-----------------|
| `Signup` | The anniversary of signup (default). |
| `FixedDay` | A calendar day of month, pass the day to `anchor()`. |
| `FixedDow` | A day of week. |

### First-period policies

| `FirstPeriodPolicy` | What is charged upfront |
|---------------------|---------------------|
| `ProrateOnly` | The stub from signup to the anchor (default). |
| `ProratePlusFull` | The stub plus the first full period. |
| `FullPeriod` | One full period upfront, no stub proration. |
| `FreeUntilAnchor` | Nothing upfront; the stub is free and billing starts at the anchor. |

Anchoring on the 1st with `ProratePlusFull`, a customer who signs up on the 25th
of a €10/month plan is charged a 6-day stub (€2.00) plus the first full month
(€10.00), then €10/month from the 1st.

## Deterministic timing

Every builder method that touches the clock accepts an explicit instant through
`->at()`. This makes tests and replays deterministic.

```php
use Carbon\CarbonImmutable;

$subscription = Meteric::subscribe($user)
    ->add($price)
    ->at(CarbonImmutable::parse('2026-01-25 10:00:00'))
    ->create();
```

## Renew

`Meteric::renew()` accrues the next cycle for every active item, rolling forward
through any periods that elapsed since the last run. It is idempotent: the
billing-period guard prevents billing a window twice, so it is safe to run on a
schedule and safe to re-run.

```php
use Carbon\CarbonImmutable;

$charges = Meteric::renew($subscription, CarbonImmutable::now());
```

A monthly or yearly cycle opened on the 29th, 30th or 31st ends on the last day
of a shorter month and returns to its own day after it: 31 January, 28 February,
31 March. `RecurrenceRule::after($period)` gives the following period; a cycle of
several months that passes a 30 day month first keeps the 30th.

It returns the charges it created (empty when nothing was due). Passing a later
instant renews early: `renew($subscription, $periodEnd)` a week before the
boundary accrues the next cycle now, and the tick at the boundary finds nothing
due. An item on a free
price raises no base charge for its period, as an order does not, so a free
subscription never produces a zero invoice; its configurable options and addons
still bill. A
[deferred plan change](/usage/plan-changes#what-is-still-unused) attached to an item is applied at the
period boundary during renewal. Use the `dueForRenewal` scope to find work:

```php
use Meteric\Models\Subscription;

Subscription::dueForRenewal(CarbonImmutable::now())->get();
```

### Renewing after the period ran out

By default a renewal after the boundary catches up: it bills the period that
followed the old one, and every later one that elapsed, so the periods stay end to
end. Where a period is bought rather than owed, a customer who renews ten days late
would pay for a month and get twenty days. `LateRenewal::Restart` opens one fresh
period from `$at` instead and never bills the gap:

```php
use Meteric\Enums\LateRenewal;

Meteric::renew($subscription, CarbonImmutable::now(), LateRenewal::Restart);
```

Only an item whose period ended before `$at` restarts; one renewed on time or early
follows on from its period end as before. The period that ran is settled first (an
in-arrears item bills it), a deferred change lands on the fresh period, and a
discount with terms left spends one on it. Usage recorded in the gap falls in no
period and is never billed; roll up the period that ran before renewing, as
`meteric:run` does. A cancellation inside the gap leaves nothing to renew. Once
renewed, the period runs past any later `$at`, so a retry, a later restart or the
tick finds nothing due.

### Keeping the tick off a subscription

`meteric:run` renews every due subscription. A site that renews some itself, such as
periods bought only when the customer pays, binds `Meteric\Contracts\RenewalGate`
in its own provider. The tick skips a subscription the gate refuses, usage rollup
included, and leaves it for the host's own `renew()` call:

```php
use Meteric\Contracts\RenewalGate;
use Meteric\Models\Subscription;

$this->app->bind(RenewalGate::class, fn () => new class implements RenewalGate {
    public function renewsOnTick(Subscription $subscription): bool
    {
        return ! ($subscription->metadata['renews_on_payment'] ?? false);
    }
});
```

Nothing bound renews every due subscription.

## Rebase a period

Staff sometimes move a service's paid-until date by hand: a goodwill extension,
a migration that shifts the anniversary, a term corrected after the fact.
`rebasePeriod()` sets an item's current period to `[start, newEnd)`, keeping
the start, and moves the subscription's period along with it (the earliest
active item's period, the same rule renewals use).

```php
use Carbon\CarbonImmutable;

$item = Meteric::rebasePeriod($item, CarbonImmutable::parse('2026-09-15'));
```

Without `$prorate` the dates move and no money does. A postpaid item ignores
`$prorate`: the moved period is billed for what it ran when it ends. With `$prorate` the span
between the old end and the new one is charged at the item's full period rate
as one pending line of kind `Prorated` when extended, for the part of the span
the item's charges do not already cover, so a shortening and an extension in one
period never bill the same span twice. The line is discounted by the discounts
that already reduced the period, and none spends a term. A shortening follows
`$downgrade`: `Refund` returns the span by credit note as far as it was invoiced,
in the same way as a [refund downgrade](/usage/plan-changes#downgrades), and
`Discard` forfeits it and writes nothing. Left out, `$downgrade` is
`meteric.proration.downgrade` (`discard` unless configured); `Defer` throws
`InvalidArgumentException`. The span is priced as whole cycles at the full amount plus the used
part of the cycle the remainder starts, prorated through the configured unit.

```php
$item = Meteric::rebasePeriod($item, $newEnd, prorate: true);
```

The next renewal runs from the new end and bills a full period. A shortened
period's billing guard is cut back to the new end with it, so the period that
opens there is not mistaken for one already billed.

Preview the figure before a person confirms it:

```php
$preview = Meteric::previewRebase($item, $newEnd);

$preview->period;   // Period the item would move to
$preview->kind;     // LineKind::Prorated for an extension, otherwise null
$preview->amount;   // Money, absolute: the extension's charge, or the value of the span a shortening gives up
$preview->toArray();
```

A shortening's `amount` is priced before discounts, so a `Refund` note for it can
come to less after the discount share and the cap. `previewRebase()` writes
nothing and runs the same guards. Both throw
`Meteric\Exceptions\PeriodNotRebasable` when the item is not active, has no
period, is not recurring, or `$newEnd` is not after the period start.

Signatures:

```php
rebasePeriod(SubscriptionItem $item, CarbonImmutable $newEnd, bool $prorate = false, ?CarbonImmutable $at = null, ?DowngradePolicy $downgrade = null): SubscriptionItem
previewRebase(SubscriptionItem $item, CarbonImmutable $newEnd, ?CarbonImmutable $at = null): RebasePreview
```

Moving an item to another term mid-period is a different operation:
`rebasePeriod()` moves an end and charges the span at the item's own rate,
while [`switchTerm()`](/usage/plan-changes#term-changes) settles the running
period and opens a new one on the new price's term. A postpaid item switched
mid-period is billed now for the part that ran, and the new term at its end.

## Bill a voided period from another date

A subscription can start without an invoice: the charges of its first period are
voided, and the period after it bills as usual. `billFrom()` decides later that
billing starts on a given date, which may lie before the period even started.

```php
// Started on 23 December, its first period voided. Billed from 1 December:
$item = Meteric::billFrom($item, CarbonImmutable::parse('2026-12-01'));

Meteric::runBilling($account); // one invoice, 1 December to 1 January
```

The item runs an unbilled period that ends on the date, so it is due and the next
renewal bills one full period from there. More than one term back, the renewal
catches up and bills every period since. Nothing before the date is billed, for
an in-arrears item either. `Meteric::previewBillFrom()` returns the period that
will be billed and writes nothing.

Both throw `Meteric\Exceptions\PeriodNotRebasable` when the item is not active or
not recurring, and when a charge covering the date or a later one still stands,
pending or invoiced. An item billed at the start of its period that has no charge
there at all is refused too, since an imported item was billed elsewhere.

## Cancel

```php
use Carbon\CarbonImmutable;

// At period end (default): set cancel_at, keep billing until then.
Meteric::cancel($subscription);

// Immediately: cancel items right away, no refund.
Meteric::cancel($subscription, 'now');

// At a specific future term boundary.
Meteric::cancel($subscription, CarbonImmutable::parse('2026-12-01'));
```

Cancellation does not refund (see [the consumer cancel step](#the-consumer-cancel-step) for the marker a host refunds against). A [postpaid](/usage/products-and-prices#billing-mode)
item is billed for the part of the period it ran up to the cancel, and under
`now` a fixed discount takes only its share of that part. A prepaid item
whose scheduled cancel falls inside its next period is billed for that period only
up to the cancel date, as one `Prorated` line, and the cancellation then ends it.

`now` cancels the items and the subscription immediately (state `Canceled`,
fires `SubscriptionCanceled`). Usage recorded in the running period up to that
instant is rolled up first, so it is billed rather than lost. A canceled
subscription is never due again, so call `invoicePending()` for the account to
issue that last usage charge.

`period_end` and a boundary date schedule the cancel: they set `cancel_at` and
leave the subscription billable until that boundary. Renewal stops accruing on or
after `cancel_at`. The `meteric:run` tick enacts the cancel once the boundary
passes (state `Canceled`, fires `SubscriptionCanceled`).

### Reactivate

A scheduled cancellation that has not reached its boundary is withdrawn by
clearing `cancel_at`. Once it has taken effect, whether `now` or enacted by the
tick, `reactivate()` takes it back as if it had never been made:

```php
Meteric::reactivate($subscription);
```

The subscription returns to `Active` with `canceled_at`, `cancel_at` and the
cancellation metadata cleared, and fires `SubscriptionReactivated`. The items the
cancellation ended run on in the periods they had, so their anchor is kept. An
item removed before the cancellation stays removed. Any other state throws
`NotReactivatable`.

Billing continues where it stopped, without a second charge for time already
billed:

- A prepaid period billed before the cancellation stays paid for.
- Where that time was given back in full afterwards, by credit notes or a
  Discard change, the rest of the period from the cancellation is billed again
  as one `Prorated` line with its options and addons. A partial credit, such as
  an earlier downgrade difference, leaves the time paid for.
- A postpaid item bills the rest of its period at the boundary, as it would have.
- Periods that elapsed while the subscription was canceled are billed by the next
  `renew()`, which [catches up](#renewing-after-the-period-ran-out). A
  `RenewalGate` that keeps the tick off the subscription still applies.

Whether it is too late to reactivate, for example because the resource behind
the subscription was released, is the host's decision; meteric reactivates any
canceled subscription.

### Cancellation reason

Pass `meta` to attach data to the cancel, a reason or a survey answer. It is
stored on the subscription metadata under `cancellation` and survives the
scheduled enactment, so the reason is still there when `meteric:run` flips the
state.

```php
Meteric::cancel($subscription, 'period_end', meta: ['reason' => 'moving away']);

$subscription->metadata['cancellation']; // ['reason' => 'moving away']
```

### Notice window

A contract can require notice before it ends. The `cancel_notice_days` column on
a price sets it, and `config['cancel_notice_days']` on the product answers for
every price that states none, so a product sold monthly and yearly can ask a
different notice for each term. The notice window is the strictest value across
the subscription's active items, read from the price each was sold on.
Scheduling a cancel to a boundary inside that window throws
`InvalidArgumentException`:

```php
// Throws if today is within cancel_notice_days of the period end.
Meteric::cancel($subscription, 'period_end');
```

To offer a "cancel at end of period N" dropdown, ask for the next valid
boundaries:

```php
$boundaries = Meteric::cancellationOptions($subscription, count: 3);
// list<CarbonImmutable>: the next 3 term ends that still satisfy the notice window
```

The package enforces the notice rule; rendering the choices is your UI's job. A
price whose notice resolves to 0 can cancel to any boundary.

```php
$monthly->cancel_notice_days = 0;    // cancel to any boundary
$yearly->cancel_notice_days = 90;    // three months' notice on the yearly term
```

**A price row is where the notice a sale was made under lives.** The item points
at the row it was sold on, so superseding a price rather than editing it leaves
everyone already on the old row asking the notice they agreed to. Unlike the
minimum term below, the notice is not frozen onto the item: it is read from that
row at cancellation time, so editing a row in place does move it for the
subscribers on it.

### The consumer notice cap

Several consumer protection regimes put a ceiling on the notice a consumer can
be held to whatever the contract says. `consumer_notice_cap` is that ceiling:

```php
// config/meteric.php
'subscriptions' => [
    'consumer_notice_cap' => '1 month',   // null caps nothing, the default
],
```

It applies to a subscription whose billing account is marked
`BuyerType::Consumer`, and to no other:

```php
use Meteric\Enums\BuyerType;

$account->buyer_type = BuyerType::Consumer;   // or Business, or null
```

`buyer_type` is which body of contract law protects the buyer, not the VAT
question `tax_profile.b2b` answers. **Nothing derives it**: a sole trader acting
in trade is not a consumer and may hold no VAT id at all, and a private person
who typed a company name is still a consumer, so only the host knows. An account
carrying null - which is every account that existed before the column - is capped
by nothing, because guessing either way holds one kind of buyer to the other
kind's terms.

**The cap is a calendar interval, not a day count.** One month before the 1st of
March is 28 days and before the 1st of September it is 31, and a fixed count
would hold a consumer to more notice than their law allows in the short months.
Any relative expression `CarbonInterval::make()` understands works: `'1 month'`,
`'P1M'`, `'30 days'`. One it cannot parse throws rather than answering "no cap": the ceiling
exists because a buyer cannot lawfully be held to more, so a typo in it must stop the caller
rather than quietly withdraw the protection.

**It is applied where the boundaries are computed**, so `cancellationOptions()`
offers the dates the cap opens up and `cancel()` accepts exactly those. Reading
the notice back gives the capped figure too, measured against the boundary you
name:

```php
$manager = app(\Meteric\Subscriptions\SubscriptionManager::class);

$manager->noticeDays($sub);                         // against the current period's end
$manager->noticeDays($sub, $someLaterBoundary);     // against a boundary you name
```

Capping a level up, in the caller, is the thing to avoid: the engine would go on
offering the uncapped boundaries and then refuse the date the customer picked.

### The consumer cancel step

Some regimes also cap how long a consumer stays bound once the first term is
over. Germany's § 309 Nr. 9 BGB is one: after the initial term a consumer
contract may only run on indefinitely with at most one month's notice, so a
yearly price cannot hold a consumer to the next year end. `consumer_cancel_step`
adds boundaries inside a long period for consumers only:

```php
// config/meteric.php
'subscriptions' => [
    'consumer_cancel_step' => '1 month',   // null adds nothing, the default
],
```

The steps fall every month from the period start, so a yearly period starting on
the 15th offers the 15th of each month and then its own end. The notice cap still
applies to each step. **The first term stays binding**: no step is offered before
the later of the first period's end and the minimum term's end, so a consumer in
the first year of a yearly price sees only the year end, as before. A period
shorter than the step adds nothing, so monthly prices are unaffected. A value that
is not a count of days, weeks, months or years throws.

`consumer_cancel_step_exempt` lists product types the step never applies to, for
a fee the host pays on to a third party for the whole period, such as a domain
registration:

```php
'consumer_cancel_step_exempt' => ['domain'],
```

A subscription with an item of such a type keeps its period ends for every
buyer, and `cancelRefundsUnused()` answers false for it.

A consumer who cancels to a step has paid for the rest of the period. meteric
does not refund it; it marks the subscription with
`metadata['cancel_refunds_unused'] = true` when `cancel()` accepts a date on or
after the first term's end for a consumer, and clears the mark on any other
cancel. `Meteric::cancelRefundsUnused($sub, $date)` answers the same question
before cancelling, for a preview. The host reads the mark once the cancel takes effect and refunds what
[`unusedCharges()`](/usage/plan-changes#what-is-still-unused) returns at the cancel date, which counts
credit notes already issued and so is safe to run twice.

### Minimum term

A minimum term commits a subscription for a number of periods before it may be
cancelled at all. `config['minimum_term_periods']` on the product sets it, and
the `minimum_term_periods` column on a price overrides it, so a product sold
monthly and yearly can commit each term differently. Where neither states one,
the [catalog default](/usage/products-and-prices#catalog-defaults) answers. It is
counted in periods, not months: twelve periods of a quarterly price is three
years.

```php
$product->config = ['minimum_term_periods' => 12];   // twelve periods, whichever price is taken
$yearly->minimum_term_periods = 1;                    // except this one
```

**The term is frozen onto the item at signup.** `subscribe()` and
`materializeLine()` write `minimum_term_periods` and `committed_until` onto the
`SubscriptionItem` from the price it was sold on, and nothing reads the catalog
again afterwards. Editing the product therefore changes what the next sale
commits to and never what an existing contract does, and an item created before
the columns existed carries `null` and is committed to nothing.

```php
Meteric::committedUntil($subscription);   // ?CarbonImmutable, the latest across active items
```

```php
$item->periodsLeftInTerm();   // int, whole periods committed after the current one
```

`SubscriptionItem::periodsLeftInTerm()` walks the item price's recurrence one
period at a time from the end of `current_period`, the same ladder
`Price::minimumTermEnd()` builds, and counts each step whose end falls on or
before `committed_until`, compared by day. A twelve-period term in its first
period has 11 left and in its last has 0. It is 0 where `committed_until` is
null or not after the current period end, or where the price is not recurring.

`cancellationOptions()` offers no boundary before that moment, and the notice
window is then measured against the boundaries that are on offer, so notice
attaches to the end of the term rather than to its start. Both read the **day**
the term ends rather than the instant: signup happened at some time of day, and
a caller cancelling to a date means midnight on it. `cancel()` to a
boundary inside the term throws `Meteric\Exceptions\WithinMinimumTerm`, whose
`earliest()` is the date that would have been allowed.

```php
Meteric::cancel($subscription, 'period_end');
// WithinMinimumTerm: ... The earliest date allowed is 2027-06-01.
```

**`cancel($sub, 'now')` is not subject to the term.** An immediate cancellation
is the provider ending the contract rather than the customer leaving it, which
is how a host terminates for non-payment, and that has to stay possible inside a
term.

A plan change inside the term never restarts, extends or clears it:
`committed_until` is left exactly as it was by `changePlan()` and by
`switchTerm()`. A change to a **cheaper** plan is refused with
`WithinMinimumTerm`, because settling part of the commitment away is the
cancellation the term forbids; a dearer or an equal one stands.

**Only between prices on the same cycle.** `amountFor()` is one period's amount
and normalises nothing, so 200 a year is a bigger number than 20 a month
whatever the two cost to run for a year. A change to a different `interval` or
`interval_count` is a cycle switch rather than a cheaper plan and passes the
guard untouched, which is right in any case: the commitment is a date and no
cycle switch moves it.

The comparison is the recurring amount alone. A price's `setup_fee_minor` is not
in it, and does not need to be: no plan-change settlement raises a setup charge,
so a one-off never enters the transaction the guard is protecting.

**A recommitment starts a new term.** `changePlan(..., recommit: true)` makes a
deferred change replace the item's term with the new price's: when the change
lands at the renewal, `minimum_term_periods` becomes the new price's
`minimumTerm()` and `committed_until` its `minimumTermEnd()` counted from that
boundary. Until then the old price and the old commitment stand, and
`cancelPendingChange()` withdraws it like any deferred change. Use it where a
customer picks a contract by its length, so taking the longer contract's price
is a new agreement to its term.

```php
// On a 6 month term, move to the 12 month price at the next renewal.
Meteric::changePlan($item, $twelveMonths, DowngradePolicy::Defer, UpgradePolicy::Defer, recommit: true);
```

It needs a deferred change and throws `InvalidArgumentException` otherwise,
since a term counted from a renewal cannot start on a change that applies now.
On a postpaid item, whose plan changes are otherwise rate-forward, a
recommitment is queued for the renewal like any deferred change.
The cheaper-plan guard lets a recommitment through only when the new term, from
the next renewal, ends no earlier than `committed_until`; a shorter one is still
refused with `WithinMinimumTerm`. The default is `false`, which leaves the term
untouched as described above.
