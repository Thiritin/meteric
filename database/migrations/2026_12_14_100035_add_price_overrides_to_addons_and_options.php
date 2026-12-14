<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Meteric\Support\Pg;

/**
 * An addon and an option can bill a price of their own, as an item can. See
 * 2026_09_03_100015_add_meteric_price_overrides for why an override is a
 * price row and why the foreign key restricts.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['addons', 'item_options'] as $table) {
            Schema::table(Pg::table($table), function (Blueprint $blueprint) {
                $blueprint->foreignUuid('price_override_id')
                    ->nullable()
                    ->after('price_id')
                    ->constrained(Pg::table('prices'))
                    ->restrictOnDelete();
                $blueprint->index('price_override_id');
            });
        }
    }

    public function down(): void
    {
        foreach (['addons', 'item_options'] as $table) {
            Schema::table(Pg::table($table), function (Blueprint $blueprint) {
                $blueprint->dropConstrainedForeignId('price_override_id');
            });
        }
    }
};
