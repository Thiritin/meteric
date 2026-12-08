<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Meteric\Support\Pg;
use Tpetry\PostgresqlEnhanced\Schema\Blueprint;
use Tpetry\PostgresqlEnhanced\Support\Facades\Schema;

/**
 * An option value's own prices for other terms. `price_id` on the value stays
 * its base price; a row here gives it an explicit price for one interval, which
 * `ProductOptionValue::priceFor()` picks over scaling the base price.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create(Pg::table('option_value_prices'), function (Blueprint $table) {
            $table->foreignUuid('value_id')->constrained(Pg::table('product_option_values'))->cascadeOnDelete();
            $table->foreignUuid('price_id')->constrained(Pg::table('prices'))->restrictOnDelete();

            $table->primary(['value_id', 'price_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(Pg::table('option_value_prices'));
    }
};
