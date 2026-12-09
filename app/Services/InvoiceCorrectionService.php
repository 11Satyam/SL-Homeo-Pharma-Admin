<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\InvoiceRevision;
use App\Models\Order;
use App\Models\PaymentAllocation;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Correct a shop invoice after delivery: change delivered quantities, add products, or remove them (quantity 0).
 *
 * Rules, all applied in one transaction with the invoice and order locked:
 *  - Stock moves only by the difference between the old and new quantity of each line, as `invoice_correction`
 *    ledger entries (distributor → customer for more, customer → distributor for less). The ledger key carries the
 *    revision number, and the caller must name the revision it edited, so a double submit cannot post twice.
 *  - A line can't go below what the shop has already returned (that part is already credited by a credit note).
 *  - Prices come from the order line (or the product master for an added product), never from the form.
 *  - If the new total is less than what is already paid + credited, the excess allocations are taken off this
 *    invoice, newest first. The money stays on the payment as the shop's advance (credit), as for any overpayment.
 *  - The invoice keeps its number; a revision row keeps the lines before and after, who, when and why.
 */
class InvoiceCorrectionService
{
    public function __construct(private StockService $stock, private SalesService $sales) {}

    /**
     * @param  array<int,int|string|null>  $quantities  [order_line_id => new delivered qty]; missing lines keep their qty
     * @param  array<int,array{product_id:int,qty:int,discount_pct?:float|string|null}>  $added  new products
     */
    public function correct(Invoice $invoice, array $quantities, array $added, string $reason, int $expectedRevision): InvoiceRevision
    {
        return DB::transaction(function () use ($invoice, $quantities, $added, $reason, $expectedRevision) {
            $inv = Invoice::lockForUpdate()->findOrFail($invoice->id);
            if ((int) $inv->revision !== $expectedRevision) {
                throw new RuntimeException("Invoice {$inv->number} was changed by someone else while you were editing (it is now revision {$inv->revision}). Reload the page and make the correction again.");
            }
            $order = Order::lockForUpdate()->findOrFail($inv->order_id);
            if (! in_array($order->status, ['delivered', 'partially_delivered'], true)) {
                throw new RuntimeException("Order {$order->number} is {$order->status}; only a delivered order's invoice can be corrected.");
            }
            $lines = $order->lines()->with('product')->lockForUpdate()->get();
            $before = $this->snapshot($lines);
            $loc = $this->sales->locationFor($order->distributor_id);
            $plan = [];   // [line|null, product, old, new]
            $errors = [];

            foreach ($lines as $l) {
                $raw = $quantities[$l->id] ?? null;
                $new = ($raw === null || $raw === '') ? (int) $l->delivered_qty : (int) $raw;
                if ($new < 0) {
                    $errors["qty.{$l->id}"] = "{$l->product->name}: quantity cannot be negative.";
                } elseif ($new < (int) $l->returned_qty) {
                    $errors["qty.{$l->id}"] = "{$l->product->name}: the shop already returned {$l->returned_qty}, so the invoice cannot show fewer than {$l->returned_qty}.";
                }
                $plan[] = [$l, $l->product, (int) $l->delivered_qty, $new];
            }
            $onOrder = $lines->pluck('product_id')->all();
            $seen = [];
            foreach ($added as $n => $a) {
                $pid = (int) ($a['product_id'] ?? 0);
                $qty = (int) ($a['qty'] ?? 0);
                if (! $pid && ! $qty) {
                    continue;
                }
                $p = Product::where('active', true)->find($pid);
                if (! $p) {
                    $errors["add.{$n}.product_id"] = 'Choose an active product to add.';
                } elseif ($qty < 1) {
                    $errors["add.{$n}.qty"] = "Enter how many {$p->name} to add (at least 1).";
                } elseif (in_array($pid, $onOrder, true) || isset($seen[$pid])) {
                    $errors["add.{$n}.product_id"] = "{$p->name} is already on this invoice. Change its quantity in the list above instead.";
                } else {
                    $seen[$pid] = true;
                    $pct = round(min(100, max(0, (float) ($a['discount_pct'] ?? 0))), 2);
                    $plan[] = [null, $p, 0, $qty, $pct];
                }
            }
            if ($errors) {
                throw ValidationException::withMessages($errors);
            }
            if (! array_filter($plan, fn ($x) => $x[2] !== $x[3])) {
                throw ValidationException::withMessages(['qty' => 'Nothing changed. Change a quantity or add a product.']);
            }
            if (! array_filter($plan, fn ($x) => $x[3] > 0)) {
                throw ValidationException::withMessages(['qty' => 'At least one product must stay on the invoice. If the shop returned everything, record a return on the order instead.']);
            }

            // Enough free stock at the distributor for every increase? Check them all so the user can fix everything at once.
            $short = [];
            foreach ($plan as $x) {
                $up = $x[3] - $x[2];
                if ($up > 0 && ($free = $this->stock->available($loc, $x[1]->id)) < $up) {
                    $short[] = "{$x[1]->name} (needs {$up} more, ".($free > 0 ? "only {$free}" : 'none').' in stock)';
                }
            }
            if ($short) {
                throw ValidationException::withMessages(['qty' => "Not enough stock at {$loc->name} for ".implode(', ', $short).'. Lower these quantities or get stock transferred to the distributor first.']);
            }

            $rev = (int) $inv->revision + 1;
            $customer = \App\Models\Location::system('customer');
            $changes = [];
            foreach ($plan as $x) {
                [$l, $p, $old, $new] = $x;
                if ($l === null) {
                    $l = $order->lines()->create(['product_id' => $p->id, 'qty' => $new, 'delivered_qty' => 0, 'price' => $p->selling_price, 'tax_rate' => $p->tax_rate]
                        + ($x[4] > 0 ? ['discount_pct' => $x[4]] : []));
                }
                $diff = $new - $old;
                if ($diff === 0) {
                    continue;
                }
                $key = "invcor-{$inv->id}-{$rev}-{$l->id}";
                $diff > 0
                    ? $this->stock->move($p->id, $loc, $customer, $diff, 'invoice_correction', $key, $inv->number, "Invoice {$inv->number} revision {$rev}: {$reason}")
                    : $this->stock->move($p->id, $customer, $loc, -$diff, 'invoice_correction', $key, $inv->number, "Invoice {$inv->number} revision {$rev}: {$reason}");
                $l->update(['delivered_qty' => $new, 'qty' => max((int) $l->qty, $new)]);
                $changes[] = ['line_id' => $l->id, 'product_id' => $p->id, 'product' => $p->name, 'before' => $old, 'after' => $new, 'difference' => $diff];
            }

            $lines = $order->lines()->with('product')->get();
            $total = $lines->reduce(fn ($c, $l) => bcadd($c, $this->sales->lineTotal($l->price, $l->tax_rate, (int) $l->delivered_qty, $l->discount_pct ?? 0), 2), '0.00');
            $released = $this->releaseExcess($inv, $total);

            $oldTotal = (string) $inv->total;
            $inv->update(['total' => $total, 'revision' => $rev, 'revised_at' => now(), 'original_total' => $inv->original_total ?? $oldTotal]);
            $order->update(['total' => $total]); // the order's status stays as it was: a correction changes the bill, not the delivery history

            $r = InvoiceRevision::create([
                'invoice_id' => $inv->id, 'revision' => $rev, 'user_id' => auth()->id(), 'reason' => $reason,
                'total_before' => $oldTotal, 'total_after' => $total,
                'lines_before' => $before, 'lines_after' => $this->snapshot($lines), 'changes' => $changes,
                'released' => $released ?: null, 'created_at' => now(),
            ]);
            AuditLog::record('invoice.corrected', $inv, ['revision' => $rev, 'reason' => $reason, 'total_before' => $oldTotal, 'total_after' => $total,
                'changes' => $changes, 'released' => $released]);

            return $r;
        });
    }

