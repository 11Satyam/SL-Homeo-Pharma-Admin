<?php

namespace App\Http\Controllers;

use App\Models\Distributor;
use App\Models\DistributorInvoice;
use App\Models\DistributorPayment;
use App\Models\DistributorPaymentAllocation;
use App\Models\DistributorPaymentReminder;
use App\Services\DistributorAccounts;
use App\Services\DistributorBilling;
use App\Support\Fmt;
use App\Support\Xlsx;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Head-office finance: what each distributor owes for stock transferred to them, payments received, allocation,
 * ledger, reports and reminders. Reading: admin, accounts manager, viewer. Changing money: admin, accounts manager
 * (enforced by the route groups). Distributor and staff users never reach these pages.
 */
class DistributorFinanceController extends Controller
{
    private const STATUS_FILTERS = ['pending', 'unpaid', 'partial', 'paid', 'overdue'];

    public function __construct(private DistributorAccounts $accounts, private DistributorBilling $billing) {}

    private function done(string $message, array $next = [])
    {
        return back()->with('status', $message)->with('next', $next);
    }

    // ---------- Distributor-wise outstanding ----------
    public function index(Request $r)
    {
        $f = $r->validate([
            'q' => 'nullable|string|max:100', 'status' => ['nullable', Rule::in(self::STATUS_FILTERS)],
            'from' => 'nullable|date', 'to' => 'nullable|date|after_or_equal:from',
            'sort' => 'nullable|in:pending,overdue,invoiced,received,name', 'all' => 'nullable|boolean', 'format' => 'nullable|in:xlsx,pdf,print',
        ]);
        $rows = $this->filterRows($this->accounts->rows($f['from'] ?? null, $f['to'] ?? null), $f);
        $totals = $this->accounts->totals($rows);
        $ranged = ! empty($f['from']) || ! empty($f['to']);

        if ($format = $f['format'] ?? null) {
            $headers = ['Code', 'Distributor', 'Territory', 'Phone', 'Total stock value', 'Paid amount', 'Advance (unapplied)', 'Pending amount', 'Overdue', 'Open invoices', 'Days overdue', 'Last payment', 'Status'];
            $table = $rows->map(fn ($x) => [(string) $x->distributor->code, $x->distributor->business_name, (string) $x->distributor->area, (string) $x->distributor->phone,
                (float) $x->invoiced, (float) $x->received, (float) $x->advance, (float) $x->pending, (float) $x->overdue, $x->open_invoices, $x->days_overdue,
                $x->last_payment?->format('d M Y') ?? '', Fmt::status($x->status)[1]])->all();
            $foot = ['', 'TOTAL ('.$rows->count().' distributors)', '', '', (float) $totals['invoiced'], (float) $totals['received'], (float) $totals['advance'],
                (float) $totals['pending'], (float) $totals['overdue'], (int) $rows->sum('open_invoices'), '', '', ''];

            return $this->output($format, 'Distributor-wise outstanding payments', 'distributor-outstanding', $headers, $table, $foot, $this->range($f));
        }

        return view('erp.finance.index', [
            'rows' => $this->paginate($rows, 25, $r), 'totals' => $totals, 'count' => $rows->count(), 'ranged' => $ranged,
            'kpis' => $this->accounts->kpis(), 'distributors' => Distributor::orderBy('business_name')->get(['id', 'business_name', 'code', 'status']),
        ]);
    }

    /** Search, status and sort for distributor rows (shared by the outstanding page and the summary report). */
    private function filterRows(Collection $rows, array $f): Collection
    {
        $gt0 = fn ($v) => bccomp($v, '0', 2) > 0;
        $q = Str::lower(trim((string) ($f['q'] ?? '')));
        $rows = $rows
            ->when($q !== '', fn ($c) => $c->filter(fn ($x) => Str::contains(Str::lower($x->distributor->business_name.' '.$x->distributor->code.' '.$x->distributor->area.' '.$x->distributor->phone), $q)))
            ->when(! empty($f['distributor_id']), fn ($c) => $c->filter(fn ($x) => $x->distributor->id === (int) $f['distributor_id']))
            ->when($f['status'] ?? null, fn ($c, $s) => $c->filter(fn ($x) => match ($s) {
                'pending' => $gt0($x->pending),
                'unpaid' => $gt0($x->pending) && ! $gt0($x->received),
                'partial' => $gt0($x->pending) && $gt0($x->received),
                'paid' => $gt0($x->invoiced) && ! $gt0($x->pending),
                'overdue' => $gt0($x->overdue),
            }))
            // Distributors with no invoices and no payments are hidden unless asked for or searched.
            ->when(empty($f['all']) && $q === '' && empty($f['distributor_id']), fn ($c) => $c->reject(fn ($x) => $x->status === 'no_dues'));
        $sort = $f['sort'] ?? 'pending';

        return ($sort === 'name' ? $rows->sortBy(fn ($x) => Str::lower($x->distributor->business_name))
            : $rows->sortByDesc(fn ($x) => [(float) $x->{$sort}, (float) $x->pending]))->values();
    }

