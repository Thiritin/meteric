<?php

declare(strict_types=1);

namespace Meteric;

use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Meteric\Accounts\AccountTransfer;
use Meteric\Charges\ChargeAccruer;
use Meteric\Charges\UnusedCharge;
use Meteric\Charges\UnusedCharges;
use Meteric\Charges\WindowAmount;
use Meteric\Contracts\Clock;
use Meteric\Contracts\InvoiceDriver;
use Meteric\Enums\DiscountsOnSwitch;
use Meteric\Enums\DiscountState;
use Meteric\Enums\DowngradePolicy;
use Meteric\Enums\InvoiceSchedule;
use Meteric\Enums\InvoiceSplit;
use Meteric\Enums\LateRenewal;
use Meteric\Enums\LineKind;
use Meteric\Enums\PricePurpose;
use Meteric\Enums\UpgradePolicy;
use Meteric\Exceptions\AccountNotTransferable;
use Meteric\Exceptions\PaymentNotReversible;
use Meteric\Exceptions\TermNotPriced;
use Meteric\Invoicing\InvoiceManager;
use Meteric\Invoicing\ManualLine;
use Meteric\Models\Addon;
use Meteric\Models\BillingAccount;
use Meteric\Models\Charge;
use Meteric\Models\CreditNote;
use Meteric\Models\Discount;
use Meteric\Models\Invoice;
use Meteric\Models\InvoiceLine;
use Meteric\Models\ItemOption;
use Meteric\Models\Order;
use Meteric\Models\Payment;
use Meteric\Models\Price;
use Meteric\Models\Product;
use Meteric\Models\ProductOptionValue;
use Meteric\Models\Refund;
use Meteric\Models\Subscription;
use Meteric\Models\SubscriptionItem;
use Meteric\Models\UsageRecord;
use Meteric\Pricing\Currencies;
use Meteric\Pricing\DiscountSpec;
use Meteric\Pricing\SheetTerm;
use Meteric\Pricing\TermSheet;
use Meteric\Quoting\QuoteBuilder;
use Meteric\Subscriptions\BillingRun;
use Meteric\Subscriptions\BillingRunResult;
use Meteric\Subscriptions\ItemManager;
use Meteric\Subscriptions\OrderBuilder;
use Meteric\Subscriptions\OrderManager;
use Meteric\Subscriptions\RebasePreview;
use Meteric\Subscriptions\SubscriptionBuilder;
use Meteric\Subscriptions\SubscriptionManager;
use Meteric\Subscriptions\TermSwitchPreview;
use Meteric\Support\Models;
use Meteric\Support\Period;
use Meteric\Tax\Vies\Vies;
use Meteric\Tax\Vies\ViesResult;
use Meteric\Usage\UsageRollup;

/**
 * Package entrypoint. Resolved from the container; exposed via the Meteric
 * facade. Every operation delegates to its domain manager: invoicing lives in
 * InvoiceManager, lifecycle in SubscriptionManager, mutations in ItemManager,
 * orders in OrderManager, and metering in UsageRollup.
 */
final class Meteric
{
    public function __construct(private InvoiceManager $invoices) {}

    /**
     * Register host-app subclasses for Meteric models. Each override must extend
     * the model it replaces. Call once, e.g. in a service provider's register().
     *
     * @param  class-string<Model>  $override
     */
    public static function useModel(string $base, string $override): void
    {
        Models::swap($base, $override);
    }

    public static function useAccountModel(string $override): void
    {
        Models::swap(BillingAccount::class, $override);
    }

    public static function useSubscriptionModel(string $override): void
    {
        Models::swap(Subscription::class, $override);
    }

    public static function useChargeModel(string $override): void
    {
        Models::swap(Charge::class, $override);
    }

    public static function useInvoiceModel(string $override): void
    {
        Models::swap(Invoice::class, $override);
    }

