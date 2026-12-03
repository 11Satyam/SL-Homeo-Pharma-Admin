@extends('erp.layout')
@use('App\Support\Fmt')
@section('title', $distributor->business_name)
@section('crumb')<a href="{{ route('erp.finance') }}">Distributor Outstanding</a>@endsection
@section('subtitle')
  <x-erp.status :value="$acc->status"/> <span class="ms-2"><span class="mono">{{ $distributor->code }}</span> · Payment terms {{ $distributor->payment_terms_days }} days{{ $distributor->status !== 'active' ? ' · Distributor inactive' : '' }}</span>
@endsection
@php($canWrite = auth()->user()->hasRole('admin', 'accounts_manager'))
@php($hasPending = bccomp($acc->pending, '0', 2) > 0)
@php($advance = bccomp($acc->advance, '0', 2) > 0)
@php($qs = request()->only('from', 'to', 'status'))
@section('actions')
  @if(auth()->user()->hasRole('admin'))<a href="{{ route('erp.distributors.show', $distributor) }}" class="btn btn-light"><x-icon name="box" size="sm"/>Stock details</a>@endif
  @if($canWrite && $hasPending)<button type="button" class="btn btn-light" data-open="remind"><x-icon name="send" size="sm"/>Send reminder</button>@endif
  @if($canWrite)<button type="button" class="btn btn-primary" data-open="pay"><x-icon name="plus" size="sm"/>Record payment</button>@endif
@endsection
@section('content')
<section class="panel mb-3">
  <div class="panel-body">
    <div class="row g-4">
      <div class="col-lg-4"><dl class="kv">
        <dt>Distributor</dt><dd>{{ $distributor->business_name }}</dd>
        <dt>Distributor code</dt><dd class="mono">{{ $distributor->code }}</dd>
        <dt>Contact</dt><dd>{{ $distributor->contact_person ?: '—' }}</dd>
        <dt>Contact number</dt><dd>@if($distributor->phone)<a href="tel:{{ $distributor->phone }}">{{ $distributor->phone }}</a>@else — @endif</dd>
        <dt>Address</dt><dd>{{ $distributor->address ?: '—' }}{{ $distributor->area ? ' ('.$distributor->area.')' : '' }}</dd>
        @if($lastReminder)<dt>Last reminder</dt><dd>{{ $lastReminder->created_at->format('d M Y') }} <span class="text-muted small">via {{ $lastReminder->channel === 'whatsapp' ? 'WhatsApp' : 'copy' }}</span></dd>@endif
      </dl></div>
      <div class="col-lg-8"><div class="fin-figs">
        <div class="fin-fig"><div class="k">Total stock value</div><div class="v">{{ Fmt::inr($acc->invoiced) }}</div><div class="small text-muted">{{ $acc->invoices }} {{ Str::plural('invoice', $acc->invoices) }}</div></div>
        <div class="fin-fig paid"><div class="k">Payment received</div><div class="v">{{ Fmt::inr($acc->received) }}</div><div class="small text-muted">{{ $acc->payments }} {{ Str::plural('payment', $acc->payments) }}@if($acc->last_payment) · last {{ $acc->last_payment->format('d M') }}@endif</div></div>
        <div class="fin-fig pending"><div class="k">Total pending</div><div class="v">{{ Fmt::inr($acc->pending) }}</div><div class="small">{{ $acc->open_invoices }} open {{ Str::plural('invoice', $acc->open_invoices) }}</div></div>
        <div class="fin-fig overdue"><div class="k">Overdue</div><div class="v">{{ Fmt::inr($acc->overdue) }}</div><div class="small text-muted">@if($acc->overdue_invoices){{ $acc->overdue_invoices }} {{ Str::plural('invoice', $acc->overdue_invoices) }} · oldest {{ $acc->days_overdue }} days late @else Nothing overdue @endif</div></div>
        @if($advance || bccomp($acc->credit, '0', 2) > 0)
          <div class="fin-fig"><div class="k">Advance available</div><div class="v amt-credit">{{ Fmt::inr($acc->advance) }}</div><div class="small text-muted">Received, not yet allocated</div></div>
        @endif
      </div></div>
    </div>
    @if($advance && $open->count() && $canWrite)
      <form method="post" action="{{ route('erp.finance.advance.apply', $distributor) }}" class="callout mt-3 align-items-center" data-confirm="Apply {{ Fmt::inr($acc->advance) }} of advance to {{ $distributor->business_name }}'s oldest open invoices?" data-confirm-ok="Apply advance">
        @csrf<x-icon name="info" size="sm"/><span class="flex-fill"><b>{{ Fmt::inr($acc->advance) }}</b> advance is available and {{ $open->count() }} {{ Str::plural('invoice', $open->count()) }} {{ $open->count() === 1 ? 'is' : 'are' }} open. Pending above already counts the advance; applying it settles specific invoices.</span>
        <button class="btn btn-sm btn-primary">Apply to oldest invoices</button>
      </form>
    @endif
  </div>
