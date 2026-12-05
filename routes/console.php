<?php

use App\Models\Location;
use App\Models\User;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Secure Super Admin provisioning: no default/hardcoded credentials.
Artisan::command('erp:create-admin {email} {name=Administrator}', function (string $email, string $name) {
    $password = $this->secret('Password (min 12 chars)');
    if (strlen((string) $password) < 12 || $password !== $this->secret('Confirm password')) {
        return $this->error('Passwords must match and be at least 12 characters.');
    }
    $user = User::updateOrCreate(['email' => $email], ['name' => $name, 'password' => $password, 'role' => 'admin', 'status' => 'active']);
    Location::firstOrCreate(['type' => 'warehouse', 'distributor_id' => null], ['name' => Location::MAIN_WAREHOUSE_NAME]);
    $this->info("Admin {$user->email} ready. Log in at /login.");
})->purpose('Create or reset a Super Admin account');

// Fill check-in/out place names for attendance rows that only have coordinates (1 lookup per second: map service limit).
Artisan::command('attendance:addresses {--limit=500}', function (\App\Services\Geocoder $geo) {
    if (! $geo->enabled()) {
        return $this->error('Geocoding is off (FIELDAPP_GEOCODE=false).');
    }
    $done = 0;
    \App\Models\Attendance::where(fn ($q) => $q->where(fn ($q) => $q->whereNotNull('check_in_lat')->whereNull('check_in_address'))
        ->orWhere(fn ($q) => $q->whereNotNull('check_out_lat')->whereNull('check_out_address')))
        ->orderByDesc('id')->limit((int) $this->option('limit'))->get()
        ->each(function ($a) use ($geo, &$done) {
            if ($geo->fill($a)) {
                $done++;
                sleep(1);
            }
        });
    $this->info("Looked up {$done} attendance record(s).");
})->purpose('Fill attendance place names from coordinates');

// Raise distributor invoices for stock transfers dispatched before distributor finance existed. Preview by default.
Artisan::command('finance:backfill-transfer-invoices {--commit : Create the invoices (without it, only lists what would be created)}', function (\App\Services\DistributorBilling $billing) {
    $todo = \App\Models\Transfer::with('to.distributor', 'lines.product')
        ->whereIn('status', ['in_transit', 'partially_received', 'received'])->whereNotNull('dispatched_at')
        ->whereHas('to', fn ($l) => $l->where('type', 'distributor')->whereNotNull('distributor_id'))
        ->whereNotIn('id', \App\Models\DistributorInvoice::whereNotNull('transfer_id')->select('transfer_id'))
        ->orderBy('dispatched_at')->get();
    if ($todo->isEmpty()) {
        return $this->info('Every dispatched distributor transfer already has an invoice.');
    }
    $this->table(['Transfer', 'Invoice', 'Distributor', 'Dispatched', 'Total'], $todo->map(fn ($t) => [
        $t->number, $t->invoiceNumber(), $t->to->distributor->business_name, $t->dispatched_at->format('Y-m-d'), number_format($t->totals()['total'], 2),
    ]));
    if (! $this->option('commit')) {
        return $this->warn($todo->count().' invoice(s) would be created, dated on their dispatch date. Payments already received for them must then be recorded. Re-run with --commit to create them.');
    }
    $todo->each(fn ($t) => $billing->invoiceForTransfer($t));
    $this->info($todo->count().' invoice(s) created.');
})->purpose('Create distributor invoices for transfers dispatched before distributor finance was installed');
