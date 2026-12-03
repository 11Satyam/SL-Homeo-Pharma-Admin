<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Money received from a distributor. Whatever is not allocated to invoices is the distributor's advance.
 * A wrong entry is reversed (status "reversed", with who/when/why), never deleted or edited.
 */
class DistributorPayment extends Model
{
    protected $guarded = ['id'];

    public const METHODS = ['cash', 'upi', 'bank_transfer', 'cheque', 'other'];

    protected $casts = ['payment_date' => 'date', 'reversed_at' => 'datetime', 'amount' => 'decimal:2'];

    public const ALLOCATED_SQL = '(COALESCE((SELECT SUM(dpa.amount) FROM distributor_payment_allocations dpa'
        .' WHERE dpa.payment_id = distributor_payments.id AND dpa.reversed_at IS NULL), 0))';

    public function distributor() { return $this->belongsTo(Distributor::class); }
    public function allocations() { return $this->hasMany(DistributorPaymentAllocation::class, 'payment_id')->whereNull('reversed_at'); }
    public function allAllocations() { return $this->hasMany(DistributorPaymentAllocation::class, 'payment_id'); }
    public function creator() { return $this->belongsTo(User::class, 'created_by'); }
    public function reverser() { return $this->belongsTo(User::class, 'reversed_by'); }

    public function scopeActive($q)
    {
        return $q->where('distributor_payments.status', 'active');
    }

    /** Adds an `allocated` column. */
    public function scopeWithAllocated($q)
    {
        return $q->select('distributor_payments.*')->selectRaw(self::ALLOCATED_SQL.' as allocated');
    }

    /** Active payments with money not yet set against an invoice. */
    public function scopeWithAdvance($q)
    {
        return $q->active()->whereRaw('distributor_payments.amount - '.self::ALLOCATED_SQL.' > 0.004');
    }

    public function allocatedAmount(): string
    {
        if (array_key_exists('allocated', $this->attributes)) {
            return number_format((float) $this->attributes['allocated'], 2, '.', '');
        }

        return number_format((float) $this->allocations()->sum('amount'), 2, '.', '');
    }

    /** Advance still available on this payment (0 once reversed). */
    public function unallocated(): string
    {
        return $this->status === 'active' ? bcsub((string) $this->amount, $this->allocatedAmount(), 2) : '0.00';
    }
}
