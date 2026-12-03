<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DistributorPaymentReminder extends Model
{
    protected $guarded = ['id'];

    public $timestamps = false;

    protected $casts = ['amount_due' => 'decimal:2', 'created_at' => 'datetime'];

    public function distributor() { return $this->belongsTo(Distributor::class); }
    public function invoice() { return $this->belongsTo(DistributorInvoice::class, 'invoice_id'); }
    public function sender() { return $this->belongsTo(User::class, 'sent_by'); }
}
