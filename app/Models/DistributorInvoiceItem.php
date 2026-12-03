<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DistributorInvoiceItem extends Model
{
    protected $guarded = ['id'];

    public $timestamps = false;

    protected $casts = [
        'unit_price' => 'decimal:2', 'discount_pct' => 'decimal:2', 'tax_rate' => 'decimal:2',
        'gross' => 'decimal:2', 'discount' => 'decimal:2', 'taxable' => 'decimal:2', 'tax' => 'decimal:2', 'total' => 'decimal:2',
    ];

    public function invoice() { return $this->belongsTo(DistributorInvoice::class, 'invoice_id'); }
    public function product() { return $this->belongsTo(Product::class); }
}
