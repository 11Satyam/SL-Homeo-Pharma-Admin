@extends('erp.layout')
@use('App\Support\Fmt')
@section('title', 'Distributor Outstanding')
@section('crumb')<span>Finance</span>@endsection
@section('subtitle', 'How much each distributor owes for stock transferred to them, what they have paid and what is pending. Every figure is calculated live from invoices and payments.')
@php($canWrite = auth()->user()->hasRole('admin', 'accounts_manager'))
@php($exportQs = request()->only('q', 'status', 'from', 'to', 'sort', 'all'))
@section('actions')
  <a href="{{ route('erp.finance.report') }}" class="btn btn-light"><x-icon name="ledger" size="sm"/>Outstanding report</a>
  <a href="{{ route('erp.finance', $exportQs + ['format' => 'xlsx']) }}" class="btn btn-light" data-no-load><x-icon name="download" size="sm"/>Excel</a>
  <a href="{{ route('erp.finance', $exportQs + ['format' => 'pdf']) }}" class="btn btn-light"><x-icon name="printer" size="sm"/>PDF</a>
  @if($canWrite && $distributors->count())<button type="button" class="btn btn-primary" data-open="pick-dist"><x-icon name="plus" size="sm"/>Record payment</button>@endif
@endsection
@section('content')
@include('erp.finance.partials.kpis', ['kpis' => $kpis])

@if($canWrite)
<dialog id="pick-dist" class="modal-x narrow" aria-labelledby="pick-dist-t">
  <form class="dlg-inner" onsubmit="event.preventDefault();var s=this.dist.value;if(s){document.body.classList.add('is-loading');location.href=s+'#pay'}">
    <div class="dlg-head"><div><h2 id="pick-dist-t">Record a payment</h2><p>Choose the distributor who paid. You can allocate it to their invoices on the next screen.</p></div>
      <button type="button" class="icon-btn" data-close aria-label="Close"><x-icon name="x"/></button></div>
    <div class="dlg-body">
      <label class="form-label" for="pick-dist-sel">Distributor<span class="req">*</span></label>
      <select id="pick-dist-sel" name="dist" class="form-select" required><option value="">Select distributor…</option>
        @foreach($distributors as $d)<option value="{{ route('erp.finance.distributor', $d) }}">{{ $d->business_name }} · {{ $d->code }}{{ $d->status !== 'active' ? ' (inactive)' : '' }}</option>@endforeach</select>
    </div>
    <div class="dlg-foot"><button type="button" class="btn btn-light" data-close>Cancel</button><button class="btn btn-primary">Continue<x-icon name="arrow-right" size="sm"/></button></div>
  </form>
</dialog>
@endif

