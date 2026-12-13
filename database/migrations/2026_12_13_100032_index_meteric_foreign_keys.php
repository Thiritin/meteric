<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Meteric\Support\Pg;
use Tpetry\PostgresqlEnhanced\Schema\Blueprint;
use Tpetry\PostgresqlEnhanced\Support\Facades\Schema;

/**
 * Postgres does not index a foreign key column by itself. Without one, loading
 * a relation and every delete or key change on the parent scans the child table.
 * Invoices and orders are also listed per customer and by issue date.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'addons' => ['price_id', 'product_id'],
        'charges' => ['dimension_id', 'subscription_id'],
        'credit_note_lines' => ['credit_note_id'],
        'credit_notes' => ['invoice_id'],
        'invoice_lines' => ['charge_id'],
        'invoices' => [['customer_type', 'customer_id', 'issued_at'], 'issued_at'],
        'item_options' => ['price_id'],
        'option_value_prices' => ['price_id'],
        'orders' => ['invoice_id', 'subscription_id', ['customer_type', 'customer_id']],
        'payment_allocations' => ['invoice_id', 'reverses_allocation_id'],
        'payments' => ['account_id'],
        'product_addons' => ['addon_product_id'],
        'product_option_values' => ['price_id'],
        'refunds' => ['credit_note_id'],
        'subscription_items' => ['price_id', 'price_override_id', 'product_id'],
        'usage_records' => ['dimension_id'],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            Schema::table(Pg::table($table), function (Blueprint $blueprint) use ($columns) {
                foreach ($columns as $column) {
                    $blueprint->index($column);
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            Schema::table(Pg::table($table), function (Blueprint $blueprint) use ($columns) {
                foreach ($columns as $column) {
                    $blueprint->dropIndex((array) $column);
                }
            });
        }
    }
};
