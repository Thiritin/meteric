# Addons and options

Addons and options are mid-cycle changes to a subscription item. An increase
prorates over the item's remaining period as its own itemized charge, so the
invoice breakdown stays line by line, and a reduction is settled under a
[downgrade policy](#reductions-discard-or-refund).

## Addons

An addon is a bookable extra on an item, +4 GB RAM, an extra IP, a backup plan.

```php
use Meteric\Facades\Meteric;

$addon = Meteric::addAddon($item, $ramPrice, qty: 1);
```

The addon's price is prorated over the item's remaining period and booked as a
`pending` charge of kind `addon`. The addon record links the item, product, and
price. Like options, an active addon then recurs: every renewal bills it again
for the new period through the same price engine (tiers included).

Like an option, an addon's amount is scaled to the item's term: a monthly 3.00
addon on a yearly item bills 36.00 a year. A term change moves a catalog addon
onto its `ProductAddon` price for the new term, see
[term changes](/usage/plan-changes#addons-and-options-on-a-new-term). A
relative addon is a share of the base and needs no scaling. Booking an addon
mid-period prorates its own price, so book it on a price with the item's
interval.

### Groups

Pass a `group` to make addons mutually exclusive within that group. Booking a
new addon in a group removes the active one first, its unused portion settled
under the downgrade policy.

```php
// Switch the backup tier: the old one in the "backup" group is removed and
// the new one is charged, prorated over the remaining period.
Meteric::addAddon($item, $backupSilver, group: 'backup');
Meteric::addAddon($item, $backupGold, group: 'backup');
```

This is how you model "pick one" upsells where the customer can change their
choice mid-cycle and the math stays clean.

### An addon that ends by itself

`addAddonForPeriods()` books an addon that bills a fixed number of periods, such as the
instalments on a machine the customer buys:

```php
$addon = Meteric::addAddonForPeriods($item, $instalmentPrice, periods: 24);

$addon->periodsLeft();    // 24, null for an addon that recurs with its item
$addon->billedCharges();  // the charges that billed a period
```

Booking bills nothing. The first period comes with the item's next billing: the next period in
advance, the running one in arrears. Each is billed whole, never prorated: when a change splits a
period, the part that completes it carries the addon, and a period closed early carries none, so
the charges add up to the agreed total. A voided charge does not count and is billed again. The addon stays active through its last billed period and is
`canceled` by the accrual after it. The price needs the item's currency and term and no setup
fee; a relative price is refused. `switchTerm()` throws `TermNotPriced` while periods are left.

### Changing an addon's quantity

`setAddonQuantity()` changes how much of a booked addon the item carries, a
volume grown from 100 to 160 GB, an IP block from 4 to 8 addresses. The addon
keeps its id, so anything tied to it stays tied.

```php
$addon = Meteric::addAddon($item, $perGbPrice, qty: 100);
$addon = Meteric::setAddonQuantity($addon, 160); // charges 60 GB for the rest of the period
```

The difference between the two period totals
(`amountForQuantity(new) - amountForQuantity(old)`) is prorated over what is left of
the period, so tiers, allowances and caps are honoured. An item renewed ahead is
charged for [every period already paid](/usage/plan-changes#periods-paid-ahead). Growing books a charge of kind
`addon`; shrinking is refunded or forfeited under the downgrade policy. Later renewals bill the new quantity. A relative addon
ignores its quantity, so only the row changes and nothing is charged. An addon that is
no longer active throws `InvalidArgumentException`.

### Relative pricing

A relative addon charges a percentage of the owning item's base price. Give it a
`Price` with `pricing_model` of `Relative`, a `percent` (20 for 20%), and
`amount_minor` of 0. Backups at 20% of the base server:

```php
use Meteric\Enums\PricingModel;
use Meteric\Models\Price;

$backupsPrice = Price::create([
    'product_id' => $backupsProduct->id,
    'currency' => 'EUR',
    'pricing_model' => PricingModel::Relative,
    'percent' => 20,        // 20% of the base
    'amount_minor' => 0,
]);

$addon = Meteric::addAddon($item, $backupsPrice, group: 'backups');
```

The base is the owning item's `periodAmount()`, its current plan price times its
quantity, read at billing time. The percentage recomputes against the new base
after an upgrade or downgrade on the next cycle, with no manual step.

The addon's own quantity is ignored for a relative price: a percentage of the
base is one figure. Allowance, blocks, tiers, and caps do not apply either. A
flat setup fee on the price still does.

A relative addon needs a recurring base in the same currency. Booking one on a
usage or metered base, or with a currency that does not match the base, throws
`InvalidArgumentException`.

The invoice line description reads like "20% of VPS XL", and the line's unit
price shows the computed amount. `Meteric::removeAddon($addon)` settles the
prorated unused part under the downgrade policy, the same as any other addon.

## Options

An option is a configurable dimension on an item, gameserver slots, an OS
choice, a feature toggle. These are the WHMCS "configurable options", with the
same three shapes. Options are keyed, so setting the same key again updates it.

```php
use Meteric\Facades\Meteric;

$option = Meteric::setOption(
    item: $item,
    key: 'slots',
    value: '32',
    type: 'quantity',
    price: $slotPrice,
    qty: 32,
);
```

The `type` is a `Meteric\Enums\OptionType` value:

| `OptionType` | WHMCS equivalent | Use for |
|--------------|------------------|---------|
| `Quantity` (`quantity`) | Quantity | Per-unit counts you scale (slots, extra IPs). |
| `Choice` (`choice`) | Dropdown / radio | One priced choice of many (location, OS). |
| `Toggle` (`toggle`) | Yes/No | A single on/off flag. |

`setOption` has the full signature:

```php
setOption(
    SubscriptionItem $item,
    string $key,
    string $value,
    string $type,
    ?Price $price = null,
    float $qty = 1,
    ?CarbonImmutable $at = null,
    ?float $min = null,
    ?float $max = null,
    ?string $label = null,
    ?DowngradePolicy $downgrade = null,
): ItemOption
```

Meteric prorates the *delta* between what the option cost and what it now costs
for the current cycle. Raising slots from 16 to 32 charges the prorated 16-slot
increase; lowering it settles the prorated difference under the downgrade
policy. The old total is read off the price the option was actually on, so a
`choice` option whose value moves from a free one to a paid one is charged, and
moving back settles the unused part the same way.
With no price on either side the option is stored without a charge, useful for
`choice` and `toggle` settings that do not change the bill. Read a toggle back
with `$option->boolValue()`.

`$min` and `$max` bound a quantity option. A `qty` below `$min` or above `$max`
throws `InvalidArgumentException` before anything is written.

### Removing an option

`Meteric::removeOption($item, 'slots')` takes an option off the item. The
prorated unused value of what it cost is settled under the downgrade policy, and
the option row is deleted, so no later renewal bills it. Charges and invoice
lines already written for it keep its id as their `origin_id`. Setting the key
again later creates a new option, and a setup fee on its price is charged again.
Removing a key the item does not have throws `InvalidArgumentException`.

```php
removeOption(
    SubscriptionItem $item,
    string $key,
    ?CarbonImmutable $at = null,
    ?DowngradePolicy $downgrade = null,
): void
```

### Options recur every renewal

An active option re-bills on every cycle, not once. When the accruer bills a
period, it bills each active option (and addon) for the same window: same
`covers`, `group`, and `title` as the base line. The option's line carries the
option key as its description, the price interval as its `unit`, and the period
in `covers`. Set 32 slots once and every renewal invoice carries a 32-slot line
for that period.

### Options are billed per base term

An option is billed once per period of the item it sits on. A catalog value can
carry an explicit price for each interval it sells on; without one, its base
price is scaled to the item's period: a monthly option on a yearly item bills
twelve months, on a quarterly item three. The renewal line, the charge
`setOption` prorates, the checkout line and `ItemOption::amount()` all use the
term amount, and the renewal line's `unit` and `unit_minor` are per term. A term
discount on the base price does not carry over to its options; give the value a
term price to discount it, or to land on a round gross figure that twelve
rounded monthly nets would miss.

```php
$value = ProductOptionValue::create([..., 'price_id' => $monthly->id]); // base price
$value->setTermPrice($yearly);       // 14,62 a year instead of 12 x 1,22
$value->priceFor($itemPrice);        // the yearly price on a yearly item, else the base
```

`setTermPrice()` replaces the term price the value had on the same interval and
currency. `chooseOption()`, on a live item and on an order line, books the value
at `priceFor()` of the item's price, so the `ItemOption` points at the term
price and renews at it. An item that later changes term moves the option to
`priceFor()` the new price, see
[term changes](/usage/plan-changes#addons-and-options-on-a-new-term).

`Price::amountForTerm($qty, $term)` is `amountForQuantity($qty)` scaled to one
period of `$term`; `Price::scaleToTerm($money, $term)` scales any amount, and
`Price::termRatio($term)` returns the `[term, own]` ratio of the two periods.
Amounts are left as they are when the periods are equal or either price is not
recurring. Between days or weeks and months or years, a month counts as 30 days
and a year as 365: a monthly option on a 90 day term bills three months, on a
365 day term twelve, and on a 7 day term seven thirtieths. Where either period
is counted in hours both are, with a month as 720 hours and a year as 8760. Set a term price to
bill another amount there.

### Tiered and volume pricing

Because an option points at a `Price`, it inherits the price engine, including
[quantity tiers](/usage/products-and-prices#quantity-discounts-tiers). Give the
option's price a `pricing_model` of `Volume` or `Tiered` with a `tiers` table and
the quantity gets cheaper-as-it-grows pricing through `Price::amountFor`.

```php
$slotPrice = Price::create([
    'product_id' => $product->id,
    'currency' => 'EUR',
    'pricing_model' => PricingModel::Volume,
    'tiers' => [
        ['up_to' => 10,   'unit_minor' => 100], // 1 to 10 slots at €1
        ['up_to' => null, 'unit_minor' => 80],  // 11+ slots at €0.80
    ],
]);

Meteric::setOption($item, 'slots', '24', 'quantity', $slotPrice, qty: 24);
```

### Allowance, blocks and caps on options

Option and addon prices carry the same usage-style knobs as a
[meter dimension](/usage/usage-billing), so a flat per-unit option can hand out a
free allowance or bill in blocks without a tier table. They layer on top of the
flat/`unit_rate`/tier pricing through `Price::amountForQuantity`:

- `included_qty`: a free allowance subtracted before billing.
- `block_size`: bill per started block of N units (rounded up).
- `cap_minor`: clamp the charge to a maximum.
- `min_charge_minor`: floor the charge to a minimum.

A "backups" quantity option with 2 free, then €2.50 each:

```php
$backups = Price::create([
    'product_id' => $product->id,
    'currency' => 'EUR',
    'amount_minor' => 250,   // €2.50 per backup
    'included_qty' => 2,     // first 2 free
]);

Meteric::setOption($item, 'backups', '5', 'quantity', $backups, qty: 5);
// 5 backups bill (5 - 2) × €2.50 = €7.50
```

`block_size` bills per started block, so a 50 GB block at €4 charges €8 for 60 GB
(two blocks):

```php
$storage = Price::create([
    'product_id' => $product->id,
    'currency' => 'EUR',
    'amount_minor' => 400,   // €4 per block
    'block_size' => 50,      // per started 50 GB
]);
```

`billedUnits($qty)` exposes the post-allowance, post-block count these prices bill
on. Renewal charges for options and addons go through `amountForQuantity`, and
`setOption` prices a change as the difference of the two totals
(`amountForQuantity(new) minus amountForQuantity(old)`), which stays correct with
volume tiers and an allowance in play.

### Setup fee

If the option's price has a `setup_fee_minor`, a one-time `setup` line is charged
once, when the option is first added. Later quantity changes on the same option
do not re-charge it.

## Addon catalog

`addAddon` and `OrderBuilder::addon()` take any price. A product can also
*declare* which addon products it may be booked with, so a checkout page lists
them instead of hardcoding slugs.

`ProductAddon` links a base product to an addon product: `group_key` (members
of a group are mutually exclusive, the same key the booked `Addon` carries),
`required`, `min_qty`, `max_qty`, `sort`. `metadata` is a JSON object meteric never
reads, for the host app's own data about the link, such as the form section the addon is
shown in; it defaults to `{}`. `Product::addons()` lists them.

```php
use Meteric\Models\ProductAddon;

ProductAddon::create([
    'product_id' => $vps->id,
    'addon_product_id' => $backups->id,
    'group_key' => 'backup',
    'required' => true,
]);

ProductAddon::create([
    'product_id' => $vps->id,
    'addon_product_id' => $extraIp->id,
    'min_qty' => 0,
    'max_qty' => 8,
]);
```

The catalog row carries no price. At checkout the addon product's own price is
resolved for the base line's currency and term (`priceFor($term)`): an `addon`
purpose price first, a `recurring` one second, always on the same interval as
the base. An addon with no price on that term is not bookable on it.

`Product::addonCatalog(Price $term, float $qty = 1)` renders the bookable addons
for one term as JSON-ready rows: `product_id`, `slug`, `label`, `group_key`,
`required`, `min`, `max`, `metadata`, plus the price fields of `Price::toDisplay()`
(`price_id`, `amount_minor`, `amount`, `interval`, `setup_fee_minor`, …). Relative
addons are priced against the term's base amount. Addons without a price on the
term are left out. The addons, their products and their prices are read in three
queries, however many addons the product carries.

```php
$term = $vps->priceFor('EUR', PricePurpose::Recurring, Interval::Year);
$addons = $vps->addonCatalog($term);
```

Book one on an order with `bookAddon()`; it resolves the same price, carries the
group key over, and checks the quantity against the bounds. See
[Orders](/usage/orders#from-the-catalog).

### Withdrawing from sale

`ProductOption`, `ProductOptionValue` and `ProductAddon` carry an `active` flag,
default true. Set it false to withdraw a row without deleting it:

- `optionCatalog()` lists active options only, each with its active values only,
  and leaves out an option that has no active value left. `addonCatalog()` lists
  active addons only.
- `OrderBuilder::chooseOption()`, `OrderBuilder::bookAddon()` and
  `Meteric::chooseOption()` refuse an inactive row with
  `Meteric\Exceptions\CatalogRowInactive`. A value is bookable only when it and
  its option are both active; `ProductOptionValue::isBookable()` says which.
- Live items already referencing the row are untouched: their `ItemOption` and
  `Addon` rows keep renewing through the price they point at.

Closing the value's `Price` with `valid_to` does not withdraw it: `chooseOption`
books the price the value points at directly. Use `active` for that.

## Catalog options

`setOption` is the imperative path. A product can also *declare* its options up
front, so checkout reads a menu instead of hardcoding keys and prices.

`ProductOption` is a configurable option a product offers (`key`, `label`,
`description`, `type`, `required`, `min_qty`, `max_qty`, `sort`). The description is
customer-facing text shown under the label, and `null` when none is set. `metadata` is a
JSON object meteric never reads, for the host app's own data about the option, such as an
icon to show beside it; it defaults to `{}`. Its `values()` are
`ProductOptionValue` rows (`value`, `label`, `price_id`), each pointing at a
`Price`, so per-term, tiered, and setup pricing come for free. `Product::options()`
lists them.

```php
use Meteric\Enums\OptionType;
use Meteric\Models\{Price, ProductOption, ProductOptionValue};

$ips = ProductOption::create([
    'product_id' => $product->id,
    'key' => 'extra_ips',
    'label' => 'Extra IPs',
    'type' => OptionType::Quantity,
    'min_qty' => 0,
    'max_qty' => 16,
]);

$ipv4 = ProductOptionValue::create([
    'option_id' => $ips->id,
    'value' => 'ipv4',
    'label' => 'IPv4 address',
    'price_id' => $ipv4Price->id,   // a Volume-tiered Price
]);
```

Apply a chosen value with `chooseOption`. It reads the key, type, bounds, and the
value's price off the catalog, then calls `setOption` for you:

```php
Meteric::chooseOption($item, $ipv4, qty: 8); // 8 IPv4 addresses, priced by tier
```

`chooseOption(SubscriptionItem $item, ProductOptionValue $value, float $qty = 1, ?CarbonImmutable $at = null, ?DowngradePolicy $downgrade = null)`.

## Displaying options in a form

The catalog and the option models render to JSON-ready arrays, so a checkout,
upgrade, or downgrade form is built from data, not hardcoded fields.

### Build an order or upgrade form

`Product::optionCatalog(float $qty = 1, ?Price $term = null)` returns one entry
per option, each priced at `$qty`, per period of `$term` when one is given. JSON
encode it straight to the frontend.

```php
$catalog = $product->optionCatalog();        // values priced at qty 1
$catalog = $product->optionCatalog(qty: 8);  // price quantity options at 8

return response()->json($catalog);
```

Each option entry carries `key`, `label`, `description`, `type`, `required`, `min`, `max`,
`metadata`, and `values[]`. Each value carries `value`, `label`, `amount_minor`, `amount`
(string), `currency`, `interval`, `pricing_model`, `included_qty`, `block_size`,
`tiers`, and `setup_fee_minor`, enough for the client to recompute the price as
the quantity changes. With a term, `amount_minor`, `interval` and
`interval_count` are the term's, and `term_ratio` is the ratio the raw knobs are
scaled by (null when nothing is scaled). `ProductOption::toDisplay($qty, $term)`
and `ProductOptionValue::toDisplay($qty, $term)` produce the per-option and
per-value rows if you need them on their own; `ProductOptionValue::amountFor($qty,
$term)` returns the `Money` for a value at a quantity.

### Show the current selection on a service page

Iterate the item's options and call `toDisplay()` on each, or `amount()` for the
`Money`. These are the recurring costs per period of the item.

```php
foreach ($item->options as $option) {
    $row = $option->toDisplay();
    // ['key' => 'slots', 'value' => '32', 'label' => '32 slots',
    //  'quantity' => 32.0, 'amount_minor' => 2560, 'amount' => '25.60',
    //  'currency' => 'EUR']

    $money = $option->amount(); // Brick\Money\Money, or null when free
}
```

### Upgrade / downgrade preview

Preview the new total with tax before committing, using a
[quote](/usage/quotes-and-checkout), then apply the change.

```php
$preview = Meteric::quote()
    ->tax(new TaxContext(countryCode: 'DE'))
    ->add($slotPrice, qty: 32)
    ->build();

// Show $preview->toArray(), then commit:
Meteric::chooseOption($item, $value, qty: 32);
// or the imperative path:
Meteric::setOption($item, 'slots', '32', 'quantity', $slotPrice, qty: 32);
```

## Quantity

To change the base quantity of the item itself (not an option), use
`setQuantity()`. It prices the change as `amountFor(new) - amountFor(old)`, so
tiers price both sides, and prorates the difference like an option does.

```php
$item = Meteric::setQuantity($item, 5); // from 3 → 5, prorated increase charged
```

Increasing quantity books a prorated charge; decreasing is settled under the
downgrade policy. The item's `quantity` is updated either way.

## Reductions: Discard or Refund

Every call above that can lower what an item costs takes a trailing
`?DowngradePolicy $downgrade` argument: `addAddon` (for the group member it swaps
out), `removeAddon`, `setAddonQuantity`, `setOption`, `chooseOption`, `removeOption` and
`setQuantity`. Left out, it is the `meteric.proration.downgrade` config value,
`discard` unless set.

- `DowngradePolicy::Discard` makes the change at once and forfeits the unused
  value of the higher amount.
- `DowngradePolicy::Refund` makes the change at once and returns the prorated
  unused value as line-level credit notes against the invoices that billed the
  running period, reduced in the share those lines were discounted and capped at
  what they still hold. With nothing invoiced, or nothing left, no note is
  issued and the change still happens. See
  [refund downgrades](/usage/plan-changes#downgrades).

Increases are charged the same under either policy. An increase is discounted by
the discounts that already reduced the running period, as at renewal, and none
spends a term.

A group swap under `Discard` is settled as one difference, as an option change
is. Swapping up charges the new member only what it costs above the one it
replaces for the rest of the cycle. Swapping down charges nothing until the
renewal bills the cheaper member. Under `Refund` the replaced member's unused
value is returned by credit note and the new one is charged in full.

```php
use Meteric\Enums\DowngradePolicy;

Meteric::removeAddon($addon, downgrade: DowngradePolicy::Refund);
Meteric::chooseOption($item, $smallerValue, downgrade: DowngradePolicy::Discard);
```

`Defer` belongs to plan changes and throws `InvalidArgumentException` here: an
item change has no renewal to wait for. `removeAddon()` on an addon that is not
active throws `InvalidArgumentException`.

A renewal that is due at the change instant runs first, so the change is
prorated inside the period it happens in. During a trial an item change charges
nothing and refunds nothing, and the first paid period bills the item as it
stands when the trial ends.

## When the change is billed

All of these write `pending` charges with the item's current period as their
`covers` window. They appear on the next [invoice](/usage/invoicing)
for the account. Nothing is charged to a card here, Meteric accrues; your
invoice driver and gateway settle.

See also: [Build a web hosting company's billing](/recipes/web-hosting-company)
books addons and a volume-priced option, and
[Bill a gameserver per slot and per hour](/recipes/gameserver-slots) prices slots
as a configurable option.
