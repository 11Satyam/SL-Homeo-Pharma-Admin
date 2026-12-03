<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Distributor extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['latitude' => 'float', 'longitude' => 'float', 'geofence_radius_m' => 'integer', 'payment_terms_days' => 'integer'];
    public function shops() { return $this->hasMany(Shop::class); }
    public function users() { return $this->hasMany(User::class); }
    public function location() { return $this->hasOne(Location::class)->where('type', 'distributor'); }
    public function financeInvoices() { return $this->hasMany(DistributorInvoice::class); }
    public function financePayments() { return $this->hasMany(DistributorPayment::class); }
    public function paymentReminders() { return $this->hasMany(DistributorPaymentReminder::class); }

    protected static function booted(): void
    {
        static::creating(function (self $d) {
            $d->payment_terms_days ??= (int) config('finance.default_payment_terms_days', 30);
        });
        // Distributor code (SLD-0007): assigned once from the id, shown on finance pages and reminders.
        static::created(function (self $d) {
            if (! $d->code) {
                $d->forceFill(['code' => 'SLD-'.str_pad((string) $d->id, 4, '0', STR_PAD_LEFT)])->saveQuietly();
            }
        });
    }

    /** Mobile number in international form for WhatsApp (e.g. 919876543210), or null. */
    public function whatsappNumber(): ?string
    {
        $m = User::normalizePhone($this->phone);

        return $m ? config('finance.whatsapp_country_code', '91').$m : null;
    }

    public function hasGeofence(): bool
    {
        return $this->latitude !== null && $this->longitude !== null && $this->geofence_radius_m > 0;
    }
}
