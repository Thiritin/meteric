<?php

declare(strict_types=1);

namespace Meteric\Pricing;

use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Meteric\Anchoring\PeriodPlanner;
use Meteric\Anchoring\PlannedPeriod;
use Meteric\Contracts\TaxResolver;
use Meteric\Enums\AnchorMode;
use Meteric\Enums\BillingMode;
use Meteric\Enums\DiscountTarget;
use Meteric\Enums\FirstPeriodPolicy;
use Meteric\Enums\LineKind;
use Meteric\Enums\PricePurpose;
use Meteric\Enums\PricingModel;
use Meteric\Models\Price;
use Meteric\Models\Product;
use Meteric\Proration\Prorator;
use Meteric\Quoting\Quote;
use Meteric\Quoting\QuoteLine;
use Meteric\Quoting\TermQuote;
use Meteric\Support\Period;
use Meteric\Tax\TaxContext;

/**
 * Prices a checkout cart and freezes it: it runs the same planner / prorator /
 * tax stack that real billing uses, then returns the array written verbatim to
 * the Order's `contents` jsonb. Because the amounts are frozen at this moment,
 * the eventual invoice matches the order even if the catalog price later moves.
 *
 * The returned shape per cart row:
 *  product_id, price_id, quantity, label, group, resource_type, resource_id,
 *  amount_minor (frozen due-now base amount), setup_minor (the base price's
 *  one-time setup fee), kind (frozen LineKind), covers [iso,iso]|null,
 *  addons[], options[], discounts[].
 */
final class CheckoutPricer
{
    public function __construct(
        private PeriodPlanner $planner,
        private Prorator $prorator,
        private TaxResolver $tax,
        private TermSheet $sheet,
    ) {}

    /**
     * @param  list<array{price:Price,qty:float,resource:?Model,label:?string,group:?string,addons:list<array{price:Price,group:?string,qty:float}>,options:list<array{key:string,value:string,type:string,price:?Price,qty:float,min:?float,max:?float,label:?string}>,discounts?:list<DiscountSpec>,override_minor?:int,override_unit_rate?:?string,override_usage_percent?:?string}>  $cart
     */
    public function price(
        array $cart,
        string $currency,
        CarbonImmutable $at,
        AnchorMode $anchorMode,
        ?int $anchorDay,
        FirstPeriodPolicy $firstPeriod,
        int $trialDays,
        TaxContext $taxContext,
    ): FrozenCart {
        $terms = new CheckoutTerms($currency, $at, $anchorMode, $anchorDay, $firstPeriod, $trialDays, $taxContext);

        $rows = array_map(fn (array $row): PricedRow => $this->priceRow($row, $terms), $cart);

        return $this->freeze($rows, $terms);
    }

    /**
     * The cart's quote, then one quote per variant: the cart with its last row
     * replaced by the variant, which adds addons, options or discounts to that
     * row and changes nothing else. The rows before it and the last row's own
     * line are priced once, so a variant costs only what it adds.
     *
     * @param  non-empty-list<array<string,mixed>>  $cart
     * @param  array<array-key,array<string,mixed>>  $variants  each a last row, shaped like a cart row
     * @return array{0:Quote,1:array<array-key,Quote>}
     */
    public function quoteVariants(
        array $cart,
        array $variants,
        string $currency,
        CarbonImmutable $at,
        AnchorMode $anchorMode,
        ?int $anchorDay,
        FirstPeriodPolicy $firstPeriod,
        int $trialDays,
        TaxContext $taxContext,
    ): array {
        $terms = new CheckoutTerms($currency, $at, $anchorMode, $anchorDay, $firstPeriod, $trialDays, $taxContext);

        $last = array_pop($cart);
        $rows = array_map(fn (array $row): PricedRow => $this->priceRow($row, $terms), $cart);
        $basis = $this->basis($last, $terms);
        $quote = fn (array $row): Quote => $this->quote([...$rows, $this->assemble($row, $basis, $terms)], $terms);

        return [$quote($last), array_map($quote, $variants)];
    }