    private function paginate(Collection $rows, int $per, Request $r): LengthAwarePaginator
    {
        $page = max(1, (int) $r->query('page', 1));

        return (new LengthAwarePaginator($rows->forPage($page, $per)->values(), $rows->count(), $per, $page, ['path' => $r->url()]))->withQueryString();
    }

    // ---------- One distributor ----------
    public function show(Request $r, Distributor $distributor)
    {
        $f = $r->validate([
            'tab' => 'nullable|in:invoices,payments,ledger,reminders', 'status' => ['nullable', Rule::in([...self::STATUS_FILTERS, 'cancelled'])],
            'from' => 'nullable|date', 'to' => 'nullable|date|after_or_equal:from', 'format' => 'nullable|in:xlsx,pdf,print',
        ]);
        $tab = $f['tab'] ?? 'invoices';
        $d = $distributor;
        $data = ['distributor' => $d, 'tab' => $tab, 'acc' => $this->accounts->account($d), 'open' => $this->accounts->openInvoices($d),
            'advances' => $this->accounts->advances($d), 'reminderText' => $this->accounts->reminderMessage($d),
            'lastReminder' => DistributorPaymentReminder::with('sender')->where('distributor_id', $d->id)->latest('id')->first()];

        if ($tab === 'invoices') {
            $data['invoices'] = DistributorInvoice::withMoney()->with('transfer')->withCount('items')->withSum('items as units', 'qty')
                ->where('distributor_id', $d->id)
                ->when($f['status'] ?? null, fn ($q, $s) => $q->paymentStatus($s))
                ->when($f['from'] ?? null, fn ($q, $v) => $q->whereDate('invoice_date', '>=', $v))
                ->when($f['to'] ?? null, fn ($q, $v) => $q->whereDate('invoice_date', '<=', $v))
                ->orderByDesc('invoice_date')->orderByDesc('id')->paginate(25)->withQueryString();
        } elseif ($tab === 'payments') {
            $data['payments'] = DistributorPayment::withAllocated()->with('allAllocations.invoice', 'creator', 'reverser')->where('distributor_id', $d->id)
                ->when($f['from'] ?? null, fn ($q, $v) => $q->whereDate('payment_date', '>=', $v))
                ->when($f['to'] ?? null, fn ($q, $v) => $q->whereDate('payment_date', '<=', $v))
                ->orderByDesc('payment_date')->orderByDesc('id')->paginate(25)->withQueryString();
        } elseif ($tab === 'ledger') {
            $ledger = $this->accounts->ledger($d, $f['from'] ?? null, $f['to'] ?? null);
            if ($format = $f['format'] ?? null) {
                $rows = $ledger['entries']->map(fn ($x) => [$x->date->format('d M Y'), $x->text, $x->debit !== null ? (float) $x->debit : '', $x->credit !== null ? (float) $x->credit : '', (float) $x->balance])->all();
                array_unshift($rows, ['', 'Opening balance', '', '', (float) $ledger['opening']]);

                return $this->output($format, "Outstanding ledger · {$d->business_name}", Str::slug($d->business_name.'-ledger'), ['Date', 'Transaction', 'Debit', 'Credit', 'Balance'],
                    $rows, ['', 'Closing balance', (float) $ledger['debit'], (float) $ledger['credit'], (float) $ledger['closing']], $this->range($f));
            }
            $data['ledger'] = $ledger;
        } else {
            $data['reminders'] = DistributorPaymentReminder::with('sender', 'invoice')->where('distributor_id', $d->id)->latest('id')->paginate(25)->withQueryString();
        }

        return view('erp.finance.distributor', $data);
    }

    public function invoice(DistributorInvoice $invoice)
    {
        $invoice->load('distributor', 'transfer.from', 'items', 'allAllocations.payment', 'allAllocations.creator', 'allAllocations.reverser', 'reminders.sender', 'canceller', 'creator');

        return view('erp.finance.invoice', ['invoice' => $invoice, 'advances' => $this->accounts->advances($invoice->distributor),
            'reminderText' => $this->accounts->reminderMessage($invoice->distributor, $invoice)]);
    }

