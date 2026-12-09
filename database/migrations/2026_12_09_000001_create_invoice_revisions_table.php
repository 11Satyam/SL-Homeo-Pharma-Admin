<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Corrections to a shop invoice after it was issued (quantities up/down, products added/removed).
 * The invoice keeps its number and shows the latest figures; every correction is kept as a revision row with the
 * lines before and after, who made it, when and why, so the original invoice can always be read back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $t) {
            $t->unsignedInteger('revision')->default(0);
            $t->decimal('original_total', 14, 2)->nullable(); // total as first issued; set on the first correction
            $t->timestamp('revised_at')->nullable();
        });

        Schema::create('invoice_revisions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('invoice_id')->constrained();
            $t->unsignedInteger('revision'); // 1 = first correction
            $t->foreignId('user_id')->nullable()->constrained();
            $t->string('reason');
            $t->decimal('total_before', 14, 2);
            $t->decimal('total_after', 14, 2);
            $t->json('lines_before');
            $t->json('lines_after');
            $t->json('changes');              // per product: before qty, after qty, difference
            $t->json('released')->nullable(); // payment allocations reduced because the new total is lower than what was paid
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['invoice_id', 'revision']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_revisions');
        Schema::table('invoices', function (Blueprint $t) {
            $t->dropColumn(['revision', 'original_total', 'revised_at']);
        });
    }
};
