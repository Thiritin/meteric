<?php

declare(strict_types=1);

namespace Meteric\Tests\Scenarios;

use Carbon\CarbonImmutable;
use Meteric\Enums\BillingMode;
use Meteric\Enums\PricingModel;
use Meteric\Models\BillingAccount;
use Meteric\Models\Invoice;
use Meteric\Models\Price;
use Meteric\Models\Product;

/**
 * Shared setup for the scenario stories. Scenario files keep their own helpers
 * as closures or file-prefixed functions; only what every story needs lives here.
 */
final class Story
{
    public static function at(string $moment): CarbonImmutable
    {
        $now = CarbonImmutable::parse($moment, 'UTC');
        CarbonImmutable::setTestNow($now);

        return $now;
    }

    /** Acme GmbH. US by default: the EU VAT resolver charges 0%, so gross equals net. */
    public static function acme(string $country = 'US', array $attributes = []): BillingAccount
    {
        return BillingAccount::create($attributes + [
            'owner_type' => 'customer',
            'owner_id' => (string) random_int(1, PHP_INT_MAX),
            'metadata' => ['name' => 'Acme GmbH'],
            'currency' => 'EUR',
            'tax_profile' => ['country' => $country, 'merchant_country' => 'DE'],
        ]);
    }

    public static function product(string $name, PricingModel $model = PricingModel::Fixed, array $attributes = []): Product
    {
        return Product::create($attributes + [
            'type' => 'server',
            'slug' => str($name)->slug().'-'.uniqid(),
            'name' => $name,
            'pricing_model' => $model,
            'is_proratable' => true,
        ]);
    }

    /** A recurring price for a new product named $name. */
    public static function plan(
        string $name,
        int $minor,
        string $interval = 'month',
        int $count = 1,
        BillingMode $mode = BillingMode::InAdvance,
        array $attributes = [],
        ?Product $product = null,
    ): Price {
        $model = $attributes['pricing_model'] ?? PricingModel::Fixed;
        $product ??= self::product($name, $model instanceof PricingModel ? $model : PricingModel::from($model));

        return Price::create($attributes + [
            'product_id' => $product->id,
            'currency' => 'EUR',
            'amount_minor' => $minor,
            'pricing_model' => $model,
            'interval' => $interval,
            'interval_count' => $count,
            'billing_mode' => $mode,
        ]);
    }

    /**
     * Invoice lines as [title, kind, amount_minor], in document order, for
     * asserting a whole invoice at once.
     *
     * @return list<array{0: string, 1: string, 2: int}>
     */
    public static function lines(Invoice $invoice): array
    {
        return $invoice->lines()->orderBy('sort')->get()
            ->map(fn ($l) => [$l->title, $l->kind->value, (int) $l->amount_minor])
            ->all();
    }
}
