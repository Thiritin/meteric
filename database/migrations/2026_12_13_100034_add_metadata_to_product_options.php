<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Meteric\Support\Pg;
use Tpetry\PostgresqlEnhanced\Schema\Blueprint;
use Tpetry\PostgresqlEnhanced\Support\Facades\Schema;

return new class extends Migration
{
    // Host-app data about an option the engine never reads, such as an icon to show beside it.
    public function up(): void
    {
        Schema::table(Pg::table('product_options'), function (Blueprint $table) {
            $table->jsonb('metadata')->default(DB::raw("'{}'::jsonb"));
        });
    }

    public function down(): void
    {
        Schema::table(Pg::table('product_options'), function (Blueprint $table) {
            $table->dropColumn('metadata');
        });
    }
};
