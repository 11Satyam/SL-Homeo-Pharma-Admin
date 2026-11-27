<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CartItem extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['qty' => 'integer', 'discount_pct' => 'decimal:2'];

    public function product() { return $this->belongsTo(Product::class); }
    public function cart() { return $this->belongsTo(Cart::class); }
}