    public static function usePaymentModel(string $override): void
    {
        Models::swap(Payment::class, $override);
    }

    public static function useCreditNoteModel(string $override): void
    {
        Models::swap(CreditNote::class, $override);
    }

    public static function useOrderModel(string $override): void
    {
        Models::swap(Order::class, $override);
    }

    public static function useUsageRecordModel(string $override): void
    {
        Models::swap(UsageRecord::class, $override);
    }

    /**
     * The currency a buyer in this country is priced in, from the hand set
     * `meteric.country_currencies` map. The default currency where the country
     * is unknown or unmapped. Nothing is converted; see `Currencies`.
     */
    public function currencyForCountry(?string $country): string
    {
        return Currencies::forCountry($country);
    }

    /**
     * Every currency this installation prices in, the default first.
     *
     * @return list<string>
     */
    public function currencies(): array
    {
        return Currencies::configured();
    }

    /**
     * `Product::terms()` of every listed product, from one statement.
     *
     * @param  iterable<Product>  $products
     * @return array<string,list<Price>> by product id; a product with no term has no key
     */
    public function termsOf(iterable $products, string $currency, PricePurpose $purpose = PricePurpose::Recurring): array
    {
        return array_map(
            fn (array $terms): array => array_map(fn (SheetTerm $term): Price => $term->price, $terms),
            app(TermSheet::class)->read($products, $currency, $purpose, null),
        );
    }

    /**
     * Add a one-off custom charge to an account's pending pool. A negative
     * amount is accepted only as a LineKind::Discount.
     *
     * @throws \InvalidArgumentException
     */
    public function charge(BillingAccount $account, Money $amount, string $title, ?string $group = null, ?string $description = null, LineKind $kind = LineKind::OneOff): Charge
    {
        return $this->invoices->charge($account, $amount, $title, $group, $description, $kind);
    }

    /**
     * Bill an account's pending charges (one currency) into an invoice. Null on
     * a collective account, whose charges wait for its collection date; `force`
     * bills it anyway.
     *
     * @param  list<string>|null  $subscriptionIds  bill only these subscriptions' charges
     */
    public function invoicePending(BillingAccount $account, ?string $currency = null, bool $force = false, ?array $subscriptionIds = null): ?Invoice
    {
        return $this->invoices->invoicePending($account, $currency, $force, $subscriptionIds);
    }

    /**
     * Bill every currency that has pending charges (one invoice per currency).
     *
     * @return list<Invoice>
     */
    public function invoiceAllPending(BillingAccount $account, bool $force = false): array
    {
        return $this->invoices->invoiceAllPending($account, $force);
    }

    /** Bill the payer's own + child accounts' pending charges onto one invoice. */
    public function invoiceConsolidated(BillingAccount $payer, ?string $currency = null, bool $force = false): ?Invoice
    {
        return $this->invoices->invoiceConsolidated($payer, $currency, $force);
    }

    /** Put an account on an invoice schedule: per event, or one document a cycle. */
    public function setInvoiceSchedule(BillingAccount $account, InvoiceSchedule $schedule, ?int $day = null, ?CarbonImmutable $at = null): BillingAccount
    {
        return $this->invoices->setInvoiceSchedule($account, $schedule, $day, $at);
    }

    public function setInvoiceSplit(BillingAccount $account, InvoiceSplit $split): BillingAccount
    {
        return $this->invoices->setInvoiceSplit($account, $split);
    }

    /**
     * Bill one collective account for the cycle that has closed. Idempotent:
     * nothing is issued while the account's stamp already covers the boundary.
     *
     * @return list<Invoice>
     */
    public function invoiceCollective(BillingAccount $account, ?CarbonImmutable $at = null): array
    {
        return $this->invoices->invoiceCollective($account, $at);
    }

    /**
     * The collective accounts a run should look at.
     *
     * @return Builder<BillingAccount>
     */
    public function dueForCollection(?CarbonImmutable $at = null): Builder
    {
        return $this->invoices->dueForCollection($at);
    }

