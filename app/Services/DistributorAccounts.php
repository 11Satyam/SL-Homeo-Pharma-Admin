<?php

namespace App\Services;

use App\Models\Distributor;
use App\Models\DistributorInvoice;
use App\Models\DistributorInvoiceItem;
use App\Models\DistributorPayment;
use App\Models\DistributorPaymentReminder;
use App\Models\StockBalance;
use App\Support\Fmt;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read side of company → distributor receivables. Every balance is calculated here from invoices, payments and
 * active allocations — the dashboard, the distributor-wise table, the reports and the exports all use these
 * methods, so their figures always agree.
 *
 *   invoice pending        = invoice total − active allocations
 *   distributor advance    = active payments − active allocations
 *   distributor net        = live invoices − active payments  (= invoice pending − advance)
 *   distributor pending    = max(0, net);  credit = max(0, −net)
 */
class DistributorAccounts
{
    /**
     * One row per distributor. Without a date range: the full account (payments, advances, net outstanding).
     * With a range: only invoices dated inside it, and what has been paid against those invoices (no advances).
     *
     * @return Collection<int, object>
     */
    public function rows(?string $from = null, ?string $to = null): Collection
    {
        $today = today()->toDateString();
        $ranged = (bool) ($from || $to);

        $invoiceSub = DistributorInvoice::live()
            ->when($from, fn ($q, $v) => $q->whereDate('invoice_date', '>=', $v))
            ->when($to, fn ($q, $v) => $q->whereDate('invoice_date', '<=', $v))
            ->select('distributor_invoices.distributor_id', 'distributor_invoices.total', 'distributor_invoices.due_date')
            ->selectRaw(DistributorInvoice::PAID_SQL.' as paid');
        $inv = DB::query()->fromSub($invoiceSub, 'x')->groupBy('distributor_id')
            ->selectRaw('distributor_id, COUNT(*) as invoices, SUM(total) as invoiced, SUM(paid) as allocated,'
                .' SUM(CASE WHEN total - paid > 0.004 THEN 1 ELSE 0 END) as open_invoices,'
                .' SUM(CASE WHEN total - paid > 0.004 AND due_date < ? THEN total - paid ELSE 0 END) as overdue,'
                .' SUM(CASE WHEN total - paid > 0.004 AND due_date < ? THEN 1 ELSE 0 END) as overdue_invoices,'
                .' MIN(CASE WHEN total - paid > 0.004 AND due_date < ? THEN due_date END) as oldest_overdue', [$today, $today, $today])
            ->get()->keyBy('distributor_id');

        $pay = DistributorPayment::active()->groupBy('distributor_id')
            ->selectRaw('distributor_id, SUM(amount) as received, COUNT(*) as payments, MAX(payment_date) as last_payment')
            ->get()->keyBy('distributor_id');
        $reminded = DistributorPaymentReminder::groupBy('distributor_id')->selectRaw('distributor_id, MAX(created_at) as last_at')->pluck('last_at', 'distributor_id');

        return Distributor::orderBy('business_name')->get()->map(function (Distributor $d) use ($inv, $pay, $reminded, $ranged) {
            $i = $inv->get($d->id);
            $p = $pay->get($d->id);
            $invoiced = self::m($i->invoiced ?? 0);
            $allocated = self::m($i->allocated ?? 0);
            $received = $ranged ? $allocated : self::m($p->received ?? 0);
            $net = bcsub($invoiced, $received, 2);
            $row = (object) [
                'distributor' => $d,
                'invoices' => (int) ($i->invoices ?? 0),
                'invoiced' => $invoiced,
                'received' => $received,
                'allocated' => $allocated,
                'advance' => $ranged ? '0.00' : bcsub($received, $allocated, 2),
                'invoice_pending' => bcsub($invoiced, $allocated, 2),
                'pending' => bccomp($net, '0', 2) > 0 ? $net : '0.00',
                'credit' => bccomp($net, '0', 2) < 0 ? bcmul($net, '-1', 2) : '0.00',
                'overdue' => self::m($i->overdue ?? 0),
                'open_invoices' => (int) ($i->open_invoices ?? 0),
                'overdue_invoices' => (int) ($i->overdue_invoices ?? 0),
                'days_overdue' => ! empty($i?->oldest_overdue) ? (int) Carbon::parse($i->oldest_overdue)->startOfDay()->diffInDays(today()) : 0,
                'payments' => (int) ($p->payments ?? 0),
                'last_payment' => ! empty($p?->last_payment) ? Carbon::parse($p->last_payment) : null,
                'last_reminder' => ($r = $reminded->get($d->id)) ? Carbon::parse($r) : null,
            ];
            $row->status = self::status($row);

            return $row;
        });
    }

