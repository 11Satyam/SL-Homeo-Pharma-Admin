@extends('erp.layout')
@use('App\Support\Fmt')
@section('title', 'Outstanding Report')
@section('crumb')<span>Finance</span>@endsection
@section('subtitle', 'Invoice-wise detail or distributor-wise summary of stock transfer payments. Filter, then export to Excel, PDF or print.')
@php($qs = request()->only('view', 'distributor_id', 'status', 'from', 'to'))
@section('actions')
  <a href="{{ route('erp.finance.report', $qs + ['format' => 'xlsx']) }}" class="btn btn-light" data-no-load><x-icon name="download" size="sm"/>Excel</a>
  <a href="{{ route('erp.finance.report', $qs + ['format' => 'pdf']) }}" class="btn btn-light"><x-icon name="file" size="sm"/>PDF</a>
  <a href="{{ route('erp.finance.report', $qs + ['format' => 'print']) }}" class="btn btn-primary"><x-icon name="printer" size="sm"/>Print report</a>
@endsection
@section('content')
<div class="seg mb-3" role="tablist" aria-label="Report type">
  <a href="{{ route('erp.finance.report', ['view' => 'invoices'] + request()->only('distributor_id', 'status', 'from', 'to')) }}" class="{{ $view === 'invoices' ? 'on' : '' }}">Invoice-wise detailed report</a>
  <a href="{{ route('erp.finance.report', ['view' => 'summary'] + request()->only('distributor_id', 'status', 'from', 'to')) }}" class="{{ $view === 'summary' ? 'on' : '' }}">Distributor-wise summary</a>
