<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Meteric\Support\Pg;
use Tpetry\PostgresqlEnhanced\Schema\Blueprint;
use Tpetry\PostgresqlEnhanced\Support\Facades\Schema;

return new class extends Migration
{
    // How many periods the addon bills before it ends; null recurs with the item.
    public function up(): void
    {
        Schema::table(Pg::table('addons'), function (Blueprint $table) {
            $table->unsignedInteger('periods')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table(Pg::table('addons'), function (Blueprint $table) {
            $table->dropColumn('periods');
        });
    }
};