</section>

<div class="seg mb-3" role="tablist" aria-label="Finance sections">
  @foreach(['invoices' => 'Stock transfers / invoices', 'payments' => 'Payment history', 'ledger' => 'Outstanding ledger', 'reminders' => 'Reminders'] as $k => $l)
    <a href="{{ route('erp.finance.distributor', [$distributor, 'tab' => $k]) }}" class="{{ $tab === $k ? 'on' : '' }}" @if($tab === $k) aria-current="page" @endif>{{ $l }}</a>
  @endforeach
</div>

@if($tab === 'invoices')
  <section class="panel">
    <form class="toolbar" method="get">
      <input type="hidden" name="tab" value="invoices">
      <div class="seg">@foreach(['' => 'All', 'pending' => 'Pending', 'overdue' => 'Overdue', 'partial' => 'Partially paid', 'unpaid' => 'Unpaid', 'paid' => 'Paid', 'cancelled' => 'Cancelled'] as $k => $l)
        <a href="{{ request()->fullUrlWithQuery(['status' => $k ?: null, 'page' => null]) }}" class="{{ request('status', '') === $k ? 'on' : '' }}">{{ $l }}</a>@endforeach</div>
      <input type="date" name="from" value="{{ request('from') }}" class="form-control" style="max-width:155px" aria-label="Transfer date from">
      <input type="date" name="to" value="{{ request('to') }}" class="form-control" style="max-width:155px" aria-label="Transfer date to">
      @if(request('status'))<input type="hidden" name="status" value="{{ request('status') }}">@endif
      <button class="btn btn-light"><x-icon name="filter" size="sm"/>Apply</button>
      <a class="btn btn-light ms-auto" href="{{ route('erp.finance.report', ['distributor_id' => $distributor->id] + request()->only('from', 'to', 'status') + ['format' => 'xlsx']) }}" data-no-load><x-icon name="download" size="sm"/>Excel</a>
    </form>
    @if($invoices->count())
    <div class="table-wrap"><table class="table table-hover align-middle">
      <thead><tr><th>Invoice</th><th>Transfer date</th><th class="text-end">Products</th><th class="text-end">Total qty</th><th class="text-end">Invoice value</th><th class="text-end">Amount paid</th><th class="text-end">Pending</th><th>Due date</th><th>Status</th><th><span class="sr-only">View</span></th></tr></thead>
      <tbody>
      @foreach($invoices as $i)
        @php($st = $i->paymentStatus())
        <tr>
          <td><a href="{{ route('erp.finance.invoice', $i) }}" class="cell-main mono">{{ $i->number }}</a><span class="cell-sub mono">{{ $i->transfer?->number }}</span></td>
          <td class="text-nowrap">{{ $i->invoice_date->format('d M Y') }}</td>
          <td class="text-end num">{{ $i->items_count }}</td>
          <td class="text-end num">{{ Fmt::num($i->units) }}</td>
          <td class="text-end num">{{ Fmt::inr($i->total) }}</td>
          <td class="text-end"><span class="amt-paid">{{ Fmt::inr($i->paidAmount()) }}</span></td>
          <td class="text-end">@if($st === 'cancelled')<span class="text-muted">—</span>@elseif(bccomp($i->pendingAmount(), '0', 2) > 0)<span class="amt-pending">{{ Fmt::inr($i->pendingAmount()) }}</span>@else<span class="amt-pending zero">₹0</span>@endif</td>
          <td class="text-nowrap">{{ $i->due_date->format('d M Y') }}@if($i->isOverdue())<span class="cell-sub text-danger">{{ $i->daysOverdue() }} days overdue</span>@endif</td>
          <td><x-erp.status :value="$st"/></td>
          <td class="actions"><a href="{{ route('erp.finance.invoice', $i) }}" class="btn btn-sm btn-light"><x-icon name="eye" size="sm"/>View</a></td>
        </tr>
      @endforeach
      </tbody>
    </table></div>
    <div class="pager">{{ $invoices->links() }}</div>
    @else
      <x-erp.empty icon="file" :title="request()->hasAny(['status', 'from', 'to']) ? 'No invoices match' : 'No invoices yet'" text="An invoice is raised automatically when a stock transfer to this distributor is dispatched."/>
    @endif
  </section>