    public function receipt(DistributorPayment $payment)
    {
        return view('erp.finance.receipt', ['p' => $payment->load('distributor', 'allAllocations.invoice', 'creator', 'reverser'),
            'open' => $payment->status === 'active' ? $this->accounts->openInvoices($payment->distributor) : collect()]);
    }

    public function proof(DistributorPayment $payment)
    {
        abort_unless($payment->proof_path && Storage::disk(config('finance.proof_disk', 'local'))->exists($payment->proof_path), 404);

        return Storage::disk(config('finance.proof_disk', 'local'))->download($payment->proof_path,
            'payment-proof-'.$payment->receipt_number.'.'.pathinfo($payment->proof_path, PATHINFO_EXTENSION));
    }

    // ---------- Reports ----------
    public function report(Request $r)
    {
        $f = $r->validate([
            'view' => 'nullable|in:invoices,summary', 'distributor_id' => 'nullable|integer|exists:distributors,id',
            'status' => ['nullable', Rule::in(self::STATUS_FILTERS)], 'from' => 'nullable|date', 'to' => 'nullable|date|after_or_equal:from',
            'format' => 'nullable|in:xlsx,pdf,print',
        ]);
        $view = $f['view'] ?? 'invoices';
        $format = $f['format'] ?? null;
        $distributors = Distributor::orderBy('business_name')->get(['id', 'business_name', 'code']);
        $who = ! empty($f['distributor_id']) ? $distributors->firstWhere('id', (int) $f['distributor_id'])?->business_name : null;

        if ($view === 'summary') {
            $rows = $this->filterRows($this->accounts->rows($f['from'] ?? null, $f['to'] ?? null), $f + ['sort' => 'pending']);
            $totals = $this->accounts->totals($rows);
            if ($format) {
                $headers = ['Code', 'Distributor', 'Invoices', 'Total stock value', 'Amount received', 'Pending amount', 'Overdue', 'Overdue invoices', 'Status'];
                $table = $rows->map(fn ($x) => [(string) $x->distributor->code, $x->distributor->business_name, $x->invoices, (float) $x->invoiced, (float) $x->received,
                    (float) $x->pending, (float) $x->overdue, $x->overdue_invoices, Fmt::status($x->status)[1]])->all();

                return $this->output($format, 'Outstanding report · distributor-wise summary'.($who ? ' · '.$who : ''), 'outstanding-summary', $headers, $table,
                    ['', 'TOTAL', (int) $rows->sum('invoices'), (float) $totals['invoiced'], (float) $totals['received'], (float) $totals['pending'], (float) $totals['overdue'], (int) $rows->sum('overdue_invoices'), ''],
                    $this->range($f));
            }

            return view('erp.finance.report', compact('view', 'distributors') + ['rows' => $this->paginate($rows, 50, $r), 'totals' => $totals]);
        }

        $q = DistributorInvoice::live()->withMoney()->with('distributor')
            ->when($f['distributor_id'] ?? null, fn ($q, $v) => $q->where('distributor_id', $v))
            ->when($f['status'] ?? null, fn ($q, $s) => $q->paymentStatus($s))
            ->when($f['from'] ?? null, fn ($q, $v) => $q->whereDate('invoice_date', '>=', $v))
            ->when($f['to'] ?? null, fn ($q, $v) => $q->whereDate('invoice_date', '<=', $v))
            ->orderByDesc('invoice_date')->orderByDesc('id');
        $sum = DB::query()->fromSub((clone $q)->reorder(), 'r')
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(total), 0) as invoiced, COALESCE(SUM(paid), 0) as received, COALESCE(SUM(pending), 0) as pending')->first();
        $totals = ['count' => (int) $sum->n, 'invoiced' => DistributorAccounts::m($sum->invoiced), 'received' => DistributorAccounts::m($sum->received), 'pending' => DistributorAccounts::m($sum->pending)];