    /**
     * The terms of each product, each with the quote `price()` gives a cart
     * holding that term alone at quantity one. A term billed in advance for one
     * whole first period at a flat or per-unit price takes its amounts from the
     * sheet's statement; any other is priced as a cart row.
     *
     * @param  iterable<Product>  $products
     * @return array<string,list<TermQuote>> by product id, each list in `Product::terms()` order
     */
    public function quoteTerms(
        iterable $products,
        PricePurpose $purpose,
        string $currency,
        CarbonImmutable $at,
        AnchorMode $anchorMode,
        ?int $anchorDay,
        FirstPeriodPolicy $firstPeriod,
        int $trialDays,
        TaxContext $taxContext,
    ): array {
        $terms = new CheckoutTerms($currency, $at, $anchorMode, $anchorDay, $firstPeriod, $trialDays, $taxContext);
        $plans = [];
        $quotes = [];

        foreach ($this->sheet->read($products, $currency, $purpose, $taxContext) as $productId => $sheet) {
            foreach ($sheet as $term) {
                $quotes[$productId][] = new TermQuote($term->price, function () use ($term, $terms, &$plans): Quote {
                    $price = $term->price;
                    $row = ['price' => $price, 'qty' => 1.0, 'resource' => null, 'label' => null, 'group' => null, 'addons' => [], 'options' => [], 'discounts' => []];
                    $plan = $plans[$price->interval->value.':'.$price->interval_count]
                        ??= $this->planner->plan($terms->at, $price->recurrence(), $terms->anchorMode, $terms->anchorDay, $terms->firstPeriod);
                    $basis = $this->sheetBasis($term, $plan->charges, $plan->ongoing, $terms);

                    return $this->quote([$basis === null ? $this->priceRow($row, $terms) : $this->assemble($row, $basis, $terms)], $terms);
                });
            }
        }

        return $quotes;
    }

    /**
     * `basis()` for a sheet term from the figures its statement worked out, or
     * null where the term needs the planner's proration, a tier table, a trial
     * or postpaid billing, which only `basis()` prices.
     *
     * @param  list<PlannedPeriod>  $charges
     */
    private function sheetBasis(SheetTerm $term, array $charges, ?Period $ongoing, CheckoutTerms $terms): ?RowBasis
    {
        $price = $term->price;
        $tiered = in_array($price->pricing_model, [PricingModel::Volume, PricingModel::Tiered], true) && ($price->tiers ?? []) !== [];

        if ($terms->trialing() || $tiered || $price->pricing_model->isUsageBased() || $this->inArrears($price)
            || count($charges) !== 1 || $charges[0]->free || $charges[0]->prorated) {
            return null;
        }

        $money = fn (int $minor): Money => Money::ofMinor($minor, $terms->currency);
        $full = $money($term->fullMinor);
        $setup = $price->hasSetupFee() ? $price->setupFee() : $terms->zero();
        $tax = $term->taxMinor === null ? $this->taxOn([$full], $terms) : $money($term->taxMinor);
        $label = $price->product->name ?? 'Item';

        return new RowBasis(
            price: $price,
            full: $full,
            dueNow: $full,
            kind: $charges[0]->kind,
            covers: $charges[0]->period,
            ongoing: $ongoing,
            usage: false,
            arrears: false,
            setup: $setup,
            setupTax: $term->setupTaxMinor === null ? $this->taxOn([$setup], $terms) : $money($term->setupTaxMinor),
            recurringTax: $tax,
            label: $label,
            line: new QuoteLine($label, $charges[0]->kind, 1.0, $full, $tax, covers: $charges[0]->period),
        );
    }

