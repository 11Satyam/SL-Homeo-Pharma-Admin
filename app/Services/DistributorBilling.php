<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Distributor;
use App\Models\DistributorInvoice;
use App\Models\DistributorPayment;
use App\Models\DistributorPaymentAllocation;
use App\Models\DistributorPaymentReminder;
use App\Models\Transfer;
use App\Support\Fmt;
use App\Support\Idempotency;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Write side of company → distributor receivables. Every change runs in a DB transaction with the affected rows
 * locked, is audited, and never edits or deletes money already recorded: mistakes are fixed by reversal.
 */
class DistributorBilling
{
    /**
     * Raise the invoice for a dispatched transfer to a distributor (called inside TransferService::dispatch's
     * transaction). Idempotent: one invoice per transfer. Transfers to a warehouse are not billed.
     */
    public function invoiceForTransfer(Transfer $t): ?DistributorInvoice
    {
        $t->loadMissing('to.distributor', 'lines.product');
        $dist = $t->to?->type === 'distributor' ? $t->to->distributor : null;
        if (! $dist) {
            return null;
        }
        if ($existing = DistributorInvoice::where('transfer_id', $t->id)->first()) {
            return $existing;
        }

        return DB::transaction(function () use ($t, $dist) {
            $date = ($t->dispatched_at ?? now())->copy()->startOfDay();
            $tot = $t->totals();
            $inv = DistributorInvoice::create([
                'number' => $t->invoiceNumber(), 'distributor_id' => $dist->id, 'transfer_id' => $t->id,
                'invoice_date' => $date, 'due_date' => $date->copy()->addDays(max(0, (int) ($dist->payment_terms_days ?? config('finance.default_payment_terms_days', 30)))),
                'gross' => $tot['gross'], 'discount' => $tot['discount'], 'taxable' => $tot['taxable'], 'tax' => $tot['tax'], 'total' => $tot['total'],
                'status' => 'open', 'created_by' => auth()->id(), 'buyer_gstin' => $t->buyer_gstin,
            ]);
            foreach ($t->lines as $l) {
                $a = $l->totals();
                $inv->items()->create([
                    'transfer_line_id' => $l->id, 'product_id' => $l->product_id, 'product_name' => $l->product->name, 'sku' => $l->product->sku,
                    'unit' => $l->product->unit, 'qty' => $l->qty, 'unit_price' => $l->unit_price, 'discount_pct' => $l->discount_pct, 'tax_rate' => $l->tax_rate,
                ] + $a);
            }
            AuditLog::record('finance.invoice.created', $inv, ['transfer' => $t->number, 'total' => (string) $inv->total, 'due_date' => $inv->due_date->toDateString()]);

            return $inv;
        });
    }

