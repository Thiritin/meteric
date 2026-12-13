<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Meteric\Support\Pg;
use Tpetry\PostgresqlEnhanced\Schema\Blueprint;
use Tpetry\PostgresqlEnhanced\Support\Facades\Schema;

/**
 * These foreign keys lead only partial indexes, which a lookup without the
 * matching predicate cannot use.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'addons' => ['item_id'],
        'charges' => ['account_id'],
        'payment_allocations' => ['payment_id'],
        'prices' => ['product_id'],
        'usage_records' => ['item_id'],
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