@elseif($tab === 'payments')
  <section class="panel">
    <form class="toolbar" method="get">
      <input type="hidden" name="tab" value="payments">
      <input type="date" name="from" value="{{ request('from') }}" class="form-control" style="max-width:155px" aria-label="Payment date from">
      <input type="date" name="to" value="{{ request('to') }}" class="form-control" style="max-width:155px" aria-label="Payment date to">
      <button class="btn btn-light"><x-icon name="filter" size="sm"/>Apply</button>
      @if(request()->hasAny(['from', 'to']))<a href="{{ route('erp.finance.distributor', [$distributor, 'tab' => 'payments']) }}" class="btn btn-ghost">Reset</a>@endif
    </form>
    @if($payments->count())
    <div class="table-wrap"><table class="table table-hover align-middle">
      <thead><tr><th>Payment ID</th><th>Payment date</th><th class="text-end">Amount received</th><th>Method</th><th>Transaction ref / UTR</th><th>Allocated invoice</th><th>Receipt</th><th>Remarks</th><th><span class="sr-only">Actions</span></th></tr></thead>
      <tbody>
      @foreach($payments as $p)
        @php($left = $p->unallocated())
        <tr @class(['opacity-75' => $p->status === 'reversed'])>
          <td><a href="{{ route('erp.finance.receipt', $p) }}" class="cell-main mono">{{ $p->receipt_number }}</a><span class="cell-sub">by {{ $p->creator?->name ?? 'System' }}</span></td>
          <td class="text-nowrap">{{ $p->payment_date->format('d M Y') }}</td>
          <td class="text-end">@if($p->status === 'reversed')<s class="text-muted num">{{ Fmt::inr($p->amount) }}</s><span class="cell-sub"><x-erp.status value="reversed"/></span>@else<span class="amt-paid">{{ Fmt::inr($p->amount) }}</span>@endif</td>
          <td><span class="tag">{{ Fmt::label($p->method) }}</span></td>
          <td class="mono small">{{ $p->transaction_ref ?: '—' }}@if($p->reference)<span class="cell-sub">{{ $p->reference }}</span>@endif</td>
          <td class="small">
            @forelse($p->allAllocations as $a)
              <div @class(['text-muted text-decoration-line-through' => $a->reversed_at])><a href="{{ route('erp.finance.invoice', $a->invoice_id) }}" class="mono">{{ $a->invoice->number }}</a> · {{ Fmt::inr($a->amount) }}</div>
            @empty<span class="text-muted">—</span>@endforelse
            @if(bccomp($left, '0', 2) > 0)<div class="amt-credit">{{ Fmt::inr($left) }} advance</div>@endif
          </td>
          <td class="text-nowrap"><a href="{{ route('erp.finance.receipt', $p) }}" class="small">Receipt</a>@if($p->proof_path) · <a href="{{ route('erp.finance.proof', $p) }}" class="small" data-no-load>Proof</a>@endif</td>
          <td class="small">{{ Str::limit($p->remarks, 50) ?: '—' }}@if($p->status === 'reversed')<span class="cell-sub text-danger">Reversed {{ $p->reversed_at->format('d M Y') }}: {{ $p->reversal_reason }}</span>@endif</td>
          <td class="actions">@if($canWrite && $p->status === 'active')
            <details class="menu"><summary class="btn btn-sm btn-ghost" aria-label="Actions for {{ $p->receipt_number }}"><x-icon name="more"/></summary>
              <div class="menu-pop">
                <a class="mi" href="{{ route('erp.finance.receipt', $p) }}{{ bccomp($left, '0', 2) > 0 ? '#allocate' : '' }}"><x-icon name="check" size="sm"/>{{ bccomp($left, '0', 2) > 0 ? 'Allocate advance…' : 'View receipt' }}</a>
                <a class="mi danger" href="{{ route('erp.finance.receipt', $p) }}#reverse"><x-icon name="undo" size="sm"/>Reverse payment…</a>
              </div></details>
          @endif</td>
        </tr>
      @endforeach
      </tbody>
    </table></div>
    <div class="pager">{{ $payments->links() }}</div>
    @else
      <x-erp.empty icon="wallet" :title="request()->hasAny(['from', 'to']) ? 'No payments in this range' : 'No payments yet'" text="Payments recorded for this distributor appear here with their invoice allocations.">
        @if($canWrite)<button type="button" class="btn btn-primary" data-open="pay"><x-icon name="plus" size="sm"/>Record payment</button>@endif
      </x-erp.empty>
    @endif
  </section>