    /**
     * When paid + credited exceeds the new total, take the excess off this invoice's allocations, newest first.
     * The released money stays on the payment, unallocated: the shop's advance.
     *
     * @return list<array{payment_id:int, receipt:?string, amount:string}>
     */
    private function releaseExcess(Invoice $inv, string $total): array
    {
        $credits = (string) $inv->creditNotes()->sum('amount');
        $allocs = PaymentAllocation::where('invoice_id', $inv->id)->orderByDesc('id')->lockForUpdate()->get();
        $paid = $allocs->reduce(fn ($c, $a) => bcadd($c, (string) $a->amount, 2), '0.00');
        $excess = bcsub(bcadd($paid, $credits, 2), $total, 2);
        $out = [];
        foreach ($allocs as $a) {
            if (bccomp($excess, '0', 2) <= 0) {
                break;
            }
            $take = bccomp((string) $a->amount, $excess, 2) <= 0 ? (string) $a->amount : $excess;
            $left = bcsub((string) $a->amount, $take, 2);
            bccomp($left, '0', 2) > 0 ? $a->update(['amount' => $left]) : $a->delete();
            $out[] = ['payment_id' => $a->payment_id, 'receipt' => \App\Models\Payment::whereKey($a->payment_id)->value('receipt_number'), 'amount' => $take, 'allocation_before' => (string) $a->amount];
            $excess = bcsub($excess, $take, 2);
        }

        return $out;
    }

    /** What the invoice shows: lines with a delivered quantity, with the price snapshot and the line amount. */
    private function snapshot($lines): array
    {
        return $lines->where('delivered_qty', '>', 0)->values()->map(fn ($l) => [
            'line_id' => $l->id, 'product_id' => $l->product_id, 'product' => $l->product->name, 'sku' => $l->product->sku,
            'qty' => (int) $l->delivered_qty, 'returned' => (int) $l->returned_qty, 'price' => number_format((float) $l->price, 2, '.', ''),
            'discount_pct' => (float) ($l->discount_pct ?? 0), 'tax_rate' => (float) $l->tax_rate,
            'amount' => $this->sales->lineTotal($l->price, $l->tax_rate, (int) $l->delivered_qty, $l->discount_pct ?? 0),
        ])->all();
    }
}
