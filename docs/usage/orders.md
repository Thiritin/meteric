# Orders

An order is a persisted, immutable cart: one row in `meteric_orders`
holding a frozen cart in a single `contents` jsonb column, plus the amounts
computed when it was opened. No `Subscription`, `Charge`, or `Invoice` exists
until the order is paid, and the frozen amounts are the source of truth, so a
later catalog price change never moves a pending order's figures.

One order can hold several items: a webhosting plan and a domain registration in
the same cart. Because each order is a row with a `state`, orders are queryable
for an admin view of pending, paid, and abandoned orders.

## When to use an order

`Meteric::quote()` prices a live cart read-only for a checkout page and persists
nothing. The live "edit as you shop" cart belongs to your app. An order is the
place-order moment: `create()` freezes that cart into a row you can pay later.

`Meteric::subscribe()->…->checkout()` subscribes and invoices in one call. It is
separate from orders. Reach for an order when you want a pending, payable cart
that holds its prices until the customer pays.

## Building an order

`createOrder()` returns a `OrderBuilder`. Each `add()` opens a cart line;
`addon()` and `option()` attach to the line most recently added. `create()`
freezes the cart and stores a pending `Order`.

```php
use Meteric\Facades\Meteric;

$order = Meteric::createOrder($customer)
    ->add($hosting, 1, label: 'site.example', group: 'Hosting')
    ->addon($backups, group: 'backups')
    ->option('ram', '1024', 'choice', $ramPrice, label: '1 GB RAM')
    ->add($domainRegister, 1, label: 'example.com', group: 'Domains')
    ->create();
```

This order has two lines. The hosting line carries a backups addon and a RAM
option; the domain line stands alone. An `option` freezes a raw `value` for
provisioning (`'1024'`) and a display `label` (`'1 GB RAM'`) side by side.

### Builder methods

