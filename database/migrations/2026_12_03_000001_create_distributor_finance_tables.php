<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Company → distributor receivables. A dispatched stock transfer raises a distributor invoice; distributor payments
 * are allocated to invoices (fully, partly, across several, or left unallocated as an advance).
 *
 * Balances are never stored: pending = invoice total − active allocations; distributor outstanding = invoices − payments.
 * Nothing is deleted: cancellations and reversals are flagged with who/when/why and shown as reversal entries in the ledger.
 * Kept apart from invoices/payments, which are shop → distributor receivables.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Every step is skipped when it already exists: some databases received this schema without a migration record.
        Schema::table('distributors', function (Blueprint $t) {
            if (! Schema::hasColumn('distributors', 'code')) {
                $t->string('code', 20)->nullable();
            }
            if (! Schema::hasIndex('distributors', ['code'], 'unique')) {
                $t->unique('code');
            }
            if (! Schema::hasColumn('distributors', 'payment_terms_days')) {
                $t->unsignedSmallInteger('payment_terms_days')->default(30);
            }
        });
        DB::table('distributors')->whereNull('code')->orderBy('id')->get(['id'])
            ->each(fn ($d) => DB::table('distributors')->where('id', $d->id)->update(['code' => 'SLD-'.str_pad((string) $d->id, 4, '0', STR_PAD_LEFT)]));

        if (! Schema::hasTable('distributor_invoices')) Schema::create('distributor_invoices', function (Blueprint $t) {
            $t->id();
            $t->string('number')->unique();
            $t->foreignId('distributor_id')->constrained();
            $t->foreignId('transfer_id')->nullable()->unique()->constrained();
            $t->date('invoice_date');
            $t->date('due_date');
            $t->decimal('gross', 14, 2)->default(0);
            $t->decimal('discount', 14, 2)->default(0);
            $t->decimal('taxable', 14, 2)->default(0);
            $t->decimal('tax', 14, 2)->default(0);
            $t->decimal('total', 14, 2);
            $t->string('status', 20)->default('open'); // open | cancelled
            $t->timestamp('cancelled_at')->nullable();
            $t->foreignId('cancelled_by')->nullable()->constrained('users');
            $t->string('cancel_reason')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->index(['distributor_id', 'status', 'due_date']);
            $t->index('invoice_date');
        });

        // Snapshot of what was billed, so the invoice never changes if the transfer or product master does.
        if (! Schema::hasTable('distributor_invoice_items')) Schema::create('distributor_invoice_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('invoice_id')->constrained('distributor_invoices')->cascadeOnDelete();
            $t->foreignId('transfer_line_id')->nullable()->constrained('transfer_lines');
            $t->foreignId('product_id')->constrained();
            $t->string('product_name');
            $t->string('sku')->nullable();
            $t->string('unit', 20)->nullable();
            $t->integer('qty');
            $t->decimal('unit_price', 14, 2);
            $t->decimal('discount_pct', 5, 2)->default(0);
            $t->decimal('tax_rate', 5, 2)->default(0);
            $t->decimal('gross', 14, 2);
            $t->decimal('discount', 14, 2)->default(0);
            $t->decimal('taxable', 14, 2);
            $t->decimal('tax', 14, 2)->default(0);
            $t->decimal('total', 14, 2);
        });

        if (! Schema::hasTable('distributor_payments')) Schema::create('distributor_payments', function (Blueprint $t) {
            $t->id();
            $t->string('receipt_number')->nullable()->unique();
            $t->foreignId('distributor_id')->constrained();
            $t->date('payment_date');
            $t->decimal('amount', 14, 2);
            $t->string('method', 30);
            $t->string('transaction_ref', 100)->nullable()->index(); // UTR / UPI txn id / cheque no.
            $t->string('reference', 100)->nullable();
            $t->string('proof_path')->nullable();
            $t->string('proof_name')->nullable();
            $t->string('remarks', 500)->nullable();
            $t->string('status', 20)->default('active'); // active | reversed
            $t->timestamp('reversed_at')->nullable();
            $t->foreignId('reversed_by')->nullable()->constrained('users');
            $t->string('reversal_reason')->nullable();
            $t->foreignId('created_by')->constrained('users');
            $t->string('idempotency_key', 64)->nullable();
            $t->timestamps();
            $t->unique(['created_by', 'idempotency_key']);
            $t->index(['distributor_id', 'status', 'payment_date']);
        });

        if (! Schema::hasTable('distributor_payment_allocations')) Schema::create('distributor_payment_allocations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('payment_id')->constrained('distributor_payments');
            $t->foreignId('invoice_id')->constrained('distributor_invoices');
            $t->decimal('amount', 14, 2);
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestamp('created_at')->useCurrent();
            $t->timestamp('reversed_at')->nullable();
            $t->foreignId('reversed_by')->nullable()->constrained('users');
            $t->string('reversal_reason')->nullable();
            $t->index(['invoice_id', 'reversed_at']);
            $t->index(['payment_id', 'reversed_at']);
        });

        if (! Schema::hasTable('distributor_payment_reminders')) Schema::create('distributor_payment_reminders', function (Blueprint $t) {
            $t->id();
            $t->foreignId('distributor_id')->constrained();
            $t->foreignId('invoice_id')->nullable()->constrained('distributor_invoices');
            $t->string('channel', 20); // whatsapp | copy
            $t->string('phone', 20)->nullable();
            $t->decimal('amount_due', 14, 2)->default(0);
            $t->text('message');
            $t->foreignId('sent_by')->constrained('users');
            $t->timestamp('created_at')->useCurrent();
            $t->index(['distributor_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('distributor_payment_reminders');
        Schema::dropIfExists('distributor_payment_allocations');
        Schema::dropIfExists('distributor_payments');
        Schema::dropIfExists('distributor_invoice_items');
        Schema::dropIfExists('distributor_invoices');
        Schema::table('distributors', function (Blueprint $t) {
            $t->dropUnique(['code']);
            $t->dropColumn(['code', 'payment_terms_days']);
        });
    }
};