    /**
     * Price one cart row: the frozen base amount plus its addons and options,
     * the display line with tax, and the deltas the cart totals fold up.
     *
     * @param  array{price:Price,qty:float,resource:?Model,label:?string,group:?string,addons:list<array{price:Price,group:?string,qty:float}>,options:list<array{key:string,value:string,type:string,price:?Price,qty:float,min:?float,max:?float,label:?string}>,discounts?:list<DiscountSpec>,override_minor?:int,override_unit_rate?:?string,override_usage_percent?:?string}  $row
     */
    private function priceRow(array $row, CheckoutTerms $terms): PricedRow
    {
        return $this->assemble($row, $this->basis($row, $terms), $terms);
    }

    /**
     * The row's base line, setup fee and periods, none of which its addons,
     * options or discounts move.
     *
     * @param  array<string,mixed>  $row
     */
    private function basis(array $row, CheckoutTerms $terms): RowBasis
    {
        $zero = $terms->zero();
        $price = $row['price'];
        $qty = $row['qty'];
        $override = $row['override_minor'] ?? null;

        // Unsaved, so a quote persists nothing; the line keeps the catalog price's id.
        if ($override !== null) {
            $price = $price->override($override, $row['override_unit_rate'] ?? null, $row['override_usage_percent'] ?? null);
        }

        [$dueNow, $kind, $covers, $ongoing, $usage] = $this->priceBase($price, $qty, $terms);

        $full = $price->amountFor($qty);
        $setup = $price->hasSetupFee() ? $price->setupFee() : $zero;
        $arrears = $this->inArrears($price);
        $label = $row['label'] ?? $price->product->name ?? 'Item';
        $baseParts = $arrears ? [] : [$dueNow];

        return new RowBasis(
            price: $price,
            full: $full,
            dueNow: $dueNow,
            kind: $kind,
            covers: $covers,
            ongoing: $ongoing,
            usage: $usage,
            arrears: $arrears,
            setup: $setup,
            setupTax: $this->taxOn([$setup], $terms),
            recurringTax: $price->isRecurring() ? $this->taxOn([$full], $terms) : null,
            label: $label,
            line: new QuoteLine($label, $kind, $qty, $this->sum($baseParts, $terms), $this->taxOn($baseParts, $terms), covers: $covers),
        );
    }

