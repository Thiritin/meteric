<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Meteric\Support\Pg;
use Tpetry\PostgresqlEnhanced\Schema\Blueprint;
use Tpetry\PostgresqlEnhanced\Support\Facades\Schema;

return new class extends Migration
{
    // Customer-facing text under an option's label, shown on the order and options pages.
    public function up(): void
    {
        Schema::table(Pg::table('product_options'), function (Blueprint $table) {
            $table->text('description')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table(Pg::table('product_options'), function (Blueprint $table) {
            $table->dropColumn('description');
        });
    }
};