- `account(BillingAccount $account)`: bill to an explicit account. Sets the currency from the account.
- `for(Model $customer)`: the billable customer. Resolves or creates the customer's billing account.
- `currency(string $currency)`: override the currency.
- `anchor(AnchorMode $mode, ?int $day = null)`: align the billing cycle (e.g. `FixedDay, 1`).
- `firstPeriod(FirstPeriodPolicy $policy)`: how the first partial period is billed.
- `trialDays(int $days)`: trial length. A trial defers the first period's charge and starts the subscription `Trialing`; setup fees are still due now. The first paid period bills when the trial ends, as a signup would bill it, and the subscription becomes `Active`.
- `at(CarbonImmutable $at)`: price as of a fixed instant (deterministic).
- `tax(TaxContext $context)`: price under an explicit tax context instead of the account's profile.
- `expiresIn(?int $minutes)`: override the pending TTL. Null leaves the configured default; `0` keeps the order open with no expiry, for an order held for approval.
- `idempotencyKey(string $key)`: store a caller key on the order row.
- `add(Price $price, float $qty = 1, ?Model $resource = null, ?string $label = null, ?string $group = null)`: open a cart line. `resource` links the line to a host model; `group` tags it for grouped display.
- `discount(DiscountSpec $spec)`: attach a discount to the current line. It is priced into the quote and frozen with the line, so the order total is already net of it; a line discount takes its share off the line's base, addons and options, never the setup fees.
- `overridePrice(int $amountMinor, ?string $unitRate = null, ?string $usagePercent = null)`: bill the current line at this amount per period instead of its price's. Relative addons compute against it, the setup fee stays the price's own, and the materialized item carries it as a [price override](products-and-prices.md#price-overrides-one-item-a-bespoke-amount), so it renews at that amount and resets on a plan change.
- `addon(Price $price, ?string $group = null, float $qty = 1)`: attach an addon to the current line. An unsaved override (`$price->override(250)`) books it at that amount.
- `bookAddon(ProductAddon $addon, float $qty = 1, ?int $overrideMinor = null)`: attach a catalog addon to the current line, priced on that line's term and billed at `$overrideMinor` per unit when given.
- `option(string $key, string $value, string $type, ?Price $price = null, float $qty = 1, ?float $min = null, ?float $max = null, ?string $label = null)`: attach a configurable option to the current line.
- `chooseOption(ProductOptionValue $value, float $qty = 1, ?int $overrideMinor = null)`: attach a catalog option value to the current line, billed at `$overrideMinor` per unit when given.
- `quote(): Quote`: price the cart as `create()` would and return the quote. Persists nothing.
- `create(): Order`: freeze the cart, store a pending order, fire `OrderCreated`.

`create()` and `quote()` throw if the cart is empty; `create()` also throws if
the priced total is negative.

### From the catalog

`bookAddon()` and `chooseOption()` build the cart from what the product
declares, so the order carries exactly what the catalog offered.

```php
$term = $vps->priceFor('EUR', PricePurpose::Recurring, Interval::Year);

$order = Meteric::createOrder($customer)
    ->add($term, 1, label: 'web1')
    ->bookAddon($backupsAddon)          // ProductAddon: price on the yearly term, group key, bounds
    ->chooseOption($ipv4Value, qty: 4)  // ProductOptionValue: key, type, price, bounds, label
    ->create();
```

`bookAddon()` throws `InvalidArgumentException` when the addon is not offered
with the line's product, has no price on the line's term, or the quantity is
outside `min_qty` / `max_qty`. `chooseOption()` checks the option's bounds the
same way. Both refuse a row withdrawn from sale (`active` false on the addon,
the value or its option) with `Meteric\Exceptions\CatalogRowInactive`. See [Addon catalog](/usage/addons-and-options#addon-catalog) and
[Catalog options](/usage/addons-and-options#catalog-options).

### Quoting the cart

`quote()` runs the same pricer as `create()` on the same cart and returns the
`Quote` without writing a row, so a checkout page renders exactly the figures
the order will freeze. Tax comes from `tax()`, else the customer's existing
billing account; a customer with no account yet is quoted untaxed and none is
created.

```php
$quote = Meteric::createOrder($customer)
    ->add($term)
    ->bookAddon($backupsAddon)
    ->quote();

$quote->dueNowTotal;     // Money, gross
$quote->setupTotal();    // Money, the one-time setup fees inside due now
$quote->recurringGross(); // Money, the regular period price with tax
$quote->toArray();       // the same shape create() stores in quote_snapshot
```

### Quoting variants of the cart

A page that prices every choice against one basket, such as each option value
or addon next to a plan, can ask for all of them in one call.
`quoteVariants()` takes a list of closures. Each closure receives a copy of the
builder and adds addons, options or discounts to the last item. The call
returns the cart's own quote and one quote per closure, under the same keys.

```php
[$base, $quotes] = Meteric::createOrder($customer)
    ->add($term)
    ->quoteVariants([
        'backups' => fn (OrderBuilder $b) => $b->bookAddon($backupsAddon),
        'ipv4x4' => fn (OrderBuilder $b) => $b->chooseOption($ipv4Value, qty: 4),
    ]);

$quotes['backups']->dueNowTotal->minus($base->dueNowTotal); // what booking backups adds
```

Each variant quote is identical to calling `quote()` on that cart, including
tax, proration, trials, billing in arrears, setup fees, price overrides and
discounts. The items before the last one and the last item's own price are
priced once and shared, so a variant costs only what it adds.

A closure that changes anything else throws a `LogicException`: another item,
the last item's price, quantity or override, the account, currency, anchor,
first period, trial, tax or quote time. To compare those, call `quote()` once
per cart.

### Quoting every term of a product list

A page that lists many products with a price per term, such as a plan picker,
reads the terms and their quotes in one statement instead of loading every
price row and quoting each term on its own.

```php
$sheet = Meteric::createOrder($customer)
    ->account($account)
    ->quoteTerms($products);

foreach ($sheet[$product->id] ?? [] as $term) {
    $term->price;                 // the Price, with its product set
    $term->quote()->dueNowTotal;  // the quote of a cart holding that term alone
}
```

The statement selects the rows `Product::terms()` would, in the same order,
and works out each row's period amount at quantity one, the tax on it and the
tax on its setup fee. A product with no term in the cart's currency has no key.
`quote()` on a term assembles the `Quote` when it is first read, and it is
identical to `createOrder()->add($term->price)->quote()` under the same
account, currency, tax context, anchor, first period, trial and quote time.

The statement prices a term billed in advance for one whole first period at a
flat or per-unit price. A prorated first period, a trial, a tier table, a usage
price and a price billed in arrears are priced by the same code as `quote()`
when the term's quote is read. The tax is worked out in SQL only where the
resolver implements `Meteric\Contracts\ProportionalTaxResolver`, see
[Tax](tax.md#other-drivers); any other resolver is asked per amount.

The cart must hold no item: `quoteTerms()` throws a `LogicException` otherwise.
`Meteric::termsOf($products, $currency)` reads the same terms without quotes.

### Setup fees

A `setup_fee_minor` on the base price, or on an option's price, is frozen with
the order (`setup_minor` on the line and on the option) and charged once as a
`setup` line when the order is paid. The quote lists it as its own line of kind
`setup` and totals it under `due_now.setup_minor`. Renewals bill the recurring
amounts only. An addon price's setup fee is frozen and charged once the same
way.

## The order row

```php
$order->number;         // string: 'ORD-2026-000123', the number a person reads
$order->total();        // Money: gross owed at checkout (subtotal + tax)
$order->total_minor;    // int: same figure in minor units
$order->state;          // OrderState
$order->contents;       // the frozen cart (array of line entries)
$order->isPending();
$order->isConverted();
```

`Order` maps to the `meteric_orders` table. State runs through
`OrderState`:

- `Pending`: open, payable.
- `Converted`: paid or confirmed, materialized into a subscription and invoice.
- `Expired`: passed its TTL before payment.
- `Canceled`: abandoned.

Only `Pending` is non-terminal. The other three are settled and immutable.

## The order number

Every order carries `number`, assigned when the row is created and unique for
the life of the installation. It is what a person quotes - on the phone, in a
mail, in a support thread - and the uuid primary key stays for anything machine
to machine.

The default shape is `ORD-2026-000123`: prefix, year, and a sequence that starts
at 1 each January. Both parts are configuration:

```php
'documents' => [
    'number_format' => '%s-%d-%06d',     // sprintf: prefix, year, sequence
    'prefixes' => [
        'invoice' => 'INV',
        'credit_note' => 'CN',
        'order' => 'ORD',
    ],
],
```

Numbers come from `Meteric\Support\DocumentNumbers`, the same counter that
numbers invoices and credit notes - one row per prefix and year in
`meteric_document_numbers`, incremented by an atomic upsert that takes a row
lock, so two callers at the same instant serialize instead of colliding. The
statement runs in the caller's transaction, so an order whose creation rolls
back does not consume its number.

What the series guarantees, and what it does not:

- **Unique and never reused.** A canceled or expired order keeps its number; the
  next order takes the next one. Nothing is renumbered, ever.
- **Ordered.** A higher sequence in a year was created later.
- **Not gapless.** An order number is a handle, not a bookkeeping document, so
  nothing here depends on there being no holes. In practice the only hole a
  series can take is a number whose transaction committed the counter and then
  failed afterwards.
- **One series per installation.** The number does not encode a brand, a
  tenant or a customer. An application that wants one series per tenant gives
  each tenant its own prefix through the configuration above.

The number is assigned by the model, not by the builder, so an order written by
a factory or a seeder carries one too and the column can stay `NOT NULL`. An
installation that mints its own numbers sets `number` before saving and the
model leaves it alone.

## Paying an order

`payOrder()` verifies the amount against the frozen total, then materializes
everything in one transaction: a `Subscription` with its items, addons, and
options, and a Paid invoice built from the frozen amounts. The invoice is issued
at once even for an account on a `collective` schedule, because the payment has
to land on it. It holds only the new subscription's charges, so other pending
charges of the account stay pending for their own invoice and the payment
settles exactly what the order froze.

```php
use Meteric\Facades\Meteric;

$order = Meteric::payOrder($order, $order->total(), ref: 'stripe_pi_123');
```

The amount must equal the order's gross total in the order's currency, or
`payOrder()` throws `InvalidArgumentException`. Paying an order that has
already converted returns it unchanged, so a retried payment never double-bills.
A canceled or expired order is rejected.

On success it fires `OrderPaid` (with the invoice and payment) and
`SubscriptionStarted` (with the order, subscription, and invoice). Hook
`SubscriptionStarted` to provision the service:

```php
use Meteric\Events\SubscriptionStarted;

class ProvisionOnStart
{
    public function handle(SubscriptionStarted $event): void
    {
        foreach ($event->subscription->items as $item) {
            // $item->resource, $item->options -> provision
        }
    }
}
```

### One subscription per line

`payOrder()` and `confirmOrder()` build one subscription for the whole cart. A
host that wants one subscription per line, so a renewal or a cancellation acts
on a single service, materializes the lines itself and records the conversion
on its own:

```php
$sub = Subscription::create([...]);   // the host's own row, same currency as the order

$item = Meteric::materializeLine($order, 'hosting', $sub, resource: $service);
```

`materializeLine(Order $order, string $group, Subscription $subscription, ?Model $resource = null, ?CarbonImmutable $at = null): SubscriptionItem`
takes the frozen line whose `group` matches and creates its item, its `Addon`
rows and its `ItemOption` rows on the given subscription, then accrues that
line's frozen charges: the first period, the base setup, each addon, each option
and each option setup. The money is the frozen money; nothing is repriced. The
service window is recomputed at `$at` (default now) under the order's anchor
and first-period settings, and the subscription's `current_period` is set or
shortened to end with it. `$resource` wins over the resource frozen on the
line. Nothing else about the order moves: its state, `subscription_id` and
`invoice_id` stay for the host to write.

It is idempotent on the group: a line already on the subscription is returned
unchanged. It throws `InvalidArgumentException` for an unknown group or a
currency mismatch, and `LogicException` for a canceled or expired order.

#### What renews exactly, and what does not

An item renews through `SubscriptionItem::periodAmount()`, which is
`Price::amountFor(qty)` and nothing more. Relative pricing, `included_qty`,
`block_size` and `cap_minor` are applied only by `amountOfBase()` and
`amountForQuantity()`, which addons and options bill through. So:

- A line's addons and options renew exactly, because they become `Addon` and
  `ItemOption` rows on the item and the accruer prices them with the full engine.
- A **base line** whose price is relative, or has an allowance, block size or
  cap, would renew at the wrong figure as an item. `materializeLine()` refuses it
  with `Meteric\Exceptions\LineNotMaterializable` rather than approximating. Book
  such a price as an addon of the line it belongs to instead.

### Completing an order by other means

A basket does not always become a new subscription. Staff review a plan change
order and apply it through `changePlan()` on the subscription the customer
already has, say. Close the order without materializing anything:

```php
$order = Meteric::completeOrder($order, $subscription, ['applied_by' => $staffId]);
```

`completeOrder(Order $order, ?Subscription $subscription = null, array $meta = [], ?CarbonImmutable $at = null): Order`
moves a pending order to `Converted`, stamps `converted_at` and, when given,
`subscription_id`, merges `$meta` into the order's `metadata`, and fires
`OrderConverted`. It creates no subscription, charge or invoice, and throws
`LogicException` for an order that is not pending.

### Zero-total orders

A fully trialed signup owes nothing now. Confirm it without a payment:

```php
Meteric::confirmOrder($order);
```

`confirmOrder()` materializes the subscription the same way, with no payment
recorded. It does not require a zero total: confirming an order that owes
something issues its invoice open, holding only the new subscription's charges,
to be paid on invoice, and on an account with
a `collective` schedule the charges stay pending for the next collective
invoice. It throws if the order is not pending.

## Canceling and expiry

Cancel an abandoned order:

```php
Meteric::cancelOrder($order);
```

This fires `OrderCanceled` and stamps `canceled_at`. It is a no-op once the
order is terminal: an expired order stays expired, and a converted one, including
a confirmed order whose invoice is still open, stays converted with its
subscription and invoice untouched. Void the invoice and cancel the subscription
through their own calls.

Stale pending orders expire on their own. `create()` stamps `expires_at` from
the order TTL (`config('meteric.order.ttl_minutes')`, default 1440, one
day). The `meteric:run` tick expires every pending order past its `expires_at`,
sets state `Expired`, and fires `OrderExpired`. To expire on demand outside
the tick:

```php
$count = Meteric::expireOrders();
```

## Events

| Event | When | Payload |
| --- | --- | --- |
| `OrderCreated` | `create()` stores a pending order | `Order` |
| `OrderPaid` | an order is paid or confirmed | `Order`, `?Invoice`, `?Payment` |
| `OrderConverted` | an order reaches `converted`, through payment, confirmation or `completeOrder()` | `Order`, `?Subscription` |
| `SubscriptionStarted` | an order materializes its subscription | `Order`, `Subscription`, `?Invoice` |
| `OrderCanceled` | a pending order is canceled | `Order` |
| `OrderExpired` | a pending order passes its TTL | `Order` |