    /**
     * The row on its basis: its addons and options priced and taxed one
     * charge at a time, as the invoice raises them, and its discounts on the
     * totals they make.
     *
     * @param  array<string,mixed>  $row
     */
    private function assemble(array $row, RowBasis $basis, CheckoutTerms $terms): PricedRow
    {
        $price = $basis->price;

        $addons = array_map(
            fn (array $addon): array => $this->priceAddon($addon, $basis->full, $terms),
            $row['addons'],
        );
        $options = array_map(
            fn (array $option): array => $this->priceOption($option, $price, $terms),
            $row['options'],
        );

        // The parts of the row, one per charge the order raises: the invoice
        // taxes and rounds each on its own line, so the basis's own parts keep
        // the tax they were given and only the extras add theirs.
        $extras = $this->amounts([...$addons, ...$options], 'amount_minor', $terms);
        $extraSetups = $this->amounts([...$addons, ...$options], 'setup_minor', $terms);
        $dueParts = [$basis->dueNow, ...$extras];
        $setupParts = [$basis->setup, ...$extraSetups];
        // Ongoing per-period price (display only): full base + full extras.
        $recurringParts = $price->isRecurring() ? [$basis->full, ...$extras] : [];

        if ($basis->arrears) {
            $addons = array_map(fn (array $a): array => ['amount_minor' => 0] + $a, $addons);
            $options = array_map(fn (array $o): array => ['amount_minor' => 0] + $o, $options);
            $dueParts = [];
        }

        $rowDueNow = $this->sum($dueParts, $terms);
        $rowSetup = $this->sum($setupParts, $terms);
        $recurring = $this->sum($recurringParts, $terms);

        // One line per addon and option, as the invoice carries them.
        $extraLines = [];

        foreach ($addons as $i => $addon) {
            $extraLines[] = $this->extraLine($row['addons'][$i]['price']->product->name ?? 'Addon', LineKind::Addon, $addon, $basis->covers, $terms);
        }

        foreach ($options as $option) {
            $extraLines[] = $this->extraLine($option['label'] ?? ucfirst($option['key']), LineKind::Option, $option, $basis->covers, $terms);
        }

        $discounts = $this->priceDiscounts($row['discounts'] ?? [], $rowDueNow, $rowSetup, $recurring, $price, $basis->ongoing, $terms);

        return new PricedRow(
            content: [
                'product_id' => $price->product_id,
                ...$this->priceKeys($price),
                'quantity' => $row['qty'],
                'label' => $row['label'] ?? null,
                'group' => $row['group'] ?? null,
                'resource_type' => $row['resource']?->getMorphClass(),
                'resource_id' => $row['resource'] !== null ? (string) $row['resource']->getKey() : null,
                'amount_minor' => $basis->dueNow->getMinorAmount()->toInt(),
                'setup_minor' => $basis->setup->getMinorAmount()->toInt(),
                'kind' => $basis->kind->value,
                'covers' => $basis->covers?->toArray(),
                'addons' => $addons,
                'options' => $options,
                'discounts' => $discounts['frozen'],
            ],
            line: $basis->line,
            extraLines: array_values(array_filter($extraLines)),
            dueNow: $rowDueNow->plus($rowSetup)->minus($discounts['off']),
            recurring: $recurring,
            interval: $price->isRecurring() ? $price->interval?->value : null,
            intervalCount: $price->isRecurring() ? $price->interval_count : null,
            nextChargeAt: $price->isRecurring() ? $basis->ongoing?->end : null,
            estimated: $basis->usage,
            setupLine: $rowSetup->isPositive()
                ? new QuoteLine($basis->label.' setup', LineKind::Setup, 1, $rowSetup, $basis->setupTax->plus($this->taxOn($extraSetups, $terms)))
                : null,
            discountLines: $discounts['lines'],
            recurringDiscount: $discounts['recurring'],
            discountUntil: $discounts['until'],
            discountOpenEnded: $discounts['open_ended'],
            recurringTax: $basis->recurringTax === null ? $terms->zero() : $basis->recurringTax->plus($this->taxOn($extras, $terms)),
        );
    }

    /**
     * @param  list<array<string,mixed>>  $extras
     * @return list<Money>
     */
    private function amounts(array $extras, string $key, CheckoutTerms $terms): array
    {
        return array_map(fn (array $extra): Money => Money::ofMinor($extra[$key], $terms->currency), $extras);
    }

    /** @param array{quantity:float,amount_minor:int} $extra */
    private function extraLine(string $label, LineKind $kind, array $extra, ?Period $covers, CheckoutTerms $terms): ?QuoteLine
    {
        $amount = Money::ofMinor($extra['amount_minor'], $terms->currency);

        return $amount->isZero() ? null : new QuoteLine($label, $kind, (float) $extra['quantity'], $amount, $this->taxOn([$amount], $terms), covers: $covers);
    }

    /** @param list<Money> $parts */
    private function sum(array $parts, CheckoutTerms $terms): Money
    {
        return array_reduce($parts, fn (Money $carry, Money $part): Money => $carry->plus($part), $terms->zero());
    }

    /**
     * Tax on each part, then summed, as LineComposer does per invoice line.
     * Taxing the sum instead rounds once and can miss the invoice by a cent.
     *
     * @param  list<Money>  $parts
     */
    private function taxOn(array $parts, CheckoutTerms $terms): Money
    {
        $charged = array_values(array_filter($parts, fn (Money $part): bool => ! $part->isZero()));

        return $this->sum(array_map(fn (Money $part): Money => $this->tax->resolve($part, $terms->taxContext)->amount, $charged), $terms);
    }

