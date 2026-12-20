<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Meteric\Support\Pg;
use Tpetry\PostgresqlEnhanced\Schema\Blueprint;
use Tpetry\PostgresqlEnhanced\Support\Facades\Schema;

return new class extends Migration
{
    // Host-app data about an addon link the engine never reads, such as the form section it is shown in.
    public function up(): void
    {
        Schema::table(Pg::table('product_addons'), function (Blueprint $table) {
            $table->jsonb('metadata')->default(DB::raw("'{}'::jsonb"));
        });
    }

    public function down(): void
    {
        Schema::table(Pg::table('product_addons'), function (Blueprint $table) {
            $table->dropColumn('metadata');
        });
    }
};
