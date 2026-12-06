<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Meteric\Enums\ChargeReason;
use Meteric\Support\Pg;
use Tpetry\PostgresqlEnhanced\Schema\Blueprint;
use Tpetry\PostgresqlEnhanced\Support\Facades\Schema;

/**
 * `ChargeReason` was passed into `Charge::pendingForItem()` to word a line
 * through a `LineLabeller` and then dropped: nothing on the row recorded why
 * meteric wrote it, so a reader could not tell a renewal accrual from a
 * mid-cycle plan change on a prepaid item without re-deriving it from
 * `kind`, which does not carry that distinction either (a renewal's first
 * period and a plan change both write other kinds too). Existing rows get
 * `other`, which is honest: nothing recorded their reason either.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table(Pg::table('charges'), function (Blueprint $table) {
            $table->string('reason')->default(ChargeReason::Other->value);
        });

        Pg::enumCheck(Pg::table('charges'), 'reason', ChargeReason::class);
    }

    public function down(): void
    {
        Schema::table(Pg::table('charges'), function (Blueprint $table) {
            $table->dropColumn('reason');
        });
    }
};