    /** paid | partial | unpaid | overdue | no_dues — overdue wins, then whether anything is left to pay. */
    public static function status(object $row): string
    {
        if (bccomp($row->invoiced, '0', 2) === 0 && bccomp($row->received, '0', 2) === 0) {
            return 'no_dues';
        }
        if (bccomp($row->overdue, '0', 2) > 0) {
            return 'overdue';
        }
        if (bccomp($row->pending, '0', 2) <= 0) {
            return 'paid';
        }

        return bccomp($row->received, '0', 2) > 0 ? 'partial' : 'unpaid';
    }

    /** Column totals for a set of rows. */
    public function totals(Collection $rows): array
    {
        $sum = fn (string $k) => $rows->reduce(fn ($c, $r) => bcadd($c, $r->{$k}, 2), '0.00');

        return ['invoiced' => $sum('invoiced'), 'received' => $sum('received'), 'allocated' => $sum('allocated'), 'advance' => $sum('advance'),
            'pending' => $sum('pending'), 'credit' => $sum('credit'), 'overdue' => $sum('overdue'), 'invoice_pending' => $sum('invoice_pending')];
    }

    /** Head-office financial overview (dashboard cards). Totals are the distributor-wise totals, so the two always match. */
    public function kpis(): array
    {
        $rows = $this->rows();
        $t = $this->totals($rows);
        $stockValue = StockBalance::join('locations', 'locations.id', '=', 'stock_balances.location_id')
            ->join('products', 'products.id', '=', 'stock_balances.product_id')
            ->where('locations.type', 'distributor')->where('stock_balances.qty', '>', 0)
            ->sum(DB::raw('stock_balances.qty * products.selling_price'));

        return $t + [
            'units' => (int) DistributorInvoiceItem::whereHas('invoice', fn ($q) => $q->live())->sum('qty'),
            'invoice_count' => (int) $rows->sum('invoices'),
            'stock_value' => self::m($stockValue),
            'active_distributors' => Distributor::where('status', 'active')->count(),
            'owing' => $rows->filter(fn ($r) => bccomp($r->pending, '0', 2) > 0)->count(),
            'overdue_distributors' => $rows->filter(fn ($r) => bccomp($r->overdue, '0', 2) > 0)->count(),
            'overdue_invoices' => (int) $rows->sum('overdue_invoices'),
            'top' => $rows->filter(fn ($r) => bccomp($r->pending, '0', 2) > 0)->sortByDesc(fn ($r) => (float) $r->pending)->take(5)->values(),
        ];
    }

    /** One distributor's account (the same row the distributor-wise table shows). */
    public function account(Distributor $d): object
    {
        return $this->rows()->first(fn ($r) => $r->distributor->id === $d->id);
    }

    /** Open invoices, oldest due first — the order payments are applied in. */
    public function openInvoices(Distributor $d): Collection
    {
        return DistributorInvoice::pending()->withMoney()->where('distributor_id', $d->id)->orderBy('due_date')->orderBy('id')->get();
    }

    /** Active payments with an unallocated (advance) balance, oldest first. */
    public function advances(Distributor $d): Collection
    {
        return DistributorPayment::withAdvance()->withAllocated()->where('distributor_id', $d->id)->orderBy('payment_date')->orderBy('id')->get();
    }