    /** Issue a credit note against an invoice (the accounting reversal). */
    public function creditNote(Invoice $invoice, Money $amount, ?string $reason = null, array $meta = []): CreditNote
    {
        return $this->invoices->creditNote($invoice, $amount, $reason, $meta);
    }

    /**
     * Issue a credit note line by line, each taxed as its invoice line was.
     *
     * @param  list<array{invoice_line_id:string,net_minor:int,title?:?string}>  $lines
     * @param  array<string,mixed>  $meta
     */
    public function creditNoteLines(Invoice $invoice, array $lines, ?string $reason = null, array $meta = []): CreditNote
    {
        return $this->invoices->creditNoteLines($invoice, $lines, $reason, $meta);
    }

    /** Record money returned against a payment, optionally tied to a credit note. */
    public function recordRefund(Payment $payment, Money $amount, ?CreditNote $creditNote = null, ?string $reference = null): Refund
    {
        return $this->invoices->recordRefund($payment, $amount, $creditNote, $reference);
    }

    /** Void an issued, unpaid invoice; its charges return to the billable pool, or are voided with it. */
    public function voidInvoice(Invoice $invoice, bool $voidCharges = false): Invoice
    {
        return $this->invoices->voidInvoice($invoice, $voidCharges);
    }

    /** Open an empty editable Draft invoice (add lines by hand, then finalize). */
    public function createInvoice(BillingAccount $account, ?string $currency = null): Invoice
    {
        return $this->invoices->createInvoice($account, $currency);
    }

    /**
     * Open an editable Draft invoice built from the account's pending charges.
     *
     * @param  list<string>|null  $subscriptionIds  bill only these subscriptions' charges
     */
    public function draftInvoice(BillingAccount $account, ?string $currency = null, ?array $subscriptionIds = null): Invoice
    {
        return $this->invoices->draftInvoice($account, $currency, $subscriptionIds);
    }

    /** Clone an invoice's header + lines into a fresh Draft (re-issue flow). */
    public function copyInvoice(Invoice $source): Invoice
    {
        return $this->invoices->copyInvoice($source);
    }

    /** Add a manual top-level line to a Draft invoice. */
    public function addLine(Invoice $invoice, string $title, Money $amount, ?string $description = null, ?string $group = null, LineKind $kind = LineKind::OneOff): InvoiceLine
    {
        return $this->invoices->addLine($invoice, $title, $amount, $description, $group, $kind);
    }

    /**
     * Add a line somebody typed: quantity, unit price and discount priced here
     * rather than by the caller. See ManualLine.
     */
    public function addManualLine(Invoice $invoice, ManualLine $line): InvoiceLine
    {
        return $this->invoices->addManualLine($invoice, $line);
    }

    /** Add a manual sub-line nested under an existing Draft invoice line. */
    public function addSubLine(InvoiceLine $parent, string $title, Money $amount, ?string $description = null, LineKind $kind = LineKind::Option): InvoiceLine
    {
        return $this->invoices->addSubLine($parent, $title, $amount, $description, $kind);
    }

    /** Remove a line from a Draft invoice (sub-lines cascade away). */
    public function removeLine(InvoiceLine $line): void
    {
        $this->invoices->removeLine($line);
    }

    /** Finalize a Draft invoice: send via the driver, set due date, fire InvoiceIssued. */
    public function finalizeInvoice(Invoice $draft): Invoice
    {
        return $this->invoices->finalizeInvoice($draft);
    }

    /** Record an inbound payment against an invoice and advance its state. */
    public function recordPayment(Invoice $invoice, Money $amount, ?string $reference = null): Payment
    {
        return $this->invoices->recordPayment($invoice, $amount, $reference);
    }

