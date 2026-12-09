<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doctors that field staff visit (per distributor, like shops) and one row per visit, submitted from the field app
 * with the device's GPS fix. Doctor name and phone are copied onto the visit so history reads the same after the
 * doctor record is edited.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('doctors', function (Blueprint $t) {
            $t->id();
            $t->foreignId('distributor_id')->constrained();
            $t->string('name');
            $t->string('phone', 20)->nullable();
            $t->string('specialization', 100)->nullable();
            $t->string('clinic')->nullable();
            $t->string('area', 100)->nullable();
            $t->string('address', 500)->nullable();
            $t->string('status', 20)->default('active');
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->index(['distributor_id', 'name']);
        });

        Schema::create('doctor_visits', function (Blueprint $t) {
            $t->id();
            $t->foreignId('distributor_id')->constrained();
            $t->foreignId('user_id')->constrained();          // the representative
            $t->foreignId('doctor_id')->constrained();
            $t->string('doctor_name');
            $t->string('doctor_phone', 20)->nullable();
            $t->string('purpose', 100);
            $t->string('remarks', 1000)->nullable();
            $t->timestamp('visited_at');                     // when the visit happened (device time if sent and plausible, else server time)
            $t->timestamp('client_visited_at')->nullable();  // as reported by the device, for audit
            $t->decimal('latitude', 10, 7)->nullable();
            $t->decimal('longitude', 10, 7)->nullable();
            $t->decimal('accuracy_m', 8, 2)->nullable();
            $t->string('location_status', 20)->default('captured'); // captured | denied | unavailable
            $t->string('address', 500)->nullable();
            $t->string('address_source', 10)->nullable();    // device | map
            $t->string('photo_path')->nullable();
            $t->string('idempotency_key', 64)->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'idempotency_key']);
            $t->index(['distributor_id', 'visited_at']);
            $t->index(['doctor_id', 'visited_at']);
            $t->index(['user_id', 'visited_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('doctor_visits');
        Schema::dropIfExists('doctors');
    }
};