<section class="panel" id="outstanding">
  <div class="panel-head"><div><h2>Distributor-wise outstanding payments</h2>
    <p class="hint">@if($ranged)Invoices dated in the selected range, and what has been paid against them (advances not included).@else Pending = total stock value − total payment received. Sorted by highest pending first.@endif</p></div>
    <div class="text-end"><div class="amt-pending fs-5">{{ Fmt::inr($totals['pending']) }}<small>pending</small></div><div class="text-muted small">{{ $count }} {{ Str::plural('distributor', $count) }} listed</div></div>
  </div>
  <form class="toolbar" method="get">
    <div class="seg" role="group" aria-label="Payment status">
      @foreach(['' => 'All', 'pending' => 'Pending', 'partial' => 'Partially paid', 'unpaid' => 'Unpaid', 'paid' => 'Fully paid', 'overdue' => 'Overdue'] as $k => $l)
        <a href="{{ request()->fullUrlWithQuery(['status' => $k ?: null, 'page' => null]) }}" class="{{ request('status', '') === $k ? 'on' : '' }}">{{ $l }}</a>
      @endforeach
    </div>
    <div class="search-input grow"><x-icon name="search" size="sm"/><input name="q" value="{{ request('q') }}" maxlength="100" class="form-control" placeholder="Distributor name, code, territory or phone…  ( / )" aria-label="Search distributor"></div>
    <input type="date" name="from" value="{{ request('from') }}" class="form-control" style="max-width:155px" aria-label="Invoice date from" title="Invoice date from">
    <input type="date" name="to" value="{{ request('to') }}" class="form-control" style="max-width:155px" aria-label="Invoice date to" title="Invoice date to">
    <select name="sort" class="form-select" style="max-width:200px" aria-label="Sort by" onchange="this.form.requestSubmit()">
      @foreach(['pending' => 'Highest pending first', 'overdue' => 'Highest overdue first', 'invoiced' => 'Highest stock value', 'received' => 'Highest paid', 'name' => 'Name A–Z'] as $k => $l)
        <option value="{{ $k }}" @selected(request('sort', 'pending') === $k)>{{ $l }}</option>@endforeach
    </select>
    @if(request('status'))<input type="hidden" name="status" value="{{ request('status') }}">@endif
    <label class="form-check mb-0 small"><input type="checkbox" class="form-check-input" name="all" value="1" @checked(request('all')) onchange="this.form.requestSubmit()"> <span class="form-check-label">Show distributors with no dues</span></label>
    <button class="btn btn-light"><x-icon name="filter" size="sm"/>Apply</button>
    @if(request()->hasAny(['q', 'status', 'from', 'to', 'sort', 'all']))<a href="{{ route('erp.finance') }}" class="btn btn-ghost">Reset</a>@endif
  </form>
  @if($rows->count())
  <div class="table-wrap"><table class="table table-hover align-middle">
    <thead><tr><th>Distributor</th><th class="text-end">Total stock value</th><th class="text-end">Paid amount</th><th class="text-end">Pending amount</th><th class="text-end d-none d-md-table-cell">Overdue</th><th>Status</th><th class="d-none d-lg-table-cell">Last payment</th><th><span class="sr-only">Action</span></th></tr></thead>
    <tbody>
    @foreach($rows as $x)
      @php($d = $x->distributor)
      <tr>
        <td><span class="d-flex align-items-center gap-2"><span class="avatar" style="background: {{ Fmt::avatarColor($d->business_name) }};border-radius:8px">{{ Fmt::initials($d->business_name) }}</span>
          <span><a href="{{ route('erp.finance.distributor', $d) }}" class="cell-main">{{ $d->business_name }}</a><span class="cell-sub"><span class="mono">{{ $d->code }}</span>{{ $d->area ? ' · '.$d->area : '' }}{{ $d->status !== 'active' ? ' · inactive' : '' }}</span></span></span></td>
        <td class="text-end num">{{ Fmt::inr($x->invoiced) }}<span class="cell-sub">{{ $x->invoices }} {{ Str::plural('invoice', $x->invoices) }}</span></td>
        <td class="text-end"><span class="amt-paid">{{ Fmt::inr($x->received) }}</span>@if(bccomp($x->advance, '0', 2) > 0)<span class="cell-sub">{{ Fmt::inr($x->advance) }} advance unapplied</span>@endif</td>
        <td class="text-end">
          @if(bccomp($x->pending, '0', 2) > 0)<span class="amt-pending">{{ Fmt::inr($x->pending) }}<small>pending</small></span><span class="cell-sub">{{ $x->open_invoices }} open {{ Str::plural('invoice', $x->open_invoices) }}</span>
          @elseif(bccomp($x->credit, '0', 2) > 0)<span class="amt-credit">{{ Fmt::inr($x->credit) }} in credit</span>
          @else<span class="amt-pending zero">₹0</span>@endif
        </td>
        <td class="text-end num d-none d-md-table-cell">@if(bccomp($x->overdue, '0', 2) > 0)<span class="text-danger fw-semibold">{{ Fmt::inr($x->overdue) }}</span><span class="cell-sub">{{ $x->days_overdue }} days late</span>@else<span class="text-muted">—</span>@endif</td>
        <td><x-erp.status :value="$x->status"/></td>
        <td class="d-none d-lg-table-cell text-nowrap">{{ $x->last_payment?->format('d M Y') ?? '—' }}@if($x->last_reminder)<span class="cell-sub">Reminded {{ $x->last_reminder->format('d M') }}</span>@endif</td>
        <td class="actions text-nowrap">
          <a href="{{ route('erp.finance.distributor', $d) }}" class="btn btn-sm btn-light"><x-icon name="eye" size="sm"/>View</a>
          @if($canWrite)
            <details class="menu d-inline-block"><summary class="btn btn-sm btn-ghost" aria-label="More actions for {{ $d->business_name }}"><x-icon name="more"/></summary>
              <div class="menu-pop">
                <a class="mi" href="{{ route('erp.finance.distributor', $d) }}#pay"><x-icon name="wallet" size="sm"/>Record payment</a>
                @if(bccomp($x->pending, '0', 2) > 0)<a class="mi" href="{{ route('erp.finance.distributor', $d) }}#remind"><x-icon name="send" size="sm"/>Send reminder</a>@endif
                <a class="mi" href="{{ route('erp.finance.distributor', [$d, 'tab' => 'ledger']) }}"><x-icon name="ledger" size="sm"/>Ledger</a>
              </div></details>
          @endif
        </td>
      </tr>
    @endforeach
    </tbody>
    <tfoot class="sum"><tr>
      <td>Total ({{ $count }} {{ Str::plural('distributor', $count) }})</td>
      <td class="text-end">{{ Fmt::inr($totals['invoiced']) }}</td>
      <td class="text-end amt-paid">{{ Fmt::inr($totals['received']) }}</td>
      <td class="text-end"><span class="amt-pending">{{ Fmt::inr($totals['pending']) }}</span></td>
      <td class="text-end d-none d-md-table-cell text-danger">{{ Fmt::inr($totals['overdue']) }}</td>
      <td colspan="3" class="text-muted small fw-normal">Total outstanding across all filtered distributors</td>
    </tr></tfoot>
  </table></div>
  <div class="pager">{{ $rows->links() }}</div>
  @else
    <x-erp.empty icon="rupee" :title="request()->hasAny(['q', 'status', 'from', 'to']) ? 'No distributors match' : 'No distributor dues yet'"
      text="An invoice is raised automatically when a stock transfer to a distributor is dispatched. Payments recorded here are set against those invoices.">
      @if(request()->hasAny(['q', 'status', 'from', 'to']))<a href="{{ route('erp.finance') }}" class="btn btn-light">Clear filters</a>@endif
    </x-erp.empty>
  @endif
</section>
@endsection
@push('scripts')<script src="{{ asset('js/finance.js') }}?v={{ @filemtime(public_path('js/finance.js')) }}" defer></script>@endpush