    /**
     * Price a row's discounts. Each applies to what is left after the ones
     * before it, so a stack can zero a line but never invert it, and the frozen
     * `reduce_minor` is the figure the converter raises as a charge.
     *
     * `recurring` is what comes off a full ongoing period once the first billed
     * one has passed, and `until` the end of the last period a finite discount
     * covers: AGB §6.12 needs the regular price and the switchover date beside
     * the promotional one.
     *
     * @param  list<DiscountSpec>  $specs
     * @return array{frozen:list<array<string,mixed>>,lines:list<QuoteLine>,off:Money,recurring:Money,until:?CarbonImmutable,open_ended:bool}
     */
    private function priceDiscounts(array $specs, Money $rowDueNow, Money $rowSetup, Money $recurring, Price $price, ?Period $ongoing, CheckoutTerms $terms): array
    {
        $zero = $terms->zero();
        $frozen = [];
        $lines = [];
        $off = $zero;
        $lineLeft = $rowDueNow;
        $setupLeft = $rowSetup;
        $recurringLeft = $recurring;
        $recurringOff = $zero;
        $until = null;
        $openEnded = false;

        foreach ($specs as $spec) {
            if ($spec->target === DiscountTarget::Setup) {
                $take = $spec->reduce($setupLeft);
                $setupLeft = $setupLeft->minus($take);
            } else {
                $take = $spec->reduce($lineLeft);
                $lineLeft = $lineLeft->minus($take);

                // The first billed period is spent at checkout, so a one-term
                // discount does not reach the ongoing price at all.
                if ($spec->terms === null || $spec->terms > 1) {
                    $recurringOff = $recurringOff->plus($spec->reduce($recurringLeft));
                    $recurringLeft = $recurring->minus($recurringOff);

                    if ($spec->terms === null) {
                        $openEnded = true;
                    } else {
                        $end = $this->lastDiscounted($spec->terms, $price, $ongoing);
                        $until = $until === null || ($end !== null && $end > $until) ? $end : $until;
                    }
                }
            }

            $off = $off->plus($take);
            $frozen[] = $spec->toArray() + ['reduce_minor' => $take->getMinorAmount()->toInt()];

            if ($take->isPositive()) {
                $negative = $take->negated();
                $lines[] = new QuoteLine($spec->label, LineKind::Discount, 1, $negative, $this->tax->resolve($negative, $terms->taxContext)->amount);
            }
        }

        return [
            'frozen' => $frozen,
            'lines' => $lines,
            'off' => $off,
            'recurring' => $recurringOff,
            'until' => $openEnded ? null : $until,
            'open_ended' => $openEnded,
        ];
    }

    /** End of the last period a discount of `$terms` billed periods covers. */
    private function lastDiscounted(int $terms, Price $price, ?Period $ongoing): ?CarbonImmutable
    {
        if ($ongoing === null || ! $price->isRecurring()) {
            return null;
        }

        $recurrence = $price->recurrence();
        $period = $ongoing;

        for ($i = 1; $i < $terms; $i++) {
            $period = $recurrence->after($period);
        }

        return $period->end;
    }

    /**
     * Fold the priced rows into the frozen cart: the quote and its totals.
     *
     * @param  list<PricedRow>  $rows
     */
    private function freeze(array $rows, CheckoutTerms $terms): FrozenCart
    {
        $quote = $this->quote($rows, $terms);

        return new FrozenCart(
            contents: array_map(fn (PricedRow $r): array => $r->content, $rows),
            subtotalMinor: $quote->dueNowSubtotal->getMinorAmount()->toInt(),
            taxMinor: $quote->dueNowTax->getMinorAmount()->toInt(),
            totalMinor: $quote->dueNowTotal->getMinorAmount()->toInt(),
            recurringTotalMinor: $quote->recurringTotal->getMinorAmount()->toInt(),
            quote: $quote,
            quoteSnapshot: $quote->toArray(),
        );
    }