</div>
<section class="panel">
  <form class="toolbar" method="get">
    <input type="hidden" name="view" value="{{ $view }}">
    <select name="distributor_id" class="form-select" style="max-width:260px" aria-label="Distributor">
      <option value="">All distributors</option>
      @foreach($distributors as $d)<option value="{{ $d->id }}" @selected((int) request('distributor_id') === $d->id)>{{ $d->business_name }} · {{ $d->code }}</option>@endforeach
    </select>
    <select name="status" class="form-select" style="max-width:220px" aria-label="Payment status">
      @foreach(['' => 'All statuses', 'pending' => 'Pending payments', 'overdue' => 'Overdue payments', 'paid' => 'Fully paid', 'partial' => 'Partially paid', 'unpaid' => 'Unpaid'] as $k => $l)
        <option value="{{ $k }}" @selected(request('status', '') === $k)>{{ $l }}</option>@endforeach
    </select>
    <label class="small text-muted mb-0" for="r-from">Invoice date</label>
    <input id="r-from" type="date" name="from" value="{{ request('from') }}" class="form-control" style="max-width:155px" aria-label="From">
    <input type="date" name="to" value="{{ request('to') }}" class="form-control" style="max-width:155px" aria-label="To">
    <button class="btn btn-light"><x-icon name="filter" size="sm"/>Apply</button>
    @if(request()->hasAny(['distributor_id', 'status', 'from', 'to']))<a href="{{ route('erp.finance.report', ['view' => $view]) }}" class="btn btn-ghost">Reset</a>@endif
  </form>

  @if($view === 'invoices')
    @if($invoices->count())
    <div class="table-wrap"><table class="table table-hover align-middle">
      <thead><tr><th>Distributor</th><th>Invoice number</th><th>Invoice date</th><th>Due date</th><th class="text-end">Invoice amount</th><th class="text-end">Amount received</th><th class="text-end">Pending amount</th><th class="text-end">Days overdue</th><th>Payment status</th></tr></thead>
      <tbody>
      @foreach($invoices as $i)
        @php($pend = $i->pendingAmount())
        <tr>
          <td><a href="{{ route('erp.finance.distributor', $i->distributor) }}">{{ $i->distributor->business_name }}</a><span class="cell-sub mono">{{ $i->distributor->code }}</span></td>
          <td><a href="{{ route('erp.finance.invoice', $i) }}" class="mono">{{ $i->number }}</a></td>
          <td class="text-nowrap">{{ $i->invoice_date->format('d M Y') }}</td>
          <td class="text-nowrap">{{ $i->due_date->format('d M Y') }}</td>
          <td class="text-end num">{{ Fmt::inr($i->total) }}</td>
          <td class="text-end"><span class="amt-paid">{{ Fmt::inr($i->paidAmount()) }}</span></td>
          <td class="text-end">@if(bccomp($pend, '0', 2) > 0)<span class="amt-pending">{{ Fmt::inr($pend) }}</span>@else<span class="amt-pending zero">₹0</span>@endif</td>
          <td class="text-end num">@if($i->daysOverdue())<span class="text-danger fw-semibold">{{ $i->daysOverdue() }}</span>@else<span class="text-muted">—</span>@endif</td>
          <td><x-erp.status :value="$i->paymentStatus()"/></td>
        </tr>
      @endforeach
      </tbody>
      <tfoot class="sum"><tr><td colspan="4">Total ({{ $totals['count'] }} {{ Str::plural('invoice', $totals['count']) }})</td>
        <td class="text-end">{{ Fmt::inr($totals['invoiced']) }}</td><td class="text-end amt-paid">{{ Fmt::inr($totals['received']) }}</td><td class="text-end"><span class="amt-pending">{{ Fmt::inr($totals['pending']) }}</span></td><td colspan="2"></td></tr></tfoot>
    </table></div>
    <div class="pager">{{ $invoices->links() }}</div>
    @else
      <x-erp.empty icon="file" title="No invoices match" text="Change the filters, or dispatch a stock transfer to a distributor to raise an invoice."/>
    @endif
  @else
    @if($rows->count())
    <div class="table-wrap"><table class="table table-hover align-middle">
      <thead><tr><th>Distributor</th><th class="text-end">Invoices</th><th class="text-end">Total stock value</th><th class="text-end">Amount received</th><th class="text-end">Pending amount</th><th class="text-end">Overdue</th><th>Status</th></tr></thead>
      <tbody>
      @foreach($rows as $x)
        <tr>
          <td><a href="{{ route('erp.finance.distributor', $x->distributor) }}" class="cell-main">{{ $x->distributor->business_name }}</a><span class="cell-sub mono">{{ $x->distributor->code }}</span></td>
          <td class="text-end num">{{ $x->invoices }}</td>
          <td class="text-end num">{{ Fmt::inr($x->invoiced) }}</td>
          <td class="text-end"><span class="amt-paid">{{ Fmt::inr($x->received) }}</span></td>
          <td class="text-end">@if(bccomp($x->pending, '0', 2) > 0)<span class="amt-pending">{{ Fmt::inr($x->pending) }}</span>@else<span class="amt-pending zero">₹0</span>@endif</td>
          <td class="text-end num">@if(bccomp($x->overdue, '0', 2) > 0)<span class="text-danger fw-semibold">{{ Fmt::inr($x->overdue) }}</span>@else<span class="text-muted">—</span>@endif</td>
          <td><x-erp.status :value="$x->status"/></td>
        </tr>
      @endforeach
      </tbody>
      <tfoot class="sum"><tr><td>Total ({{ $rows->total() }} {{ Str::plural('distributor', $rows->total()) }})</td><td></td>
        <td class="text-end">{{ Fmt::inr($totals['invoiced']) }}</td><td class="text-end amt-paid">{{ Fmt::inr($totals['received']) }}</td><td class="text-end"><span class="amt-pending">{{ Fmt::inr($totals['pending']) }}</span></td><td class="text-end text-danger">{{ Fmt::inr($totals['overdue']) }}</td><td></td></tr></tfoot>
    </table></div>
    <div class="pager">{{ $rows->links() }}</div>
    @else
      <x-erp.empty icon="building" title="No distributors match" text="Change the filters to see distributor totals."/>
    @endif
  @endif
</section>
@endsection
