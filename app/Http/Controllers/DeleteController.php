<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\CartItem;
use App\Models\Distributor;
use App\Models\DoctorVisit;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Location;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Product;
use App\Models\Shop;
use App\Models\StockBalance;
use App\Models\Transfer;
use App\Models\User;
use App\Services\SalesService;
use App\Services\StockService;
use App\Support\Fmt;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Delete actions across the admin panel. Nothing that other records depend on is ever removed silently:
 *  - a record with no history is deleted outright;
 *  - a product, user or shop that past orders, invoices or the stock ledger still refer to is archived instead
 *    (hidden from every list and picker, unable to sign in or be ordered) so old invoices keep showing its name;
 *  - things that would leave money or stock wrong (stock on hand, dues, verified payments, dispatched transfers)
 *    are refused with the reason and what to do first.
 * "Has history" is decided by the database's own foreign keys: the delete is tried inside a savepoint and
 * rolled back if anything still points at the record. Every delete is written to the audit log.
 */
class DeleteController extends Controller
{
    private function own(?int $distributorId): void
    {
        $id = auth()->user()->scopedDistributorId();
        abort_if($id && $id !== $distributorId, 403);
    }

    private function done(string $message)
    {
        return back()->with('status', $message);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['action' => $message]);
    }

    /** Run $delete in a savepoint; false (and nothing changed) when foreign keys show the record is still in use. */
    private static function tryDelete(callable $delete): bool
    {
        try {
            DB::transaction($delete);

            return true;
        } catch (QueryException $e) {
            if (self::isForeignKeyViolation($e)) {
                return false;
            }
            throw $e;
        }
    }

    private static function isForeignKeyViolation(QueryException $e): bool
    {
        // MySQL 1451 "Cannot delete or update a parent row"; SQLite "FOREIGN KEY constraint failed".
        return in_array($e->errorInfo[1] ?? null, [1451], true) || stripos($e->getMessage(), 'foreign key constraint') !== false;
    }

    // ---------- Products ----------
    public function product(Product $product)
    {
        abort_if($product->archived_at, 404);
        $name = $product->name;
        $internal = StockBalance::where('product_id', $product->id)
            ->whereHas('location', fn ($l) => $l->whereIn('type', ['warehouse', 'distributor', 'transit']))
            ->selectRaw('COALESCE(SUM(qty), 0) as qty, COALESCE(SUM(reserved), 0) as reserved')->first();
        if ((int) $internal->qty !== 0) {
            $this->fail("\"{$name}\" still has {$internal->qty} unit(s) in stock. Transfer, sell or write them off first, then delete the product.");
        }
        if ((int) $internal->reserved !== 0) {
            $this->fail("\"{$name}\" is reserved on open orders. Deliver or cancel them first.");
        }
        $openTransfer = Transfer::whereIn('status', ['draft', 'approved', 'in_transit', 'partially_received'])
            ->whereHas('lines', fn ($l) => $l->where('product_id', $product->id))->pluck('number');
        if ($openTransfer->isNotEmpty()) {
            $this->fail("\"{$name}\" is on open transfers ({$openTransfer->implode(', ')}). Finish or delete them first.");
        }

        $deleted = self::tryDelete(function () use ($product) {
            CartItem::where('product_id', $product->id)->delete();
            StockBalance::where('product_id', $product->id)->delete();
            $product->delete();
        });
        if (! $deleted) {
            CartItem::where('product_id', $product->id)->delete();
            $product->update(['active' => false, 'archived_at' => now()]);
        }
        AuditLog::record($deleted ? 'product.deleted' : 'product.archived', $product, $product->only('name', 'sku', 'selling_price'));

        return $this->done($deleted
            ? "Product \"{$name}\" deleted."
            : "Product \"{$name}\" deleted. It appears on past orders or in the stock ledger, so those records still show its name.");
    }

    // ---------- Users & staff ----------
    public function user(Request $r, User $user)
    {
        $me = $r->user();
        $this->own($user->distributor_id);
        abort_if($user->status === 'deleted', 404);
        if ($user->id === $me->id) {
            $this->fail('You cannot delete your own account.');
        }
        if (! $me->hasRole('admin') && ! $user->hasRole('staff')) {
            $this->fail('You can delete field staff only. Ask the admin to remove other users.');
        }
        if ($user->hasRole('admin') && User::where('role', 'admin')->where('status', 'active')->where('id', '!=', $user->id)->doesntExist()) {
            $this->fail('This is the only active admin. Add another admin before deleting this one.');
        }
        $name = $user->name;
        $snapshot = $user->only('name', 'email', 'phone', 'role', 'distributor_id');

        $deleted = self::tryDelete(function () use ($user) {
            $user->tokens()->delete();
            DB::table('sessions')->where('user_id', $user->id)->delete();
            $user->delete();
        });
        if (! $deleted) {
            // Keeps the row for history (orders, payments, visits…) but frees the email and mobile for reuse.
            $user->tokens()->delete();
            DB::table('sessions')->where('user_id', $user->id)->delete();
            $user->forceFill([
                'status' => 'deleted', 'phone' => null, 'remember_token' => Str::random(60),
                'email' => Str::limit('deleted.'.$user->id.'.'.$user->email, 250, ''),
            ])->save();
        }
        AuditLog::record($deleted ? 'user.deleted' : 'user.archived', $user, $snapshot);

        return $this->done($deleted
            ? "{$name} deleted."
            : "{$name} deleted and signed out everywhere. Their past orders, payments and visits still show their name; the email and mobile number can be used again.");
    }

    // ---------- Shops ----------
    public function shop(Shop $shop)
    {
        $this->own($shop->distributor_id);
        abort_if($shop->status === 'deleted', 404);
        $name = $shop->name;
        $due = Invoice::where('shop_id', $shop->id)->get()->reduce(fn ($c, $i) => bcadd($c, $i->outstanding(), 2), '0');
        if (bccomp($due, '0', 2) > 0) {
            $this->fail("\"{$name}\" still owes ".Fmt::money($due).'. Collect it (or delete the unpaid invoices) before deleting the shop.');
        }
        $paid = (string) Payment::where('shop_id', $shop->id)->sum('amount');
        $used = (string) PaymentAllocation::whereIn('payment_id', Payment::where('shop_id', $shop->id)->select('id'))->sum('amount');
        if (bccomp(bcsub($paid, $used, 2), '0', 2) > 0) {
            $this->fail("\"{$name}\" has ".Fmt::money(bcsub($paid, $used, 2)).' of advance payment not used against any invoice. Settle it before deleting the shop.');
        }
        $open = Order::where('shop_id', $shop->id)->whereIn('status', ['draft', 'confirmed', 'packed', 'out_for_delivery'])->pluck('number');
        if ($open->isNotEmpty()) {
            $this->fail("\"{$name}\" has open orders ({$open->implode(', ')}). Deliver or cancel them first.");
        }

        $deleted = self::tryDelete(fn () => $shop->delete());
        if (! $deleted) {
            $shop->update(['status' => 'deleted']);
        }
        AuditLog::record($deleted ? 'shop.deleted' : 'shop.archived', $shop, $shop->only('name', 'area', 'phone', 'distributor_id'));

        return $deleted ? redirect()->route('erp.shops')->with('status', "Shop \"{$name}\" deleted.")
            : redirect()->route('erp.shops')->with('status', "Shop \"{$name}\" deleted. Its past orders and invoices are kept.");
    }

    // ---------- Distributors (admin) ----------
    public function distributor(Distributor $distributor)
    {
        $name = $distributor->business_name;
        $loc = Location::where('type', 'distributor')->where('distributor_id', $distributor->id)->first();
        $held = $loc ? (int) StockBalance::where('location_id', $loc->id)->sum('qty') : 0;
        if ($held !== 0) {
            $this->fail("{$name} still holds {$held} unit(s) of stock. Bring the stock back or write it off first.");
        }
        $deleted = self::tryDelete(function () use ($distributor, $loc) {
            foreach ($distributor->users as $u) {
                $u->tokens()->delete();
                DB::table('sessions')->where('user_id', $u->id)->delete();
                $u->delete();
            }
            if ($loc) {
                StockBalance::where('location_id', $loc->id)->delete();
                $loc->delete();
            }
            $distributor->delete();
        });
        if (! $deleted) {
            $this->fail("{$name} already has shops, orders, transfers, payments or other history, so it can't be deleted. Use Deactivate instead: its users are locked out and all records are kept.");
        }
        AuditLog::record('distributor.deleted', $distributor, $distributor->only('business_name', 'code', 'gstin', 'email'));

        return redirect()->route('erp.distributors')->with('status', "Distributor \"{$name}\" deleted with its stock location and logins.");
    }

    // ---------- Shop invoices ----------
    /**
     * Delete a shop invoice: the delivered goods go back into the distributor's stock, any payment allocated to it
     * stays with the shop as an advance, and the order is marked cancelled. Refused once returns (credit notes) exist.
     */
    public function invoice(Request $r, Invoice $invoice, StockService $stock, SalesService $sales)
    {
        $this->own($invoice->distributor_id);
        $reason = trim((string) $r->validate(['reason' => 'required|string|max:255'], ['reason.required' => 'Write why this invoice is being deleted.'])['reason']);
        $number = $invoice->number;

        $released = DB::transaction(function () use ($invoice, $reason, $stock, $sales) {
            $inv = Invoice::lockForUpdate()->findOrFail($invoice->id);
            if ($inv->creditNotes()->exists()) {
                $this->fail("Invoice {$inv->number} has returns (credit notes) recorded against it, so it can't be deleted. Use “Correct invoice” to change it instead.");
            }
            $order = Order::lockForUpdate()->with('lines.product')->findOrFail($inv->order_id);
            $loc = $sales->locationFor($order->distributor_id);
            $customer = Location::system('customer');
            $lines = [];
            foreach ($order->lines as $l) {
                if ((int) $l->delivered_qty > 0) {
                    $stock->move($l->product_id, $customer, $loc, (int) $l->delivered_qty, 'invoice_deleted', "invdel-{$inv->id}-{$l->id}", $inv->number, $reason);
                    $lines[] = ['product' => $l->product->name, 'qty' => (int) $l->delivered_qty, 'price' => (string) $l->price, 'discount_pct' => (float) $l->discount_pct, 'tax_rate' => (string) $l->tax_rate];
                    $l->update(['delivered_qty' => 0]);
                }
            }
            $allocs = PaymentAllocation::where('invoice_id', $inv->id)->with('payment')->get();
            $released = $allocs->map(fn ($a) => ['payment_id' => $a->payment_id, 'receipt' => $a->payment?->receipt_number, 'amount' => (string) $a->amount])->all();
            PaymentAllocation::where('invoice_id', $inv->id)->delete();
            DB::table('invoice_revisions')->where('invoice_id', $inv->id)->delete();
            $order->update(['status' => 'cancelled', 'failure_reason' => Str::limit("Invoice {$inv->number} deleted: {$reason}", 255, '')]);
            AuditLog::record('invoice.deleted', $inv, ['number' => $inv->number, 'order' => $order->number, 'total' => (string) $inv->total,
                'issue_date' => $inv->issue_date?->toDateString(), 'lines' => $lines, 'released' => $released, 'reason' => $reason]);
            $inv->delete();

            return $allocs->sum('amount');
        });

        return redirect()->route('erp.invoices')->with('status', "Invoice {$number} deleted. The goods are back in the distributor's stock and the order is cancelled."
            .($released > 0 ? ' '.Fmt::money($released).' already paid on it stays with the shop as an advance.' : ''));
    }

    // ---------- Transfers (not yet dispatched) ----------
    public function transfer(Transfer $transfer)
    {
        if (! in_array($transfer->status, ['draft', 'approved'], true)) {
            $this->fail("Transfer {$transfer->number} has already been dispatched, so its stock has moved and an invoice was raised. It can't be deleted; cancel the distributor invoice from Distributor Outstanding if needed.");
        }
        $number = $transfer->number;
        DB::transaction(function () use ($transfer) {
            $t = Transfer::lockForUpdate()->with('lines.product')->findOrFail($transfer->id);
            AuditLog::record('transfer.deleted', $t, ['number' => $t->number, 'status' => $t->status,
                'lines' => $t->lines->map(fn ($l) => ['product' => $l->product?->name, 'qty' => $l->qty])->all()]);
            $t->delete(); // lines cascade
        });

        return $this->done("Transfer {$number} deleted.");
    }

    // ---------- Shop payments (unverified only) ----------
    public function payment(Payment $payment)
    {
        $this->own($payment->distributor_id);
        if ($payment->status !== 'collected') {
            $this->fail('Verified payments are part of the reconciled accounts and can\'t be deleted.');
        }
        $label = $payment->receipt_number ?: '#'.$payment->id;
        DB::transaction(function () use ($payment) {
            AuditLog::record('payment.deleted', $payment, $payment->only('shop_id', 'amount', 'method', 'reference', 'receipt_number', 'collected_by')
                + ['allocations' => $payment->allocations->map->only('invoice_id', 'amount')->all()]);
            $payment->delete(); // allocations cascade: the invoices it paid are due again
        });

        return $this->done("Payment {$label} of ".Fmt::money($payment->amount).' deleted. Invoices it was paying are due again.');
    }

    // ---------- Expenses ----------
    public function expense(Expense $expense)
    {
        $this->own($expense->distributor_id);
        if ($expense->status === 'approved') {
            $this->fail('Approved expenses can\'t be deleted. Only expenses awaiting review or rejected ones can.');
        }
        AuditLog::record('expense.deleted', $expense, $expense->only('user_id', 'category', 'amount', 'expense_date', 'status'));
        $path = $expense->receipt_path;
        $expense->delete();
        if ($path) {
            Storage::disk(config('fieldapp.expenses.receipt_disk'))->delete($path);
        }

        return $this->done('Expense of '.Fmt::money($expense->amount).' deleted.');
    }

    // ---------- Doctor visits ----------
    public function doctorVisit(DoctorVisit $visit)
    {
        $this->own($visit->distributor_id);
        AuditLog::record('doctor_visit.deleted', $visit, $visit->only('user_id', 'doctor_id', 'doctor_name', 'visited_at', 'purpose', 'latitude', 'longitude'));
        $path = $visit->photo_path;
        $visit->delete();
        if ($path) {
            Storage::disk(config('fieldapp.visits.photo_disk'))->delete($path);
        }

        return redirect()->route('erp.doctor-visits')->with('status', "Visit to {$visit->doctor_name} deleted.");
    }
}
