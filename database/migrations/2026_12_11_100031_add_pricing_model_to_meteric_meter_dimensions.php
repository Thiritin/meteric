<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Meteric\Enums\PricingModel;
use Meteric\Support\Pg;
use Tpetry\PostgresqlEnhanced\Schema\Blueprint;
use Tpetry\PostgresqlEnhanced\Support\Facades\Schema;

/**
 * `tiers` existed on a dimension but nothing read it. `pricing_model` names how
 * the overage is rated, with the same values a `Price` uses: `per_unit` (the
 * flat `rate`, per block when `block_size` is set), `tiered` (graduated) or
 * `volume`. Existing rows get `per_unit`, which is how they were always rated.
 * A tiered or volume dimension must carry tiers, or it would rate nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        $table = Pg::table('meter_dimensions');

        Schema::table($table, function (Blueprint $table) {
            $table->string('pricing_model')->default(PricingModel::PerUnit->value);
        });

        $allowed = "'".implode("','", [PricingModel::PerUnit->value, PricingModel::Tiered->value, PricingModel::Volume->value])."'";
        Pg::check($table, "{$table}_pricing_model_check", "pricing_model IN ({$allowed})");
        Pg::check($table, "{$table}_tiers_present", "pricing_model = 'per_unit' OR jsonb_array_length(tiers) > 0");
    }

    public function down(): void
    {
        Schema::table(Pg::table('meter_dimensions'), function (Blueprint $table) {
            $table->dropColumn('pricing_model');
        });
    }
};