    /**
     * Record money received. $allocations: [invoice_id => amount]; with $auto the amount is applied to the oldest
     * open invoices instead. Whatever is not allocated stays on the payment as an advance.
     * A repeated idempotency key returns the original payment (second element true) instead of recording it twice.
     *
     * @param  array{payment_date: string, amount: string, method: string, transaction_ref?: ?string, reference?: ?string, remarks?: ?string}  $data
     * @return array{0: DistributorPayment, 1: bool}
     */
    public function recordPayment(Distributor $d, array $data, array $allocations = [], bool $auto = false, ?UploadedFile $proof = null, ?string $key = null): array
    {
        $amount = self::amount($data['amount']);
        if (bccomp($amount, '0', 2) <= 0) {
            throw ValidationException::withMessages(['amount' => 'Enter the amount received (more than ₹0).']);
        }
        $ref = trim((string) ($data['transaction_ref'] ?? '')) ?: null;
        $create = function () use ($d, $data, $allocations, $auto, $proof, $key, $amount, $ref) {
            if ($ref && ($dup = DistributorPayment::active()->whereRaw('LOWER(transaction_ref) = ?', [mb_strtolower($ref)])->first())) {
                throw ValidationException::withMessages(['transaction_ref' => "Transaction ID {$ref} is already recorded on receipt {$dup->receipt_number}. A payment cannot be entered twice."]);
            }
            $path = $proof?->store('distributor-payments/'.$d->id, config('finance.proof_disk', 'local'));
            try {
                return DB::transaction(function () use ($d, $data, $allocations, $auto, $proof, $key, $amount, $ref, $path) {
                    $p = DistributorPayment::create([
                        'distributor_id' => $d->id, 'payment_date' => $data['payment_date'], 'amount' => $amount, 'method' => $data['method'],
                        'transaction_ref' => $ref, 'reference' => ($data['reference'] ?? null) ?: null, 'remarks' => ($data['remarks'] ?? null) ?: null,
                        'proof_path' => $path, 'proof_name' => $proof ? mb_substr($proof->getClientOriginalName(), 0, 255) : null,
                        'status' => 'active', 'created_by' => auth()->id(), 'idempotency_key' => $key,
                    ]);
                    $p->update(['receipt_number' => 'DP-'.now()->format('ymd').'-'.str_pad((string) $p->id, 6, '0', STR_PAD_LEFT)]);
                    AuditLog::record('finance.payment.recorded', $p, ['distributor' => $d->business_name, 'amount' => $amount, 'method' => $p->method,
                        'transaction_ref' => $ref, 'payment_date' => $p->payment_date->toDateString()]);
                    $auto ? $this->autoAllocate($p) : $this->allocate($p, $allocations);

                    return $p->fresh();
                });
            } catch (Throwable $e) {
                if ($path) {
                    Storage::disk(config('finance.proof_disk', 'local'))->delete($path);
                }
                throw $e;
            }
        };

        if (! $key) {
            return [$create(), false];
        }

        return Idempotency::run(DistributorPayment::class, 'created_by', (int) auth()->id(), $key, $create);
    }

    /**
     * Set part of a payment against invoices: [invoice_id => amount]. Each amount may not exceed the invoice's pending
     * balance, and together they may not exceed what is still unallocated on the payment.
     */
    public function allocate(DistributorPayment $payment, array $allocations): string
    {
        $allocations = array_filter(array_map(fn ($v) => self::amount($v ?? 0), $allocations), fn ($v) => bccomp($v, '0', 2) > 0);
        if (! $allocations) {
            return '0.00';
        }

        return DB::transaction(function () use ($payment, $allocations) {
            $p = DistributorPayment::lockForUpdate()->findOrFail($payment->id);
            if ($p->status !== 'active') {
                throw new RuntimeException("Payment {$p->receipt_number} is reversed; it cannot be allocated.");
            }
            $available = $p->unallocated();
            $requested = array_reduce($allocations, fn ($c, $v) => bcadd($c, $v, 2), '0.00');
            if (bccomp($requested, $available, 2) > 0) {
                throw ValidationException::withMessages(['alloc' => 'You are allocating '.Fmt::inr($requested).' but only '.Fmt::inr($available)." is unallocated on {$p->receipt_number}."]);
            }
            $done = [];
            foreach ($allocations as $invoiceId => $amt) {
                $inv = DistributorInvoice::lockForUpdate()->where('distributor_id', $p->distributor_id)->find($invoiceId);
                if (! $inv || $inv->status !== 'open') {
                    throw ValidationException::withMessages(['alloc' => 'One of the invoices is not an open invoice of this distributor.']);
                }
                $pending = $inv->pendingAmount();
                if (bccomp($amt, $pending, 2) > 0) {
                    throw ValidationException::withMessages(['alloc' => "{$inv->number} has only ".Fmt::inr($pending).' pending; you entered '.Fmt::inr($amt).'.']);
                }
                DistributorPaymentAllocation::create(['payment_id' => $p->id, 'invoice_id' => $inv->id, 'amount' => $amt, 'created_by' => auth()->id(), 'created_at' => now()]);
                $done[$inv->number] = $amt;
            }
            AuditLog::record('finance.payment.allocated', $p, ['allocations' => $done, 'unallocated_after' => $p->unallocated()]);

            return $requested;
        });
    }