@elseif($tab === 'ledger')
  <section class="panel">
    <form class="toolbar" method="get">
      <input type="hidden" name="tab" value="ledger">
      <input type="date" name="from" value="{{ request('from') }}" class="form-control" style="max-width:155px" aria-label="From date">
      <input type="date" name="to" value="{{ request('to') }}" class="form-control" style="max-width:155px" aria-label="To date">
      <button class="btn btn-light"><x-icon name="filter" size="sm"/>Apply</button>
      @if(request()->hasAny(['from', 'to']))<a href="{{ route('erp.finance.distributor', [$distributor, 'tab' => 'ledger']) }}" class="btn btn-ghost">Reset</a>@endif
      <span class="ms-auto d-flex gap-2">
        <a class="btn btn-light" data-no-load href="{{ route('erp.finance.distributor', [$distributor, 'tab' => 'ledger', 'format' => 'xlsx'] + request()->only('from', 'to')) }}"><x-icon name="download" size="sm"/>Excel</a>
        <a class="btn btn-light" href="{{ route('erp.finance.distributor', [$distributor, 'tab' => 'ledger', 'format' => 'pdf'] + request()->only('from', 'to')) }}"><x-icon name="printer" size="sm"/>PDF</a>
      </span>
    </form>
    <div class="table-wrap"><table class="table ledger-table align-middle">
      <thead><tr><th>Date</th><th>Transaction</th><th class="text-end">Debit</th><th class="text-end">Credit</th><th class="text-end">Balance</th></tr></thead>
      <tbody>
        <tr><td class="text-muted">{{ request('from') ? \Illuminate\Support\Carbon::parse(request('from'))->format('d M Y') : '' }}</td><td class="text-muted fw-semibold">Opening balance</td><td></td><td></td><td class="bal">{{ Fmt::inr($ledger['opening']) }}</td></tr>
        @forelse($ledger['entries'] as $x)
          <tr @class(['rev' => in_array($x->kind, ['payment_reversed', 'invoice_cancelled'])])>
            <td class="text-nowrap">{{ $x->date->format('d M Y') }}</td>
            <td><a href="{{ $x->href }}">{{ $x->text }}</a></td>
            <td class="dr">{{ $x->debit !== null ? Fmt::inr($x->debit) : '—' }}</td>
            <td class="cr">{{ $x->credit !== null ? Fmt::inr($x->credit) : '—' }}</td>
            <td class="bal">{{ Fmt::inr($x->balance) }}</td>
          </tr>
        @empty
          <tr><td colspan="5"><x-erp.empty icon="ledger" title="No transactions in this period"/></td></tr>
        @endforelse
      </tbody>
      <tfoot class="sum"><tr><td></td><td>Closing balance {{ bccomp($ledger['closing'], '0', 2) < 0 ? '(in credit)' : '(receivable)' }}</td>
        <td class="text-end text-danger">{{ Fmt::inr($ledger['debit']) }}</td><td class="text-end amt-paid">{{ Fmt::inr($ledger['credit']) }}</td><td class="text-end">{{ Fmt::inr($ledger['closing']) }}</td></tr></tfoot>
    </table></div>
    <div class="panel-foot small text-muted">Debit = stock transferred (and payments reversed). Credit = payments received (and invoices cancelled). Balance = amount the distributor owes; a negative balance is advance in credit.</div>
  </section>

