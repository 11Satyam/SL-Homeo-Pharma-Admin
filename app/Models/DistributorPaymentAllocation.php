<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Part of a payment set against one invoice. Released (reversed_at set) rather than deleted, so history stays. */
class DistributorPaymentAllocation extends Model
{
    protected $guarded = ['id'];

    public $timestamps = false;

    protected $casts = ['amount' => 'decimal:2', 'created_at' => 'datetime', 'reversed_at' => 'datetime'];

    public function payment() { return $this->belongsTo(DistributorPayment::class, 'payment_id'); }
    public function invoice() { return $this->belongsTo(DistributorInvoice::class, 'invoice_id'); }
    public function creator() { return $this->belongsTo(User::class, 'created_by'); }
    public function reverser() { return $this->belongsTo(User::class, 'reversed_by'); }
}
