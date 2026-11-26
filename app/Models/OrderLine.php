<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderLine extends Model
{
    protected $guarded = ['id'];

    public $timestamps = false;

    protected $casts = ['discount_pct' => 'decimal:2'];
    public function product() { return $this->belongsTo(Product::class); }
}
