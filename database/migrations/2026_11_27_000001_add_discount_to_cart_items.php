<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Discount % chosen in the field-app cart, shown by GET /cart and copied to the order at checkout. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cart_items', function (Blueprint $t) {
            $t->decimal('discount_pct', 5, 2)->default(0)->after('qty');
        });
    }

    public function down(): void
    {
        Schema::table('cart_items', function (Blueprint $t) {
            $t->dropColumn('discount_pct');
        });
    }
};
