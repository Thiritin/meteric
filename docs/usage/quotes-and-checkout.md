# Quotes and checkout

A quote renders a "due now + recurring" breakdown for a checkout page without
persisting anything. It runs the same planner, prorator, and tax stack as real
billing, so the quote matches the invoice that gets issued.

## Building a quote

```php
use Meteric\Facades\Meteric;
use Meteric\Enums\{AnchorMode, FirstPeriodPolicy};
use Meteric\Tax\TaxContext;
use Carbon\CarbonImmutable;

$quote = Meteric::quote()
    ->anchor(AnchorMode::FixedDay, 1)                  // align to the 1st
    ->firstPeriod(FirstPeriodPolicy::ProratePlusFull)  // stub + first full month
    ->tax(new TaxContext(countryCode: 'DE'))
    ->at(CarbonImmutable::now())                        // deterministic
    ->add($vpsPrice, qty: 1, label: 'VPS XL')
    ->build();
```

`build()` returns a read-only `Quote`. Nothing is written to the database.

`Meteric::quote()` prices base lines only. To quote a basket with addons,
options and setup fees, build it on the order builder and call `quote()`
instead of `create()`; it runs the same pricer the order freezes with. See
[Quoting the cart](/usage/orders#quoting-the-cart).

```php
$quote = Meteric::createOrder($customer)
    ->add($term)
    ->bookAddon($backupsAddon)
    ->chooseOption($ipv4Value, qty: 4)
    ->quote();
```

## Serializing for the frontend

```php
return $quote->toArray(); // or $quote->toJson()
```

`toArray()` produces a stable shape:

```php
[
    'currency' => 'EUR',
    'due_now' => [
        'subtotal_minor' => 1200,
        'setup_minor' => 0,       // one-time setup fees inside the subtotal
        'tax_minor' => 228,
        'total_minor' => 1428,
    ],
    'recurring' => [
        'interval' => 'month',
        'interval_count' => 1,
        'total_minor' => 1000,    // regular net price per period
        'tax_minor' => 190,
        'gross_minor' => 1190,
        'discount_minor' => 0,    // off each ongoing period while a discount lasts
        'discount_until' => null,
        'next_charge_at' => '2026-08-01T00:00:00+00:00',
    ],
    'lines' => [/* each line: label, kind, quantity, covers, unit_rate, amount_minor, tax_minor, estimated */],
    'estimated' => false,
]
```

Order a €10/month plan on 25 June with `prorate_plus_full` and the due-now lines
are a 6-day stub (€2.00, kind `prorated`) and the first full month (€10.00, kind
`full_period`); recurring is €10/month, next charged on 1 August, because the
full month paid now runs through July.

## How tax is rounded

Tax is calculated and rounded on each part of a row, then summed: the base price,
each addon, each option, each setup fee and each discount. The invoice carries
one line per part, so the quoted total, the amount charged and the invoice total
are the same to the cent. At 19%, parts of €3.71, €1.71 and €0.71 carry €0.70,
€0.32 and €0.13 of tax and total €7.28. The quote lists the same parts: one
line for the base price, one of kind `addon` per addon and one of kind `option`
per option, each with its own `amount_minor` and `tax_minor`. A part that costs
nothing has no line.

## Postpaid lines

A fixed price in `InArrears` mode bills at the end of each period, so its quote
has nothing due now. The period price is `recurringTotal`, with its tax in
`recurringTaxTotal()` and both together in `recurringGross()`. The tax is
resolved per part, the same way as the due-now tax, so the gross matches the
invoice raised at period end. `recurringGross()` is the regular price; a
recurring discount is in `recurringDiscountTotal()`.

## Estimated lines

Usage and hourly prices bill in arrears, so their amount is unknown at checkout.
A quote includes them as lines flagged `estimated` with the unit rate and a zero
amount, and the quote's top-level `estimated` flag is set. Show them as "metered,
billed monthly" rather than a fixed price.

## SubscriptionResult

SubscriptionResult is subscribe then immediately invoice. Use the subscription builder and
end with `checkout()` instead of `create()`.

```php
use Meteric\Facades\Meteric;

$result = Meteric::subscribe($user)
    ->add($vpsPrice, qty: 1)
    ->anchor(\Meteric\Enums\AnchorMode::FixedDay, 1)
    ->firstPeriod(\Meteric\Enums\FirstPeriodPolicy::ProratePlusFull)
    ->checkout();

$result->subscription;  // created Subscription
$result->invoice;       // the issued Invoice, or null if nothing was due
```

`checkout()` returns a `SubscriptionResult` with the created subscription and the invoice
that was issued for the charges due now. Because the quote and the real flow
share the same calculators, the invoice total matches what you quoted for the
same inputs.