    /**
     * Take a payment back off the invoices it paid, leaving what is owed owed.
     * Reverses what the payment still holds after refunds, or $amount of it.
     *
     * @throws PaymentNotReversible
     */
    public function reversePayment(Payment $payment, string $reason, ?Money $amount = null): Payment
    {
        return $this->invoices->reversePayment($payment, $reason, $amount);
    }

    public function driver(): InvoiceDriver
    {
        return $this->invoices->driver();
    }

    /** Start a read-only quote (checkout rendering). No persistence. */
    public function quote(): QuoteBuilder
    {
        return app(QuoteBuilder::class);
    }

    /**
     * Qualified VIES check: validates an EU VAT id and, when trader details are
     * passed, returns VIES's registered name/address and per-field match flags
     * for a "details do not match" warning. The consultationNumber is your audit
     * reference. Tax computation uses the resolvers' own VIES check; this is for
     * the UI warning and the record.
     *
     * @param  array<string,string>  $trader  name, companyType, street, postalCode, city
     * @param  array<string,string>  $requester  countryCode, vatNumber
     */
    public function viesCheck(string $countryCode, string $vatNumber, array $trader = [], array $requester = []): ViesResult
    {
        return app(Vies::class)->check($countryCode, $vatNumber, $trader, $requester);
    }

    /** Begin a subscription. Pass the billable customer model. */
    public function subscribe(?Model $customer = null): SubscriptionBuilder
    {
        $builder = app(SubscriptionBuilder::class);

        return $customer ? $builder->for($customer) : $builder;
    }

    /**
     * Open a persisted, immutable order. Build the cart with add()/addon()/
     * option(), end with ->create() to store a pending Order, then pay or confirm
     * it later. No Subscription/Charge/Invoice exists until the order is paid.
     */
    public function createOrder(?Model $customer = null): OrderBuilder
    {
        $builder = app(OrderBuilder::class);

        return $customer ? $builder->for($customer) : $builder;
    }

    /** Pay an order in full and materialize its subscription + Paid invoice. */
    public function payOrder(Order $order, Money $amount, ?string $ref = null): Order
    {
        return app(OrderManager::class)->pay($order, $amount, $ref);
    }

    /** Convert a zero-total order with no payment (e.g. a fully trialed signup). */
    public function confirmOrder(Order $order): Order
    {
        return app(OrderManager::class)->confirm($order);
    }

    /**
     * Close a pending order as converted without materializing anything, for a
     * basket applied by other means (a reviewed plan change, say).
     *
     * @param  array<string,mixed>  $meta
     */
    public function completeOrder(Order $order, ?Subscription $subscription = null, array $meta = [], ?CarbonImmutable $at = null): Order
    {
        return app(OrderManager::class)->complete($order, $subscription, $meta, $at);
    }

    /** Materialize one frozen order line (by group) onto a subscription the host owns. */
    public function materializeLine(Order $order, string $group, Subscription $subscription, ?Model $resource = null, ?CarbonImmutable $at = null): SubscriptionItem
    {
        return app(OrderManager::class)->materializeLine($order, $group, $subscription, $resource, $at);
    }

    /**
     * Put a standing discount on a subscription item. It is spent one billed
     * period at a time from the next accrual: the period the item is in has
     * already been charged, and a charge that is on an invoice is not moved by
     * adding a discount behind it. Freeze one on an order line with
     * `OrderBuilder::discount()` to have the first period discounted too.
     */
    public function applyDiscount(SubscriptionItem $item, DiscountSpec $spec): Discount
    {
        return Models::query(Discount::class)->create([
            'subscription_id' => $item->subscription_id,
            'item_id' => $item->id,
            'kind' => $spec->kind,
            'percent' => $spec->percent,
            'amount_minor' => $spec->amountMinor,
            'currency' => $spec->currency,
            'target' => $spec->target,
            'label' => $spec->label,
            'terms_total' => $spec->terms,
            'terms_used' => 0,
            'state' => DiscountState::Active,
            'metadata' => $spec->metadata,
        ]);
    }

