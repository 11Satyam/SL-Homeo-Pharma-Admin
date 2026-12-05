<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// The company warehouse is shown as "SL Pharma Warehouse" on transfers, invoices and stock pages.
return new class extends Migration
{
    public function up(): void
    {
        DB::table('locations')->where('type', 'warehouse')->whereRaw("LOWER(name) = 'main warehouse'")
            ->update(['name' => 'SL Pharma Warehouse', 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('locations')->where('type', 'warehouse')->whereRaw("LOWER(name) = 'sl pharma warehouse'")
            ->update(['name' => 'Main Warehouse', 'updated_at' => now()]);
    }
};