    /** Apply a payment's unallocated money to the distributor's oldest open invoices (by due date). Returns the amount applied. */
    public function autoAllocate(DistributorPayment $payment): string
    {
        return DB::transaction(function () use ($payment) {
            $p = DistributorPayment::lockForUpdate()->findOrFail($payment->id);
            $left = $p->unallocated();
            $plan = [];
            $open = DistributorInvoice::pending()->where('distributor_id', $p->distributor_id)->orderBy('due_date')->orderBy('id')->lockForUpdate()->get();
            foreach ($open as $inv) {
                if (bccomp($left, '0', 2) <= 0) {
                    break;
                }
                $pending = $inv->pendingAmount();
                $take = bccomp($pending, $left, 2) < 0 ? $pending : $left;
                $plan[$inv->id] = $take;
                $left = bcsub($left, $take, 2);
            }

            return $this->allocate($p, $plan);
        });
    }

    /** Apply every advance the distributor has to its open invoices, oldest payment and oldest invoice first. */
    public function applyAdvances(Distributor $d): string
    {
        return DB::transaction(function () use ($d) {
            $applied = '0.00';
            foreach (DistributorPayment::withAdvance()->where('distributor_id', $d->id)->orderBy('payment_date')->orderBy('id')->get() as $p) {
                $applied = bcadd($applied, $this->autoAllocate($p), 2);
            }

            return $applied;
        });
    }

    /**
     * Reverse a payment entered by mistake (bounced cheque, wrong distributor, duplicate). The payment and its
     * allocations stay on record, flagged reversed; the invoices it paid become pending again.
     */
    public function reversePayment(DistributorPayment $payment, string $reason): DistributorPayment
    {
        return DB::transaction(function () use ($payment, $reason) {
            $p = DistributorPayment::lockForUpdate()->findOrFail($payment->id);
            if ($p->status !== 'active') {
                throw new RuntimeException("Payment {$p->receipt_number} is already reversed.");
            }
            $released = $p->allocations()->with('invoice')->get();
            DistributorPaymentAllocation::whereIn('id', $released->pluck('id'))
                ->update(['reversed_at' => now(), 'reversed_by' => auth()->id(), 'reversal_reason' => 'Payment reversed: '.$reason]);
            $p->update(['status' => 'reversed', 'reversed_at' => now(), 'reversed_by' => auth()->id(), 'reversal_reason' => $reason]);
            AuditLog::record('finance.payment.reversed', $p, ['amount' => (string) $p->amount, 'reason' => $reason,
                'released' => $released->mapWithKeys(fn ($a) => [$a->invoice->number => (string) $a->amount])->all()]);

            return $p;
        });
    }

    /** Take an allocation off an invoice; the money goes back to the payment's advance, to be allocated correctly. */
    public function releaseAllocation(DistributorPaymentAllocation $allocation, string $reason): void
    {
        DB::transaction(function () use ($allocation, $reason) {
            $a = DistributorPaymentAllocation::lockForUpdate()->with('payment', 'invoice')->findOrFail($allocation->id);
            if ($a->reversed_at) {
                throw new RuntimeException('This allocation was already released.');
            }
            $a->update(['reversed_at' => now(), 'reversed_by' => auth()->id(), 'reversal_reason' => $reason]);
            AuditLog::record('finance.allocation.released', $a->payment, ['invoice' => $a->invoice->number, 'amount' => (string) $a->amount, 'reason' => $reason]);
        });
    }