    /**
     * Fold the priced rows into the quote.
     *
     * @param  list<PricedRow>  $rows
     */
    private function quote(array $rows, CheckoutTerms $terms): Quote
    {
        $zero = $terms->zero();

        $subtotal = array_reduce($rows, fn (Money $c, PricedRow $r) => $c->plus($r->dueNow), $zero);
        $recurring = array_reduce($rows, fn (Money $c, PricedRow $r) => $c->plus($r->recurring), $zero);
        $recurringTax = array_reduce($rows, fn (Money $c, PricedRow $r) => $c->plus($r->recurringTax ?? $zero), $zero);
        $setup = $zero;
        $lines = [];
        foreach ($rows as $row) {
            $lines[] = $row->line;
            array_push($lines, ...$row->extraLines);
            if ($row->setupLine !== null) {
                $lines[] = $row->setupLine;
                $setup = $setup->plus($row->setupLine->amount);
            }
            foreach ($row->discountLines as $discountLine) {
                $lines[] = $discountLine;
            }
        }
        $taxTotal = array_reduce($lines, fn (Money $c, QuoteLine $l) => $c->plus($l->tax), $zero);

        $interval = null;
        $intervalCount = null;
        $nextChargeAt = null;
        $estimated = false;
        $recurringDiscount = $zero;
        $discountUntil = null;
        $openEnded = false;
        foreach ($rows as $row) {
            $interval ??= $row->interval;
            $intervalCount ??= $row->intervalCount;
            $estimated = $estimated || $row->estimated;
            $recurringDiscount = $recurringDiscount->plus($row->recurringDiscount ?? $zero);
            $openEnded = $openEnded || $row->discountOpenEnded;
            if ($row->discountUntil !== null) {
                $discountUntil = $discountUntil === null ? $row->discountUntil : max($discountUntil, $row->discountUntil);
            }
            if ($row->nextChargeAt !== null) {
                $nextChargeAt = $nextChargeAt === null ? $row->nextChargeAt : min($nextChargeAt, $row->nextChargeAt);
            }
        }

        return new Quote(
            currency: $terms->currency,
            dueNowSubtotal: $subtotal,
            dueNowTax: $taxTotal,
            dueNowTotal: $subtotal->plus($taxTotal),
            recurringTotal: $recurring,
            interval: $interval,
            intervalCount: $intervalCount,
            nextChargeAt: $nextChargeAt,
            lines: $lines,
            estimated: $estimated,
            dueNowSetup: $setup,
            recurringDiscount: $recurringDiscount,
            discountUntil: $openEnded ? null : $discountUntil,
            recurringTax: $recurringTax,
        );
    }

    private function inArrears(Price $price): bool
    {
        return $price->billing_mode === BillingMode::InArrears && $price->isRecurring() && ! $price->pricing_model->isUsageBased();
    }

    /**
     * Frozen due-now for a base line. Mirrors SubscriptionBuilder::addItem:
     *  - usage: bills in arrears, nothing due now (estimated quote).
     *  - one-off: a single immediate charge.
     *  - recurring (trial): nothing now, first renewal bills it.
     *  - recurring: the planner's first-period charge(s), prorated as billed.
     *
     * @return array{0:Money,1:LineKind,2:?Period,3:?Period,4:bool} due-now, kind, covers, ongoing, isUsage
     */
    private function priceBase(Price $price, float $qty, CheckoutTerms $terms): array
    {
        $zero = $terms->zero();
        $full = $price->amountFor($qty);

        if ($price->pricing_model->isUsageBased()) {
            return [$zero, LineKind::Usage, null, null, true];
        }

        if (! $price->isRecurring()) {
            return [$full, LineKind::OneOff, null, null, false];
        }

        $plan = $this->planner->plan($terms->at, $price->recurrence(), $terms->anchorMode, $terms->anchorDay, $terms->firstPeriod);

        if ($terms->trialing()) {
            // Trial: reserve nothing now; the ongoing period drives the first renewal.
            return [$zero, LineKind::Recurring, null, $plan->ongoing, false];
        }
        if ($this->inArrears($price)) {
            // Billed when the first period ends, so nothing is due now.
            return [$zero, LineKind::Recurring, null, ($plan->charges !== [] ? $plan->charges[0]->period : $plan->ongoing), false];
        }

        $dueNow = $zero;
        $kind = LineKind::Recurring;
        $covers = null;
        foreach ($plan->charges as $pp) {
            $amount = $pp->free ? $zero : ($pp->prorated ? $this->prorate($pp, $price, $full) : $full);
            $dueNow = $dueNow->plus($amount);
            $kind = $pp->kind;
            $covers = $pp->period;
        }

        return [$dueNow, $kind, $covers, $plan->ongoing, false];
    }