    /** Stop a discount before its terms are spent. Periods already billed stay as billed. */
    public function cancelDiscount(Discount $discount): Discount
    {
        $discount->cancel();

        return $discount;
    }

    /** Cancel a pending order. No-op once terminal. */
    public function cancelOrder(Order $order): Order
    {
        return app(OrderManager::class)->cancel($order);
    }

    /** Expire pending orders past their expiry. Returns the count. */
    public function expireOrders(?CarbonImmutable $at = null): int
    {
        return app(OrderManager::class)->expireDue($at);
    }

    /** Accrue the next cycle for all due items of a subscription (idempotent). $late Restart opens one period from $at on an item whose period ended before it. */
    public function renew(Subscription $sub, ?CarbonImmutable $at = null, ?LateRenewal $late = null): array
    {
        return app(SubscriptionManager::class)->renew($sub, $at, $late);
    }

    /**
     * Bill one item, addon or option a bespoke amount (and, on a usage price, unit rate) instead of its published price.
     *
     * @template T of SubscriptionItem|Addon|ItemOption
     *
     * @param  T  $item
     * @return T
     */
    public function overridePrice(SubscriptionItem|Addon|ItemOption $item, int $amountMinor, ?string $unitRate = null, ?string $usagePercent = null): SubscriptionItem|Addon|ItemOption
    {
        return app(SubscriptionManager::class)->overridePrice($item, $amountMinor, $unitRate, $usagePercent);
    }

    /**
     * Restate the running period's pending charges at what the item bills today
     * (a price agreed after the period accrued). Returns the charges that moved.
     *
     * @return list<Charge>
     */
    public function repriceAccrual(SubscriptionItem $item): array
    {
        return app(SubscriptionManager::class)->repriceAccrual($item);
    }

    /**
     * Back to the published price; the override row is kept for history.
     *
     * @template T of SubscriptionItem|Addon|ItemOption
     *
     * @param  T  $item
     * @return T
     */
    public function clearPriceOverride(SubscriptionItem|Addon|ItemOption $item): SubscriptionItem|Addon|ItemOption
    {
        return app(SubscriptionManager::class)->clearPriceOverride($item);
    }

    /** Move an item's period end, keeping the start; optionally charge an extension or refund a shortening at the full rate. */
    public function rebasePeriod(SubscriptionItem $item, CarbonImmutable $newEnd, bool $prorate = false, ?CarbonImmutable $at = null, ?DowngradePolicy $downgrade = null): SubscriptionItem
    {
        return app(SubscriptionManager::class)->rebasePeriod($item, $newEnd, $prorate, $at, $downgrade);
    }

    /** What rebasePeriod() would write, without writing it. */
    public function previewRebase(SubscriptionItem $item, CarbonImmutable $newEnd, ?CarbonImmutable $at = null): RebasePreview
    {
        return app(SubscriptionManager::class)->previewRebase($item, $newEnd, $at);
    }

    /** Bill an item from $from, before its running period too, where that period's charges were voided. The next renewal bills it. */
    public function billFrom(SubscriptionItem $item, CarbonImmutable $from): SubscriptionItem
    {
        return app(SubscriptionManager::class)->billFrom($item, $from);
    }

    /** The period billFrom() leaves for the next renewal to bill, writing nothing. Same guards. */
    public function previewBillFrom(SubscriptionItem $item, CarbonImmutable $from): Period
    {
        return app(SubscriptionManager::class)->previewBillFrom($item, $from);
    }

    /**
     * Settle the running period and open a new one from $at on the new price's term. Refund returns the unused value by credit note, Discard forfeits it.
     * $discounts End cancels the item's discounts at the switch; Keep (the default) carries their remaining terms onto the new term.
     */
    public function switchTerm(SubscriptionItem $item, Price $newPrice, ?CarbonImmutable $at = null, ?DowngradePolicy $downgrade = null, ?DiscountsOnSwitch $discounts = null, ?\Closure $extraPrice = null): SubscriptionItem
    {
        return app(SubscriptionManager::class)->switchTerm($item, $newPrice, $at, $downgrade, $discounts, $extraPrice);
    }

