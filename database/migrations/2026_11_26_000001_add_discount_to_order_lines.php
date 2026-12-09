<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-line discount % on orders, sent by the field app with POST /api/app/orders and capped by
 * fieldapp.orders.max_discount_percent. Discount is on the pre-tax value; GST is on what remains.
 * Existing lines keep 0, so their totals do not change.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('order_lines', 'discount_pct')) {
            return; // already present on databases that received this schema without a migration record
        }
        Schema::table('order_lines', function (Blueprint $t) {
            $t->decimal('discount_pct', 5, 2)->default(0)->after('tax_rate');
        });
    }

    public function down(): void
    {
        Schema::table('order_lines', function (Blueprint $t) {
            $t->dropColumn('discount_pct');
        });
    }
};