    /**
     * Frozen addon line. At signup the addon's first period equals the base's
     * ongoing cycle starting at `at`, so the prorated amount is the full first
     * period — exactly what the accruer bills on convert. Relative addons freeze
     * a percentage of the base's full period amount.
     *
     * @param  array{price:Price,group:?string,qty:float}  $addon
     * @return array{product_id:string,price_id:string,group_key:?string,quantity:float,amount_minor:int,setup_minor:int}
     */
    private function priceAddon(array $addon, Money $base, CheckoutTerms $terms): array
    {
        $price = $addon['price'];
        $qty = $addon['qty'];
        $full = $price->isRelative() ? $price->amountOfBase($base) : $price->amountForQuantity($qty);
        $dueNow = $terms->trialing() ? $terms->zero() : $full;
        $setup = $price->hasSetupFee() ? $price->setupFee() : $terms->zero();

        return [
            'product_id' => $price->product_id,
            ...$this->priceKeys($price),
            'group_key' => $addon['group'] ?? null,
            'quantity' => $qty,
            'amount_minor' => $dueNow->getMinorAmount()->toInt(),
            'setup_minor' => $setup->getMinorAmount()->toInt(),
        ];
    }

    /**
     * Frozen option line: the recurring amount for the first period plus a
     * one-time setup fee (charged once, on convert).
     *
     * @param  array{key:string,value:string,type:string,price:?Price,qty:float,min:?float,max:?float,label:?string}  $option
     * @return array{key:string,value:string,label:?string,type:string,price_id:?string,quantity:float,min_qty:?float,max_qty:?float,amount_minor:int,setup_minor:int}
     */
    private function priceOption(array $option, Price $base, CheckoutTerms $terms): array
    {
        $zero = $terms->zero();
        $price = $option['price'] ?? null;
        $qty = $option['qty'];

        $recurring = $price !== null ? $price->amountForTerm($qty, $base) : $zero;
        $dueNow = $terms->trialing() ? $zero : $recurring;
        $setup = $price !== null && $price->hasSetupFee() ? $price->setupFee() : $zero;

        return [
            'key' => $option['key'],
            'value' => $option['value'],
            'label' => $option['label'] ?? null,
            'type' => $option['type'],
            ...$this->priceKeys($price),
            'quantity' => $qty,
            'min_qty' => $option['min'] ?? null,
            'max_qty' => $option['max'] ?? null,
            'amount_minor' => $dueNow->getMinorAmount()->toInt(),
            'setup_minor' => $setup->getMinorAmount()->toInt(),
        ];
    }

    /**
     * The catalog price a line names, and the figures of the override it bills
     * instead, if any. Materializing the line turns those into the override row.
     *
     * @return array{price_id:?string,price_override_minor:?int,price_override_unit_rate:?string,price_override_usage_percent:?string}
     */
    private function priceKeys(?Price $price): array
    {
        $override = $price?->isOverride() ?? false;

        return [
            'price_id' => $price?->catalogId(),
            'price_override_minor' => $override ? (int) $price->amount_minor : null,
            'price_override_unit_rate' => $override && $price->unit_rate !== null ? (string) $price->unit_rate : null,
            'price_override_usage_percent' => $override ? $price->usagePercent() : null,
        ];
    }

    private function prorate(PlannedPeriod $pp, Price $price, Money $full): Money
    {
        $cycle = new Period($price->recurrence()->previousStart($pp->period->end), $pp->period->end);

        return $this->prorator->for($cycle, $pp->period->start, $full)->amount();
    }
}