    /**
     * The billed charges of an item (period, options, addons) whose window runs
     * past $at, each with its invoice line and the part of it after $at that no
     * credit note has returned and no Discard change has given up. Usage and
     * discounts are not listed.
     *
     * @return list<UnusedCharge>
     */
    public function unusedCharges(SubscriptionItem $item, ?CarbonImmutable $at = null): array
    {
        return app(UnusedCharges::class)->for($item, $at);
    }

    /**
     * What a change that adds $full to each period of $item charges from $at,
     * one entry per paid period and before discounts: the arithmetic of a
     * prorated upgrade, a booked addon and a dearer option. Writes nothing.
     * `ChargeAccruer::changeLines()` takes the list and adds the discounts.
     *
     * @return list<WindowAmount>
     */
    public function previewChange(SubscriptionItem $item, Money $full, ?CarbonImmutable $at = null): array
    {
        return app(ChargeAccruer::class)->changeWindows($item, $full, $at ?? app(Clock::class)->now());
    }

    /**
     * What a change under Discard gives up of one origin of $item: the billed
     * value after $at, in every window already invoiced, above what $now (the
     * origin's new full-period amount, null for its removal) is worth there.
     * $originType and $originId are a charge's: `subscription_item`, `addon`
     * or `item_option` and that row's id.
     */
    public function forfeits(SubscriptionItem $item, string $originType, string $originId, ?Money $now = null, ?CarbonImmutable $at = null): Money
    {
        return Money::ofMinor(
            array_sum(app(UnusedCharges::class)->beyond($item, $originType, $originId, $now, $at)),
            $item->price->currency,
        );
    }

    /**
     * Names of the addons and options on $item with no price on $newPrice's
     * term: what a term change onto it would refuse with TermNotPriced.
     *
     * @return list<string>
     */
    public function unpricedOnTerm(SubscriptionItem $item, Price $newPrice): array
    {
        return app(SubscriptionManager::class)->unpricedOnTerm($item, $newPrice);
    }

    /**
     * $read's result with $item's addons and options priced on $newPrice's
     * term, as a term change onto it would leave them. Nothing is kept, so a
     * caller can quote a period on a term the item has not moved to yet.
     *
     * @template T
     *
     * @param  \Closure(): T  $read
     * @return T
     *
     * @throws TermNotPriced when one of them has no price on that term
     */
    public function withExtrasOnTerm(SubscriptionItem $item, Price $newPrice, \Closure $read, ?\Closure $extraPrice = null): mixed
    {
        return app(SubscriptionManager::class)->withExtrasOnTerm($item, $newPrice, $read, $extraPrice);
    }

    /** What switchTerm() would write, without writing it. */
    public function previewTermSwitch(SubscriptionItem $item, Price $newPrice, ?CarbonImmutable $at = null, ?DiscountsOnSwitch $discounts = null, ?\Closure $extraPrice = null): TermSwitchPreview
    {
        return app(SubscriptionManager::class)->previewTermSwitch($item, $newPrice, $at, $discounts, $extraPrice);
    }

    /** Drop a change `changePlan()` deferred to the renewal. */
    public function cancelPendingChange(SubscriptionItem $item): SubscriptionItem
    {
        return app(SubscriptionManager::class)->cancelPendingChange($item);
    }

    /** Switch an item's plan. Upgrade → prorated charge now; downgrade → defer or discard. $discounts is read by a deferred change onto another cycle; $recommit makes a deferred change start the new price's minimum term. */
    public function changePlan(SubscriptionItem $item, Price $newPrice, ?DowngradePolicy $downgrade = null, ?UpgradePolicy $upgrade = null, ?CarbonImmutable $at = null, ?DiscountsOnSwitch $discounts = null, bool $recommit = false, ?\Closure $extraPrice = null): SubscriptionItem
    {
        return app(SubscriptionManager::class)->changePlan($item, $newPrice, $downgrade, $upgrade, $at, $discounts, $recommit, $extraPrice);
    }

