<?php

declare(strict_types=1);

namespace Meteric\Facades;

use Brick\Money\Money;
use Illuminate\Support\Facades\Facade;
use Meteric\Contracts\InvoiceDriver;
use Meteric\Models\BillingAccount;
use Meteric\Models\Invoice;
use Meteric\Models\Payment;

/**
 * @method static string currencyForCountry(?string $country)
 * @method static list<string> currencies()
 * @method static \Meteric\Models\Charge charge(BillingAccount $account, Money $amount, string $title, ?string $group = null, ?string $description = null, \Meteric\Enums\LineKind $kind = \Meteric\Enums\LineKind::OneOff)
 * @method static ?Invoice invoicePending(BillingAccount $account, ?string $currency = null, bool $force = false)
 * @method static list<Invoice> invoiceAllPending(BillingAccount $account, bool $force = false)
 * @method static ?Invoice invoiceConsolidated(BillingAccount $payer, ?string $currency = null, bool $force = false)
 * @method static BillingAccount setInvoiceSchedule(BillingAccount $account, \Meteric\Enums\InvoiceSchedule $schedule, ?int $day = null, ?\Carbon\CarbonImmutable $at = null)
 * @method static BillingAccount setInvoiceSplit(BillingAccount $account, \Meteric\Enums\InvoiceSplit $split)
 * @method static list<Invoice> invoiceCollective(BillingAccount $account, ?\Carbon\CarbonImmutable $at = null)
 * @method static \Illuminate\Database\Eloquent\Builder<BillingAccount> dueForCollection(?\Carbon\CarbonImmutable $at = null)
 * @method static \Meteric\Models\CreditNote creditNote(Invoice $invoice, Money $amount, ?string $reason = null, array $meta = [])
 * @method static \Meteric\Models\CreditNote creditNoteLines(Invoice $invoice, array $lines, ?string $reason = null, array $meta = [])
 * @method static \Meteric\Models\Refund recordRefund(Payment $payment, Money $amount, ?\Meteric\Models\CreditNote $creditNote = null, ?string $reference = null)
 * @method static Invoice voidInvoice(Invoice $invoice, bool $voidCharges = false)
 * @method static Invoice createInvoice(BillingAccount $account, ?string $currency = null)
 * @method static Invoice draftInvoice(BillingAccount $account, ?string $currency = null)
 * @method static Invoice copyInvoice(Invoice $source)
 * @method static \Meteric\Models\InvoiceLine addLine(Invoice $invoice, string $title, Money $amount, ?string $description = null, ?string $group = null, \Meteric\Enums\LineKind $kind = \Meteric\Enums\LineKind::OneOff)
 * @method static \Meteric\Models\InvoiceLine addManualLine(Invoice $invoice, \Meteric\Invoicing\ManualLine $line)
 * @method static \Meteric\Models\InvoiceLine addSubLine(\Meteric\Models\InvoiceLine $parent, string $title, Money $amount, ?string $description = null, \Meteric\Enums\LineKind $kind = \Meteric\Enums\LineKind::Option)
 * @method static void removeLine(\Meteric\Models\InvoiceLine $line)
 * @method static Invoice finalizeInvoice(Invoice $draft)
 * @method static Payment recordPayment(Invoice $invoice, Money $amount, ?string $reference = null)
 * @method static Payment reversePayment(Payment $payment, string $reason)
 * @method static InvoiceDriver driver()
 * @method static \Meteric\Quoting\QuoteBuilder quote()
 * @method static \Meteric\Tax\Vies\ViesResult viesCheck(string $countryCode, string $vatNumber, array $trader = [], array $requester = [])
 * @method static \Meteric\Subscriptions\SubscriptionBuilder subscribe(?\Illuminate\Database\Eloquent\Model $customer = null)
 * @method static \Meteric\Subscriptions\OrderBuilder createOrder(?\Illuminate\Database\Eloquent\Model $customer = null)
 * @method static \Meteric\Models\Order payOrder(\Meteric\Models\Order $order, Money $amount, ?string $ref = null)
 * @method static \Meteric\Models\Order confirmOrder(\Meteric\Models\Order $order)
 * @method static \Meteric\Models\Order completeOrder(\Meteric\Models\Order $order, ?\Meteric\Models\Subscription $subscription = null, array $meta = [], ?\Carbon\CarbonImmutable $at = null)
 * @method static \Meteric\Models\SubscriptionItem materializeLine(\Meteric\Models\Order $order, string $group, \Meteric\Models\Subscription $subscription, ?\Illuminate\Database\Eloquent\Model $resource = null, ?\Carbon\CarbonImmutable $at = null)
 * @method static \Meteric\Models\Discount applyDiscount(\Meteric\Models\SubscriptionItem $item, \Meteric\Pricing\DiscountSpec $spec)
 * @method static \Meteric\Models\Discount cancelDiscount(\Meteric\Models\Discount $discount)
 * @method static \Meteric\Models\Order cancelOrder(\Meteric\Models\Order $order)
 * @method static int expireOrders(?\Carbon\CarbonImmutable $at = null)
 * @method static array renew(\Meteric\Models\Subscription $sub, ?\Carbon\CarbonImmutable $at = null, ?\Meteric\Enums\LateRenewal $late = null)
 * @method static \Meteric\Models\SubscriptionItem overridePrice(\Meteric\Models\SubscriptionItem $item, int $amountMinor, ?string $unitRate = null, ?string $usagePercent = null)
 * @method static list<\Meteric\Models\Charge> repriceAccrual(\Meteric\Models\SubscriptionItem $item)
 * @method static \Meteric\Models\SubscriptionItem clearPriceOverride(\Meteric\Models\SubscriptionItem $item)
 * @method static \Meteric\Models\SubscriptionItem rebasePeriod(\Meteric\Models\SubscriptionItem $item, \Carbon\CarbonImmutable $newEnd, bool $prorate = false, ?\Carbon\CarbonImmutable $at = null, ?\Meteric\Enums\DowngradePolicy $downgrade = null)
 * @method static \Meteric\Subscriptions\RebasePreview previewRebase(\Meteric\Models\SubscriptionItem $item, \Carbon\CarbonImmutable $newEnd, ?\Carbon\CarbonImmutable $at = null)
 * @method static \Meteric\Models\SubscriptionItem switchTerm(\Meteric\Models\SubscriptionItem $item, \Meteric\Models\Price $newPrice, ?\Carbon\CarbonImmutable $at = null, ?\Meteric\Enums\DowngradePolicy $downgrade = null, ?\Meteric\Enums\DiscountsOnSwitch $discounts = null, ?\Closure $extraPrice = null)
 * @method static list<\Meteric\Charges\UnusedCharge> unusedCharges(\Meteric\Models\SubscriptionItem $item, ?\Carbon\CarbonImmutable $at = null)
 * @method static list<\Meteric\Charges\WindowAmount> previewChange(\Meteric\Models\SubscriptionItem $item, \Brick\Money\Money $full, ?\Carbon\CarbonImmutable $at = null)
 * @method static \Brick\Money\Money forfeits(\Meteric\Models\SubscriptionItem $item, string $originType, string $originId, ?\Brick\Money\Money $now = null, ?\Carbon\CarbonImmutable $at = null)
 * @method static list<string> unpricedOnTerm(\Meteric\Models\SubscriptionItem $item, \Meteric\Models\Price $newPrice)
 * @method static mixed withExtrasOnTerm(\Meteric\Models\SubscriptionItem $item, \Meteric\Models\Price $newPrice, \Closure $read, ?\Closure $extraPrice = null)
 * @method static \Meteric\Subscriptions\TermSwitchPreview previewTermSwitch(\Meteric\Models\SubscriptionItem $item, \Meteric\Models\Price $newPrice, ?\Carbon\CarbonImmutable $at = null, ?\Meteric\Enums\DiscountsOnSwitch $discounts = null, ?\Closure $extraPrice = null)
 * @method static \Meteric\Models\SubscriptionItem cancelPendingChange(\Meteric\Models\SubscriptionItem $item)
 * @method static \Meteric\Models\SubscriptionItem changePlan(\Meteric\Models\SubscriptionItem $item, \Meteric\Models\Price $newPrice, ?\Meteric\Enums\DowngradePolicy $downgrade = null, ?\Meteric\Enums\UpgradePolicy $upgrade = null, ?\Carbon\CarbonImmutable $at = null, ?\Meteric\Enums\DiscountsOnSwitch $discounts = null, bool $recommit = false, ?\Closure $extraPrice = null)
 * @method static \Meteric\Models\Subscription cancel(\Meteric\Models\Subscription $sub, \Carbon\CarbonImmutable|string $at = 'period_end', ?\Carbon\CarbonImmutable $when = null, array $meta = [])
 * @method static array cancellationOptions(\Meteric\Models\Subscription $sub, int $count = 3)
 * @method static bool cancelRefundsUnused(\Meteric\Models\Subscription $sub, \Carbon\CarbonImmutable $target)
 * @method static ?\Carbon\CarbonImmutable committedUntil(\Meteric\Models\Subscription $sub)
 * @method static int processDueCancellations(?\Carbon\CarbonImmutable $at = null, ?BillingAccount $account = null)
 * @method static \Meteric\Models\Subscription pause(\Meteric\Models\Subscription $sub)
 * @method static \Meteric\Models\Subscription resume(\Meteric\Models\Subscription $sub, ?\Carbon\CarbonImmutable $at = null)
 * @method static \Meteric\Models\Subscription reactivate(\Meteric\Models\Subscription $sub)
 * @method static int markOverdue(?\Carbon\CarbonImmutable $at = null, ?BillingAccount $account = null)
 * @method static \Meteric\Subscriptions\BillingRunResult runBilling(?BillingAccount $account = null, ?\Carbon\CarbonImmutable $at = null)
 * @method static \Meteric\Models\Addon addAddon(\Meteric\Models\SubscriptionItem $item, \Meteric\Models\Price $price, ?string $group = null, float $qty = 1.0, ?\Carbon\CarbonImmutable $at = null, ?\Meteric\Enums\DowngradePolicy $downgrade = null)
 * @method static \Meteric\Models\Addon addAddonForPeriods(\Meteric\Models\SubscriptionItem $item, \Meteric\Models\Price $price, int $periods, ?string $group = null, float $qty = 1.0, ?\Carbon\CarbonImmutable $at = null)
 * @method static void removeAddon(\Meteric\Models\Addon $addon, ?\Carbon\CarbonImmutable $at = null, ?\Meteric\Enums\DowngradePolicy $downgrade = null)
 * @method static \Meteric\Models\Addon setAddonQuantity(\Meteric\Models\Addon $addon, float $qty, ?\Carbon\CarbonImmutable $at = null, ?\Meteric\Enums\DowngradePolicy $downgrade = null)
 * @method static \Meteric\Models\ItemOption setOption(\Meteric\Models\SubscriptionItem $item, string $key, string $value, string $type, ?\Meteric\Models\Price $price = null, float $qty = 1.0, ?\Carbon\CarbonImmutable $at = null, ?float $min = null, ?float $max = null, ?string $label = null, ?\Meteric\Enums\DowngradePolicy $downgrade = null)
 * @method static void removeOption(\Meteric\Models\SubscriptionItem $item, string $key, ?\Carbon\CarbonImmutable $at = null, ?\Meteric\Enums\DowngradePolicy $downgrade = null)
 * @method static \Meteric\Models\SubscriptionItem setQuantity(\Meteric\Models\SubscriptionItem $item, float $qty, ?\Carbon\CarbonImmutable $at = null, ?\Meteric\Enums\DowngradePolicy $downgrade = null)
 * @method static \Meteric\Models\ItemOption chooseOption(\Meteric\Models\SubscriptionItem $item, \Meteric\Models\ProductOptionValue $value, float $qty = 1.0, ?\Carbon\CarbonImmutable $at = null, ?\Meteric\Enums\DowngradePolicy $downgrade = null, ?int $overrideMinor = null)
 * @method static ?\Meteric\Support\Period billingCycle(\Meteric\Models\SubscriptionItem $item)
 * @method static \Meteric\Models\UsageRecord recordUsage(\Meteric\Models\SubscriptionItem $item, string $dimension, float $quantity, ?\Carbon\CarbonImmutable $occurredAt = null, ?string $key = null)
 * @method static array rollupUsage(\Meteric\Models\SubscriptionItem $item, \Meteric\Support\Period $period)
 * @method static array<string, int> transferAccount(BillingAccount $from, BillingAccount $to)
 *
 * @see \Meteric\Meteric
 */
final class Meteric extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Meteric\Meteric::class;
    }
}
