<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * GST chosen per invoice. transfers.gst_rate: one GST % for every line of the transfer (null = each product's own
 * rate). transfers.buyer_gstin / distributor_invoices.buyer_gstin: the distributor GSTIN printed on that invoice
 * (null = the GSTIN saved on the distributor).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transfers', function (Blueprint $t) {
            if (! Schema::hasColumn('transfers', 'gst_rate')) {
                $t->decimal('gst_rate', 5, 2)->nullable();
            }
            if (! Schema::hasColumn('transfers', 'buyer_gstin')) {
                $t->string('buyer_gstin', 15)->nullable();
            }
        });
        Schema::table('distributor_invoices', function (Blueprint $t) {
            if (! Schema::hasColumn('distributor_invoices', 'buyer_gstin')) {
                $t->string('buyer_gstin', 15)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('distributor_invoices', fn (Blueprint $t) => $t->dropColumn('buyer_gstin'));
        Schema::table('transfers', fn (Blueprint $t) => $t->dropColumn(['gst_rate', 'buyer_gstin']));
    }
};