    /** Cancel an invoice raised in error. Only possible while no payment is allocated to it. Stock is not touched. */
    public function cancelInvoice(DistributorInvoice $invoice, string $reason): DistributorInvoice
    {
        return DB::transaction(function () use ($invoice, $reason) {
            $inv = DistributorInvoice::lockForUpdate()->findOrFail($invoice->id);
            if ($inv->status !== 'open') {
                throw new RuntimeException("Invoice {$inv->number} is already cancelled.");
            }
            if ($inv->allocations()->exists()) {
                throw new RuntimeException("Invoice {$inv->number} has payments allocated to it. Release those allocations first; the money then returns to the distributor's advance.");
            }
            $inv->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => auth()->id(), 'cancel_reason' => $reason]);
            AuditLog::record('finance.invoice.cancelled', $inv, ['total' => (string) $inv->total, 'reason' => $reason]);

            return $inv;
        });
    }

    /**
     * Change the GST on an open invoice: $rate (one GST % for every item; null keeps each item's rate) and $gstin (the
     * distributor GSTIN printed on it; null prints the one saved on the distributor). Totals are recalculated; the new
     * total may not fall below what has already been paid against it. The transfer is kept in step.
     */
    public function changeGst(DistributorInvoice $invoice, ?string $rate, ?string $gstin): DistributorInvoice
    {
        return DB::transaction(function () use ($invoice, $rate, $gstin) {
            $inv = DistributorInvoice::lockForUpdate()->with('items', 'transfer.lines')->findOrFail($invoice->id);
            if ($inv->status !== 'open') {
                throw new RuntimeException("Invoice {$inv->number} is cancelled; its GST cannot be changed.");
            }
            $before = ['total' => (string) $inv->total, 'tax' => (string) $inv->tax, 'gstin' => $inv->buyer_gstin];
            $sum = ['gross' => '0', 'discount' => '0', 'taxable' => '0', 'tax' => '0', 'total' => '0'];
            foreach ($inv->items as $item) {
                $itemRate = $rate ?? (string) $item->tax_rate;
                $a = \App\Models\TransferLine::amounts($item->unit_price, (int) $item->qty, $item->discount_pct, $itemRate);
                $item->update(['tax_rate' => $itemRate] + $a);
                foreach ($sum as $k => $v) {
                    $sum[$k] = bcadd($v, number_format($a[$k], 2, '.', ''), 2);
                }
            }
            $paid = $inv->paidAmount();
            if (bccomp($sum['total'], $paid, 2) < 0) {
                throw ValidationException::withMessages(['gst_rate' => 'With this GST the invoice would be ₹'.Fmt::money($sum['total']).', less than the ₹'
                    .Fmt::money($paid).' already received. Release some of the payment first.']);
            }
            $inv->update($sum + ['buyer_gstin' => $gstin]);
            if ($t = $inv->transfer) {
                if ($rate !== null) {
                    $t->lines->each->update(['tax_rate' => $rate]);
                }
                $t->update(['gst_rate' => $rate ?? $t->gst_rate, 'buyer_gstin' => $gstin]);
            }
            AuditLog::record('finance.invoice.gst_changed', $inv, ['before' => $before,
                'after' => ['total' => $sum['total'], 'tax' => $sum['tax'], 'gstin' => $gstin, 'rate' => $rate]]);

            return $inv;
        });
    }

    public function logReminder(Distributor $d, ?DistributorInvoice $invoice, string $channel, string $message, string $amountDue): DistributorPaymentReminder
    {
        $r = DistributorPaymentReminder::create([
            'distributor_id' => $d->id, 'invoice_id' => $invoice?->id, 'channel' => $channel, 'phone' => $d->whatsappNumber(),
            'amount_due' => $amountDue, 'message' => $message, 'sent_by' => auth()->id(), 'created_at' => now(),
        ]);
        AuditLog::record('finance.reminder.'.$channel, $d, ['invoice' => $invoice?->number, 'amount_due' => $amountDue]);

        return $r;
    }

    /** Validated money input → "1234.50". */
    public static function amount($v): string
    {
        if (! is_numeric($v)) {
            throw ValidationException::withMessages(['amount' => 'Amounts must be numbers.']);
        }

        return number_format(round((float) $v, 2), 2, '.', '');
    }
}