    /**
     * Running account statement. Debits: invoices raised, payments reversed. Credits: payments received, invoices cancelled.
     * Each reversal is its own dated entry; the original stays in place.
     *
     * @return array{opening: string, closing: string, debit: string, credit: string, entries: Collection}
     */
    public function ledger(Distributor $d, ?string $from = null, ?string $to = null): array
    {
        $e = collect();
        foreach (DistributorInvoice::with('transfer')->where('distributor_id', $d->id)->get() as $i) {
            $e->push((object) ['date' => $i->invoice_date->copy(), 'at' => $i->created_at, 'kind' => 'invoice', 'ref' => $i->number,
                'text' => 'Stock transfer '.($i->transfer?->number ?? '').' · Invoice '.$i->number, 'debit' => (string) $i->total, 'credit' => null,
                'href' => route('erp.finance.invoice', $i)]);
            if ($i->status === 'cancelled' && $i->cancelled_at) {
                $e->push((object) ['date' => $i->cancelled_at->copy()->startOfDay(), 'at' => $i->cancelled_at, 'kind' => 'invoice_cancelled', 'ref' => $i->number,
                    'text' => 'Invoice '.$i->number.' cancelled'.($i->cancel_reason ? ' — '.$i->cancel_reason : ''), 'debit' => null, 'credit' => (string) $i->total,
                    'href' => route('erp.finance.invoice', $i)]);
            }
        }
        foreach (DistributorPayment::where('distributor_id', $d->id)->get() as $p) {
            $how = Fmt::label($p->method).($p->transaction_ref ? ' · '.$p->transaction_ref : '');
            $e->push((object) ['date' => $p->payment_date->copy(), 'at' => $p->created_at, 'kind' => 'payment', 'ref' => $p->receipt_number,
                'text' => 'Payment received '.$p->receipt_number.' · '.$how, 'debit' => null, 'credit' => (string) $p->amount,
                'href' => route('erp.finance.receipt', $p)]);
            if ($p->status === 'reversed' && $p->reversed_at) {
                $e->push((object) ['date' => $p->reversed_at->copy()->startOfDay(), 'at' => $p->reversed_at, 'kind' => 'payment_reversed', 'ref' => $p->receipt_number,
                    'text' => 'Payment '.$p->receipt_number.' reversed'.($p->reversal_reason ? ' — '.$p->reversal_reason : ''), 'debit' => (string) $p->amount, 'credit' => null,
                    'href' => route('erp.finance.receipt', $p)]);
            }
        }
        // Date, then when it was entered; on a tie, originals before reversals so the running balance reads naturally.
        $rank = ['invoice' => 0, 'payment' => 1, 'invoice_cancelled' => 2, 'payment_reversed' => 2];
        $key = fn ($x) => [$x->date->toDateString(), $x->at?->getTimestamp() ?? 0, $rank[$x->kind]];
        $e = $e->sort(fn ($a, $b) => $key($a) <=> $key($b))->values();

        $opening = '0.00';
        $rows = collect();
        $bal = '0.00';
        $dr = $cr = '0.00';
        foreach ($e as $x) {
            $bal = bcsub(bcadd($bal, $x->debit ?? '0', 2), $x->credit ?? '0', 2);
            if ($from && $x->date->toDateString() < $from) {
                $opening = $bal;

                continue;
            }
            if ($to && $x->date->toDateString() > $to) {
                continue;
            }
            $x->balance = $bal;
            $dr = bcadd($dr, $x->debit ?? '0', 2);
            $cr = bcadd($cr, $x->credit ?? '0', 2);
            $rows->push($x);
        }

        return ['opening' => $opening, 'closing' => bcsub(bcadd($opening, $dr, 2), $cr, 2), 'debit' => $dr, 'credit' => $cr, 'entries' => $rows];
    }

    /** Prefilled reminder text: one invoice, or every open invoice of the distributor. */
    public function reminderMessage(Distributor $d, ?DistributorInvoice $invoice = null): string
    {
        $company = config('finance.company_name', 'SL Homoeo Pharma');
        $lines = ["Dear {$d->business_name},", '', "This is a payment reminder from {$company}.", ''];
        if ($invoice) {
            $lines[] = 'Invoice: '.$invoice->number;
            $lines[] = 'Invoice Date: '.$invoice->invoice_date->format('d M Y');
            $lines[] = 'Invoice Amount: '.Fmt::inr($invoice->total);
            $lines[] = 'Amount Received: '.Fmt::inr($invoice->paidAmount());
            $lines[] = 'Outstanding Amount: '.Fmt::inr($invoice->pendingAmount());
            $lines[] = 'Due Date: '.$invoice->due_date->format('d M Y').($invoice->isOverdue() ? ' ('.$invoice->daysOverdue().' days overdue)' : '');
        } else {
            $acc = $this->account($d);
            foreach ($this->openInvoices($d)->take(15) as $i) {
                $lines[] = '• '.$i->number.' dated '.$i->invoice_date->format('d M Y').': '.Fmt::inr($i->pendingAmount()).' pending (due '.$i->due_date->format('d M Y').')';
            }
            $lines[] = '';
            $lines[] = 'Total Stock Value: '.Fmt::inr($acc->invoiced);
            $lines[] = 'Amount Received: '.Fmt::inr($acc->received);
            $lines[] = 'Outstanding Amount: '.Fmt::inr($acc->pending);
            if (bccomp($acc->overdue, '0', 2) > 0) {
                $lines[] = 'Overdue: '.Fmt::inr($acc->overdue);
            }
        }
        array_push($lines, '', 'Kindly clear the pending payment.', '', 'Thank you,', $company);

        return implode("\n", $lines);
    }

    /** DB sums arrive as strings (MySQL) or floats (SQLite): normalise to a 2dp string. */
    public static function m($v): string
    {
        return number_format(round((float) $v, 2), 2, '.', '');
    }
}
