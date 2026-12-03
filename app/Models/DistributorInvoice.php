<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * What a distributor owes the company for one dispatched stock transfer. Paid / pending are always derived from
 * active (non-reversed) allocations; nothing about the balance is stored on the invoice.
 */
class DistributorInvoice extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'invoice_date' => 'date', 'due_date' => 'date', 'cancelled_at' => 'datetime',
        'gross' => 'decimal:2', 'discount' => 'decimal:2', 'taxable' => 'decimal:2', 'tax' => 'decimal:2', 'total' => 'decimal:2',
    ];

    /** Allocated (paid) amount as SQL, for lists and sums without a query per invoice. */
    public const PAID_SQL = '(COALESCE((SELECT SUM(dpa.amount) FROM distributor_payment_allocations dpa'
        .' WHERE dpa.invoice_id = distributor_invoices.id AND dpa.reversed_at IS NULL), 0))';

    public const PENDING_SQL = '(distributor_invoices.total - '.self::PAID_SQL.')';

    public function distributor() { return $this->belongsTo(Distributor::class); }
    public function transfer() { return $this->belongsTo(Transfer::class); }
    public function items() { return $this->hasMany(DistributorInvoiceItem::class, 'invoice_id'); }
    public function allocations() { return $this->hasMany(DistributorPaymentAllocation::class, 'invoice_id')->whereNull('reversed_at'); }
    public function allAllocations() { return $this->hasMany(DistributorPaymentAllocation::class, 'invoice_id'); }
    public function reminders() { return $this->hasMany(DistributorPaymentReminder::class, 'invoice_id'); }
    public function creator() { return $this->belongsTo(User::class, 'created_by'); }
    public function canceller() { return $this->belongsTo(User::class, 'cancelled_by'); }

    /** Not cancelled. */
    public function scopeLive($q)
    {
        return $q->where('distributor_invoices.status', 'open');
    }

    /** Adds `paid` and `pending` columns. */
    public function scopeWithMoney($q)
    {
        return $q->select('distributor_invoices.*')->selectRaw(self::PAID_SQL.' as paid')->selectRaw(self::PENDING_SQL.' as pending');
    }

    public function scopePending($q)
    {
        return $q->live()->whereRaw(self::PENDING_SQL.' > 0.004');
    }

    public function scopeOverdue($q)
    {
        return $q->pending()->whereDate('distributor_invoices.due_date', '<', today()->toDateString());
    }

    /** unpaid | partial | paid | overdue — for filters. */
    public function scopePaymentStatus($q, string $status)
    {
        return match ($status) {
            'pending' => $q->pending(),
            'overdue' => $q->overdue(),
            'paid' => $q->live()->whereRaw(self::PENDING_SQL.' <= 0.004'),
            'partial' => $q->pending()->whereRaw(self::PAID_SQL.' > 0.004'),
            'unpaid' => $q->pending()->whereRaw(self::PAID_SQL.' <= 0.004'),
            'cancelled' => $q->where('distributor_invoices.status', 'cancelled'),
            default => $q,
        };
    }

    public function paidAmount(): string
    {
        if (array_key_exists('paid', $this->attributes)) {
            return number_format((float) $this->attributes['paid'], 2, '.', '');
        }

        return number_format((float) $this->allocations()->sum('amount'), 2, '.', '');
    }

    public function pendingAmount(): string
    {
        return $this->status === 'cancelled' ? '0.00' : bcsub((string) $this->total, $this->paidAmount(), 2);
    }

    public function isOverdue(): bool
    {
        return $this->status === 'open' && bccomp($this->pendingAmount(), '0', 2) > 0 && $this->due_date->lt(today());
    }

    public function daysOverdue(): int
    {
        return $this->isOverdue() ? (int) $this->due_date->diffInDays(today()) : 0;
    }

    /** cancelled | paid | overdue | partial | unpaid */
    public function paymentStatus(): string
    {
        if ($this->status === 'cancelled') {
            return 'cancelled';
        }
        if (bccomp($this->pendingAmount(), '0', 2) <= 0) {
            return 'paid';
        }
        if ($this->isOverdue()) {
            return 'overdue';
        }

        return bccomp($this->paidAmount(), '0', 2) > 0 ? 'partial' : 'unpaid';
    }
}