        if ($format) {
            $table = $q->get()->map(fn ($i) => [$i->distributor->business_name, $i->number, $i->invoice_date->format('d M Y'), $i->due_date->format('d M Y'),
                (float) $i->total, (float) $i->paidAmount(), (float) $i->pendingAmount(), $i->daysOverdue(), Fmt::status($i->paymentStatus())[1]])->all();

            return $this->output($format, 'Outstanding report · invoice-wise'.($who ? ' · '.$who : ''), 'outstanding-invoices',
                ['Distributor', 'Invoice number', 'Invoice date', 'Due date', 'Invoice amount', 'Amount received', 'Pending amount', 'Days overdue', 'Payment status'],
                $table, ['TOTAL ('.$totals['count'].' invoices)', '', '', '', (float) $totals['invoiced'], (float) $totals['received'], (float) $totals['pending'], '', ''], $this->range($f));
        }

        return view('erp.finance.report', compact('view', 'distributors', 'totals') + ['invoices' => $q->paginate(50)->withQueryString()]);
    }

    // ---------- Changing money (admin / accounts manager) ----------
    public function storePayment(Request $r, Distributor $distributor)
    {
        $d = $r->validate([
            'payment_date' => ['required', 'date', 'before_or_equal:today', 'after_or_equal:'.today()->subDays((int) config('finance.max_backdate_days', 730))->toDateString()],
            'amount' => 'required|numeric|decimal:0,2|min:0.01|max:9999999999.99',
            'method' => ['required', Rule::in(DistributorPayment::METHODS)],
            'transaction_ref' => ['nullable', 'string', 'max:100', Rule::requiredIf(fn () => in_array($r->input('method'), config('finance.reference_required', []), true))],
            'reference' => 'nullable|string|max:100',
            'remarks' => 'nullable|string|max:500',
            'proof' => 'nullable|file|max:'.(int) config('finance.proof_max_kb', 5120).'|mimes:'.implode(',', config('finance.proof_mimes')),
            'alloc_mode' => 'required|in:auto,manual,advance',
            'alloc' => 'nullable|array', 'alloc.*' => 'nullable|numeric|decimal:0,2|min:0',
            'key' => 'required|string|max:64',
        ], [
            'payment_date.before_or_equal' => 'The payment date cannot be in the future.',
            'amount.min' => 'Enter the amount received (more than ₹0).', 'amount.decimal' => 'Amounts can have at most 2 decimal places (paise).',
            'transaction_ref.required' => 'Enter the transaction ID / UTR / cheque number for this payment method.',
            'proof.mimes' => 'Payment proof must be a JPG, PNG, WEBP image or a PDF.', 'proof.max' => 'Payment proof must be 5 MB or smaller.',
        ]);
        [$p, $replayed] = $this->billing->recordPayment($distributor, $d, $d['alloc_mode'] === 'manual' ? ($d['alloc'] ?? []) : [],
            $d['alloc_mode'] === 'auto', $r->file('proof'), $d['key']);
        if ($replayed) {
            return $this->done("Payment {$p->receipt_number} was already saved, so it was not recorded twice.");
        }
        $left = $p->unallocated();

        return $this->done('Payment of '.Fmt::inr($p->amount)." from {$distributor->business_name} recorded, receipt {$p->receipt_number}. "
            .(bccomp($left, '0', 2) > 0 ? Fmt::inr($left).' is kept as advance and can be allocated to invoices later.' : 'Fully allocated to invoices.'),
            [['View receipt', route('erp.finance.receipt', $p)], ['Payment history', route('erp.finance.distributor', [$distributor, 'tab' => 'payments'])]]);
    }

    public function allocate(Request $r, DistributorPayment $payment)
    {
        $d = $r->validate(['mode' => 'required|in:auto,manual', 'alloc' => 'nullable|array|required_if:mode,manual', 'alloc.*' => 'nullable|numeric|decimal:0,2|min:0'],
            ['alloc.required_if' => 'Enter an amount against at least one invoice.']);
        $applied = $d['mode'] === 'auto' ? $this->billing->autoAllocate($payment) : $this->billing->allocate($payment, $d['alloc'] ?? []);
        if (bccomp($applied, '0', 2) <= 0) {
            return back()->withErrors(['alloc' => $d['mode'] === 'auto' ? 'Nothing to allocate: no open invoices, or no advance left on this payment.' : 'Enter an amount against at least one invoice.']);
        }

        return $this->done(Fmt::inr($applied)." from {$payment->receipt_number} allocated. Advance left on it: ".Fmt::inr($payment->fresh()->unallocated()).'.');
    }

    public function applyAdvances(Distributor $distributor)
    {
        $applied = $this->billing->applyAdvances($distributor);

        return bccomp($applied, '0', 2) > 0
            ? $this->done(Fmt::inr($applied).' of advance applied to the oldest open invoices of '.$distributor->business_name.'.')
            : back()->withErrors(['alloc' => 'Nothing to apply: no advance, or no open invoices.']);
    }

    public function reversePayment(Request $r, DistributorPayment $payment)
    {
        $reason = $r->validate(['reason' => 'required|string|min:5|max:255'], ['reason.required' => 'Write why this payment is being reversed (e.g. "Cheque bounced").'])['reason'];
        $this->billing->reversePayment($payment, $reason);

        return $this->done("Payment {$payment->receipt_number} of ".Fmt::inr($payment->amount).' reversed. The invoices it paid are pending again; the original entry stays in the ledger.');
    }

    public function releaseAllocation(Request $r, DistributorPaymentAllocation $allocation)
    {
        $reason = $r->validate(['reason' => 'required|string|min:5|max:255'], ['reason.required' => 'Write why this allocation is being removed.'])['reason'];
        $this->billing->releaseAllocation($allocation, $reason);
        $allocation->load('invoice', 'payment');

        return $this->done(Fmt::inr($allocation->amount)." taken off {$allocation->invoice->number}; it is back on {$allocation->payment->receipt_number} as advance.");
    }

    public function cancelInvoice(Request $r, DistributorInvoice $invoice)
    {
        $reason = $r->validate(['reason' => 'required|string|min:5|max:255'], ['reason.required' => 'Write why this invoice is being cancelled.'])['reason'];
        $this->billing->cancelInvoice($invoice, $reason);

        return $this->done("Invoice {$invoice->number} cancelled. It no longer counts as outstanding; stock records were not changed.");
    }

    /** GST % and distributor GSTIN for one invoice. */
    public function changeGst(Request $r, DistributorInvoice $invoice)
    {
        $g = strtoupper(preg_replace('/\s+/', '', (string) $r->input('gstin')));
        $r->merge(['gstin' => $g !== '' ? $g : null]);
        $d = $r->validate([
            'gst_rate' => ['nullable', \Illuminate\Validation\Rule::in(config('finance.gst_rates'))],
            'gstin' => ['nullable', 'regex:'.\App\Support\TaxInvoice::GSTIN_REGEX],
        ], ['gst_rate.in' => 'Choose a GST rate from the list.',
            'gstin.regex' => 'Enter a valid 15-character GSTIN, e.g. 09ABCDE1234F1Z5 (2-digit state code, PAN, entity number, Z, check character).']);
        $inv = $this->billing->changeGst($invoice, isset($d['gst_rate']) ? (string) $d['gst_rate'] : null, $d['gstin'] ?? null);

        return $this->done("GST updated on invoice {$inv->number}. New total ".\App\Support\Fmt::inr($inv->total).'.');
    }

    /** Log a reminder, then (WhatsApp) open click-to-chat with the message prefilled. */
    public function remind(Request $r, Distributor $distributor)
    {
        $d = $r->validate(['channel' => 'required|in:whatsapp,copy', 'message' => 'required|string|max:4000',
            'invoice_id' => ['nullable', 'integer', Rule::exists('distributor_invoices', 'id')->where('distributor_id', $distributor->id)]]);
        $invoice = ! empty($d['invoice_id']) ? DistributorInvoice::find($d['invoice_id']) : null;
        $due = $invoice ? $invoice->pendingAmount() : $this->accounts->account($distributor)->pending;
        $rem = $this->billing->logReminder($distributor, $invoice, $d['channel'], $d['message'], $due);

        if ($d['channel'] === 'whatsapp') {
            $phone = $distributor->whatsappNumber();

            return redirect()->away('https://wa.me/'.($phone ?? '').'?text='.rawurlencode($d['message']));
        }

        return $r->expectsJson()
            ? response()->json(['ok' => true, 'last_reminder' => $rem->created_at->format('d M Y, H:i')])
            : $this->done('Reminder copied and logged.');
    }

    // ---------- Output ----------
    private function range(array $f): ?string
    {
        return ($f['from'] ?? null) || ($f['to'] ?? null) ? 'Invoice date '.($f['from'] ?? 'start').' to '.($f['to'] ?? 'today') : null;
    }

    private function output(string $format, string $title, string $file, array $headers, array $rows, array $foot, ?string $range)
    {
        if ($format === 'xlsx') {
            return Xlsx::download($file.'-'.now()->format('Ymd'), $headers, [...$rows, $foot]);
        }

        return view('erp.finance.print', compact('title', 'headers', 'rows', 'foot', 'range') + ['autoprint' => $format === 'print']);
    }
}
