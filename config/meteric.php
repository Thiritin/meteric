<?php

declare(strict_types=1);

use Meteric\Invoicing\Drivers\DatabaseInvoiceDriver;
use Meteric\Invoicing\Drivers\LexofficeInvoiceDriver;
use Meteric\Tax\DatabaseTaxResolver;
use Meteric\Tax\EuVatResolver;
use Meteric\Tax\FlatRateTaxResolver;
use Meteric\Tax\IbericodeVatResolver;
use Meteric\Tax\NullTaxResolver;

return [

    /*
    |--------------------------------------------------------------------------
    | Default currency
    |--------------------------------------------------------------------------
    */
    'currency' => env('METERIC_CURRENCY', 'EUR'),

    /*
    |--------------------------------------------------------------------------
    | Currencies traded in
    |--------------------------------------------------------------------------
    | Every currency this installation prices in, default included. A second
    | currency is a second price row on the product, typed by hand: there is no
    | exchange rate here and nothing is converted, for display or for charging.
    | One entry means there is no choice to make anywhere.
    */
    'currencies' => array_map('trim', explode(',', (string) env('METERIC_CURRENCIES', env('METERIC_CURRENCY', 'EUR')))),

    /*
    |--------------------------------------------------------------------------
    | Country to currency
    |--------------------------------------------------------------------------
    | Which currency a buyer in a country is priced in, keyed by ISO 3166-1
    | alpha-2. A country not named here is priced in the default currency, and
    | so is one mapped to a currency `currencies` does not list. Empty by
    | default: an installation trading in one currency needs no map.
    */
    'country_currencies' => [],

    /*
    |--------------------------------------------------------------------------
    | Proration
    |--------------------------------------------------------------------------
    | Unit used to compute proration ratios. 'second' is the most precise and
    | DST/leap safe. 'day' rounds to whole days.
    |
    | 'downgrade' is the DowngradePolicy a reduction takes where the caller
    | passes none: removing or shrinking an addon, an option or a quantity, a
    | term switch, and a prorated shortening of the period. 'discard' forfeits
    | the unused value; 'refund' returns it by credit note against the invoice
    | that billed it. A plan change keeps its own chain (the product's policy,
    | then 'defer').
    */
    'proration' => [
        'unit' => env('METERIC_PRORATION_UNIT', 'second'), // second | day
        'downgrade' => env('METERIC_DOWNGRADE_POLICY', 'discard'), // discard | refund
    ],

    /*
    |--------------------------------------------------------------------------
    | Rounding
    |--------------------------------------------------------------------------
    | Applied per line; invoice total = sum of line totals so it reconciles.
    | One of brick/math RoundingMode names.
    */
    'rounding' => env('METERIC_ROUNDING', 'HALF_UP'),

    /*
    |--------------------------------------------------------------------------
    | Line wording
    |--------------------------------------------------------------------------
    | A Meteric\Contracts\LineLabeller class that titles the charges an item
    | raises, for a site that sells one product as several different events.
    | Null keeps meteric's wording: the product name, and the item's label.
    */
    'line_labeller' => null,

    /*
    |--------------------------------------------------------------------------
    | Drivers
    |--------------------------------------------------------------------------
    | Invoice emission + tax resolution are swappable. Bind your own class to
    | integrate lexoffice, EU VAT, etc.
    */
    'tax' => [
        // database  = configurable multi-jurisdiction rate table + registrations
        //             (default; EU rows fed by ibericode, CH/UK/… added manually)
        // ibericode = live EU-only rates + VIES
        // eu_vat    = static offline EU fallback
        // flat / null = testing
        'driver' => env('METERIC_TAX_DRIVER', 'database'),
        'drivers' => [
            'database' => DatabaseTaxResolver::class,
            'ibericode' => IbericodeVatResolver::class,
            'eu_vat' => EuVatResolver::class,
            'flat' => FlatRateTaxResolver::class,
            'null' => NullTaxResolver::class,
        ],
        'flat_rate' => env('METERIC_TAX_FLAT_RATE', 0.19),
        'merchant_country' => env('METERIC_MERCHANT_COUNTRY', 'DE'),

        // Where an EU consumer is taxed when the TaxContext does not say:
        // true = destination country (One-Stop-Shop, or above the EU 10,000 EUR
        // distance-sales threshold), false = merchant country (below it).
        'oss' => env('METERIC_TAX_OSS', true),

        // Qualified VIES endpoint (Meteric::viesCheck): EU VAT validation with
        // trader name/address match flags. Override only for a proxy or a mock.
        'vies_base_url' => env('METERIC_VIES_URL', 'https://ec.europa.eu/taxation_customs/vies/rest-api'),

        // Your own VAT id, sent with a qualified VIES check so VIES returns a
        // consultation number (an audit receipt). A per-call requester overrides.
        // The number goes without its country prefix; VIES refuses a prefixed one.
        'vies_requester' => [
            'country_code' => env('METERIC_VIES_REQUESTER_COUNTRY'),
            'vat_number' => env('METERIC_VIES_REQUESTER_VAT'),
        ],

        // ibericode driver settings
        'ibericode' => [
            // Writable path for the auto-refreshed rates cache.
            'storage_path' => env('METERIC_VAT_RATES_PATH', storage_path('framework/cache/meteric-vat-rates.json')),
            'refresh_interval' => (int) env('METERIC_VAT_REFRESH', 12 * 3600), // seconds
            // Verify VAT ids against VIES before reverse-charging. Off ⇒ trust presence.
            'verify_vat_id' => filter_var(env('METERIC_VERIFY_VAT_ID', true), FILTER_VALIDATE_BOOLEAN),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Document numbers
    |--------------------------------------------------------------------------
    | The human-facing number on an invoice, a credit note and an order. One
    | sequence per prefix and year, so every series restarts at 1 in January.
    | `number_format` is an sprintf template taking the prefix, the year and the
    | sequence, in that order.
    */
    'documents' => [
        'number_format' => env('METERIC_DOCUMENT_NUMBER_FORMAT', '%s-%d-%06d'),
        'prefixes' => [
            'invoice' => env('METERIC_INVOICE_PREFIX', 'INV'),
            'credit_note' => env('METERIC_CREDIT_NOTE_PREFIX', 'CN'),
            'order' => env('METERIC_ORDER_PREFIX', 'ORD'),
        ],
    ],

    'invoice' => [
        'driver' => env('METERIC_INVOICE_DRIVER', 'database'),
        'drivers' => [
            'database' => DatabaseInvoiceDriver::class,
            'lexoffice' => LexofficeInvoiceDriver::class,
        ],

        // Days after issue an invoice is due. meteric:mark-overdue uses this.
        'net_days' => (int) env('METERIC_INVOICE_NET_DAYS', 14),

        // Day of the month a collective account is invoiced on, for an account
        // that names no day of its own. Short months clamp to their last day.
        'collection_day' => (int) env('METERIC_INVOICE_COLLECTION_DAY', 1),

        // Lexware Office (lexoffice) driver settings.
        'lexoffice' => [
            'api_token' => env('METERIC_LEXOFFICE_TOKEN'),
            'base_url' => env('METERIC_LEXOFFICE_BASE_URL', 'https://api.lexoffice.io'),
            'tax_type' => env('METERIC_LEXOFFICE_TAX_TYPE', 'net'), // net | gross | vatfree
            'country' => env('METERIC_LEXOFFICE_COUNTRY', 'DE'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Subscriptions
    |--------------------------------------------------------------------------
    | consumer_notice_cap is the longest notice a buyer whose billing account is
    | marked BuyerType::Consumer can be held to, whatever `cancel_notice_days`
    | the product carries. Null, the default, caps nothing. Several consumer
    | protection regimes write such a ceiling (German BGB 309 Nr. 9 and the AGB
    | drawn from it put it at one month), so it is a calendar interval rather
    | than a day count: "one month" before the 1st of March is not the same
    | number of days as before the 1st of April, and a day count would hold a
    | consumer to a longer notice in the short months.
    |
    | Any relative expression CarbonInterval::make() understands: '1 month',
    | 'P1M', '30 days'. An account with no buyer type is capped by nothing.
    */
    'subscriptions' => [
        'consumer_notice_cap' => env('METERIC_CONSUMER_NOTICE_CAP'),

        // Once the first term (the minimum term, or the first period where
        // none was agreed) has ended, a consumer may cancel to any step from
        // the period start rather than only to the period's end, and the
        // subscription is marked so the host refunds the paid time after the
        // date. German BGB 309 Nr. 9 asks this of a renewal longer than a
        // month. A count of days, weeks, months or years: '1 month'. Null,
        // the default, opens nothing.
        'consumer_cancel_step' => env('METERIC_CONSUMER_CANCEL_STEP'),

        // Product types the step never applies to, for a fee paid on to a
        // third party for the whole period, such as a domain registration. A
        // subscription with an item of such a type keeps its period ends.
        'consumer_cancel_step_exempt' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Catalog defaults
    |--------------------------------------------------------------------------
    | What a price falls back to where neither it nor its product states a
    | figure. Unset means no default, which is not zero: zero is a figure a
    | price may state and means no notice and no term at all.
    |
    | A deployment whose defaults are edited by a person rather than deployed
    | binds its own Meteric\Contracts\CatalogDefaults instead of setting these.
    */
    'catalog' => [
        'default_cancel_notice_days' => env('METERIC_DEFAULT_CANCEL_NOTICE_DAYS'),
        'default_minimum_term_periods' => env('METERIC_DEFAULT_MINIMUM_TERM_PERIODS'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Orders (persisted, immutable)
    |--------------------------------------------------------------------------
    | Default minutes a pending order stays open before the meteric:run sweep
    | expires it (1 day). Set to 0 to disable expiry. Override per order with
    | ->expiresIn($minutes) on the builder.
    */
    'order' => [
        'ttl_minutes' => (int) env('METERIC_CHECKOUT_TTL', 1440),
    ],

    /*
    |--------------------------------------------------------------------------
    | Schema
    |--------------------------------------------------------------------------
    */
    'schema' => [
        // Applied to every Meteric table name (models + migrations). Set this
        // ONCE before running migrations; changing it after migrating orphans
        // the existing tables. '' means no prefix (e.g. plain `subscriptions`).
        // Hand-named constraints and indexes (e.g. `meteric_subs_due_idx`)
        // keep a fixed `meteric_` spelling, but auto-derived enum and currency
        // CHECK names follow the prefixed table name.
        'prefix' => 'meteric_',
    ],
];