    /**
     * Cancel a subscription: 'now', 'period_end', or a specific boundary date.
     * $meta stores optional cancellation data (e.g. a reason) on the subscription.
     *
     * @param  array<string,mixed>  $meta
     */
    public function cancel(Subscription $sub, string|CarbonImmutable $at = 'period_end', ?CarbonImmutable $when = null, array $meta = []): Subscription
    {
        return app(SubscriptionManager::class)->cancel($sub, $at, $when, $meta);
    }

    /** The next cancellable term boundaries that satisfy the minimum term and the notice window. */
    public function cancellationOptions(Subscription $sub, int $count = 3): array
    {
        return app(SubscriptionManager::class)->cancellationOptions($sub, $count);
    }

    /** Whether cancelling $sub to $target marks it `cancel_refunds_unused`. */
    public function cancelRefundsUnused(Subscription $sub, CarbonImmutable $target): bool
    {
        return app(SubscriptionManager::class)->refundsUnused($sub, $target);
    }

    /** The moment the subscription stops being committed, or null where it was sold on no minimum term. */
    public function committedUntil(Subscription $sub): ?CarbonImmutable
    {
        return app(SubscriptionManager::class)->committedUntil($sub);
    }

    /** Enact scheduled cancellations whose boundary has passed. Run via meteric:run. */
    public function processDueCancellations(?CarbonImmutable $at = null, ?BillingAccount $account = null): int
    {
        return app(SubscriptionManager::class)->processDueCancellations($at, $account);
    }

    /** Suspend billing (state → paused). renew() accrues nothing while paused. */
    public function pause(Subscription $sub): Subscription
    {
        return app(SubscriptionManager::class)->pause($sub);
    }

    /** Resume billing (state → active) from $at (defaults to now). */
    public function resume(Subscription $sub, ?CarbonImmutable $at = null): Subscription
    {
        return app(SubscriptionManager::class)->resume($sub, $at);
    }

    /** Take back a cancellation that has taken effect (state canceled → active). */
    public function reactivate(Subscription $sub): Subscription
    {
        return app(SubscriptionManager::class)->reactivate($sub);
    }

    /** Mark overdue invoices past_due and fire InvoiceOverdue. Returns count. */
    public function markOverdue(?CarbonImmutable $at = null, ?BillingAccount $account = null): int
    {
        return app(SubscriptionManager::class)->markOverdue($at, $account);
    }

    /**
     * The billing tick `meteric:run` runs, limited to one account when given:
     * usage rollup, renewal, invoicing, collective invoicing, due cancellations,
     * overdue flags and order expiry.
     */
    public function runBilling(?BillingAccount $account = null, ?CarbonImmutable $at = null): BillingRunResult
    {
        return app(BillingRun::class)->run($account, $at);
    }

    /** Book an addon on an item (prorated). Group members are swapped, refunded or forfeited under $downgrade. */
    public function addAddon(SubscriptionItem $item, Price $price, ?string $group = null, float $qty = 1, ?CarbonImmutable $at = null, ?DowngradePolicy $downgrade = null): Addon
    {
        return app(ItemManager::class)->addAddon($item, $price, $group, $qty, $at, $downgrade);
    }

    /** Book an addon that bills $periods whole periods, the first with the item's next billing, and then ends. */
    public function addAddonForPeriods(SubscriptionItem $item, Price $price, int $periods, ?string $group = null, float $qty = 1, ?CarbonImmutable $at = null): Addon
    {
        return app(ItemManager::class)->addAddonForPeriods($item, $price, $periods, $group, $qty, $at);
    }