@else
  <section class="panel">
    @if($reminders->count())
    <div class="table-wrap"><table class="table align-middle">
      <thead><tr><th>Sent</th><th>Channel</th><th>Invoice</th><th class="text-end">Amount due then</th><th>Sent by</th><th>Message</th></tr></thead>
      <tbody>
      @foreach($reminders as $m)
        <tr>
          <td class="text-nowrap">{{ $m->created_at->format('d M Y') }}<span class="cell-sub">{{ $m->created_at->format('H:i') }}</span></td>
          <td><span class="tag">{{ $m->channel === 'whatsapp' ? 'WhatsApp' : 'Copied' }}</span>@if($m->phone)<span class="cell-sub mono">+{{ $m->phone }}</span>@endif</td>
          <td>@if($m->invoice)<a href="{{ route('erp.finance.invoice', $m->invoice) }}" class="mono">{{ $m->invoice->number }}</a>@else<span class="text-muted">All open invoices</span>@endif</td>
          <td class="text-end num">{{ Fmt::inr($m->amount_due) }}</td>
          <td>{{ $m->sender?->name ?? '—' }}</td>
          <td><details><summary class="small">Show message</summary><pre class="small mb-0 mt-2" style="white-space:pre-wrap;font-family:var(--font)">{{ $m->message }}</pre></details></td>
        </tr>
      @endforeach
      </tbody>
    </table></div>
    <div class="pager">{{ $reminders->links() }}</div>
    @else
      <x-erp.empty icon="send" title="No reminders sent yet" text="Reminders sent on WhatsApp or copied from this page are listed here.">
        @if($canWrite && $hasPending)<button type="button" class="btn btn-primary" data-open="remind"><x-icon name="send" size="sm"/>Send reminder</button>@endif
      </x-erp.empty>
    @endif
  </section>
@endif

@if($canWrite)
  @include('erp.finance.partials.pay', ['distributor' => $distributor, 'open' => $open])
  @include('erp.finance.partials.remind', ['distributor' => $distributor, 'text' => $reminderText, 'last' => $lastReminder])
@endif
@endsection
@push('scripts')<script src="{{ asset('js/finance.js') }}?v={{ @filemtime(public_path('js/finance.js')) }}" defer></script>@endpush
