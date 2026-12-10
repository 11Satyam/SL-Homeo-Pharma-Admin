<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Distributor GSTIN and drug licence number, printed in the "Billed to" box of tax invoices (and as the
 * seller's details on invoices a distributor raises to its shops).
 *
 * products.archived_at: a deleted product that already appears in orders, transfers or the stock ledger is
 * archived (hidden everywhere) instead of removed, so past invoices keep its name. Users and shops use
 * status = 'deleted' for the same purpose.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('distributors', function (Blueprint $t) {
            if (! Schema::hasColumn('distributors', 'gstin')) {
                $t->string('gstin', 15)->nullable();
            }
            if (! Schema::hasColumn('distributors', 'drug_licence_no')) {
                $t->string('drug_licence_no', 100)->nullable();
            }
        });
        Schema::table('products', function (Blueprint $t) {
            if (! Schema::hasColumn('products', 'archived_at')) {
                $t->timestamp('archived_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn('archived_at'));
        Schema::table('distributors', fn (Blueprint $t) => $t->dropColumn(['gstin', 'drug_licence_no']));
    }
};