    /**
     * Remove an addon mid-cycle. Its unused value is refunded by credit note
     * under DowngradePolicy::Refund, or forfeited under DowngradePolicy::Discard.
     */
    public function removeAddon(Addon $addon, ?CarbonImmutable $at = null, ?DowngradePolicy $downgrade = null): void
    {
        app(ItemManager::class)->removeAddon($addon, $at, $downgrade);
    }

    /**
     * Remove a configurable option from an item. Its unused value is refunded by
     * credit note under DowngradePolicy::Refund, or forfeited under DowngradePolicy::Discard.
     */
    public function removeOption(SubscriptionItem $item, string $key, ?CarbonImmutable $at = null, ?DowngradePolicy $downgrade = null): void
    {
        app(ItemManager::class)->removeOption($item, $key, $at, $downgrade);
    }

    /** Change a booked addon's quantity, prorating the difference. */
    public function setAddonQuantity(Addon $addon, float $qty, ?CarbonImmutable $at = null, ?DowngradePolicy $downgrade = null): Addon
    {
        return app(ItemManager::class)->setAddonQuantity($addon, $qty, $at, $downgrade);
    }

    /** Set a configurable option (e.g. slots) on an item, prorating the delta. */
    public function setOption(SubscriptionItem $item, string $key, string $value, string $type, ?Price $price = null, float $qty = 1, ?CarbonImmutable $at = null, ?float $min = null, ?float $max = null, ?string $label = null, ?DowngradePolicy $downgrade = null): ItemOption
    {
        return app(ItemManager::class)->setOption($item, $key, $value, $type, $price, $qty, $at, $min, $max, $label, $downgrade);
    }

    /** Change an item's base quantity, prorating the difference. */
    public function setQuantity(SubscriptionItem $item, float $qty, ?CarbonImmutable $at = null, ?DowngradePolicy $downgrade = null): SubscriptionItem
    {
        return app(ItemManager::class)->setQuantity($item, $qty, $at, $downgrade);
    }

    /** Select a catalog product-option value (resolves its price + bounds). */
    public function chooseOption(SubscriptionItem $item, ProductOptionValue $value, float $qty = 1, ?CarbonImmutable $at = null, ?DowngradePolicy $downgrade = null, ?int $overrideMinor = null): ItemOption
    {
        return app(ItemManager::class)->chooseOption($item, $value, $qty, $at, $downgrade, $overrideMinor);
    }

    /** The current billing cycle window for an item (query your usage API for this range). */
    public function billingCycle(SubscriptionItem $item): ?Period
    {
        return $item->billingCycle();
    }

    /** Report metered usage for an item's dimension (idempotent on $key). */
    public function recordUsage(SubscriptionItem $item, string $dimension, float $quantity, ?CarbonImmutable $occurredAt = null, ?string $key = null): UsageRecord
    {
        return app(UsageRollup::class)->record($item, $dimension, $quantity, $occurredAt, $key);
    }

    /** Roll up an item's usage window into in-arrears charges. */
    public function rollupUsage(SubscriptionItem $item, Period $period): array
    {
        return app(UsageRollup::class)->rollup($item, $period);
    }

    /**
     * Move every billing record from one account to another: subscriptions,
     * invoices, orders, charges, payments and the ledger, plus the customer
     * morph frozen on the first three.
     *
     * For the host app that has decided two accounts are one customer. It moves
     * an ownership link and nothing else - no amount, no currency, no document
     * number and no state - so an issued invoice keeps its number, its lines and
     * its seal. Refuses the same account twice, an unsaved account, two
     * currencies, and an account that still has sub-accounts.
     *
     * @return array<string, int> rows moved, by table
     *
     * @throws AccountNotTransferable
     */
    public function transferAccount(BillingAccount $from, BillingAccount $to): array
    {
        return app(AccountTransfer::class)->move($from, $to);
    }
}
