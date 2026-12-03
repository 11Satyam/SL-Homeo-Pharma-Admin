@extends('erp.layout')
@use('App\Support\Fmt')
@section('title', 'Payment receipt '.$p->receipt_number)
@section('crumb')<a href="{{ route('erp.finance') }}">Distributor Outstanding</a><x-icon name="chev-right" size="sm" class="hide-xs"/><a href="{{ route('erp.finance.distributor', [$p->distributor, 'tab' => 'payments']) }}">{{ $p->distributor->business_name }}</a>@endsection
@php($canWrite = auth()->user()->hasRole('admin', 'accounts_manager'))
@php($left = $p->unallocated())
@section('subtitle')
  <x-erp.status :value="$p->status === 'active' ? 'paid' : 'reversed'" :label="$p->status === 'active' ? 'Received' : 'Reversed'"/> <span class="ms-2">{{ $p->distributor->business_name }} · {{ $p->payment_date->format('d M Y') }}</span>
@endsection
@section('actions')
  @if($p->proof_path)<a href="{{ route('erp.finance.proof', $p) }}" class="btn btn-light" data-no-load><x-icon name="download" size="sm"/>Payment proof</a>@endif
  @if($canWrite && $p->status === 'active')
    @if(bccomp($left, '0', 2) > 0 && $open->count())<button type="button" class="btn btn-light" data-open="allocate"><x-icon name="check" size="sm"/>Allocate advance</button>@endif
    <button type="button" class="btn btn-outline-danger" data-open="reverse"><x-icon name="undo" size="sm"/>Reverse</button>
  @endif
  <button type="button" class="btn btn-primary" onclick="window.print()"><x-icon name="printer" size="sm"/>Print / PDF</button>
@endsection
@section('content')
@if($p->status === 'reversed')
  <div class="alert alert-danger mb-3" role="alert"><x-icon name="undo" size="sm"/><div><b>This payment was reversed</b> on {{ $p->reversed_at->format('d M Y, H:i') }} by {{ $p->reverser?->name ?? '—' }}: {{ $p->reversal_reason }}. It no longer counts as received; the original entry and its reversal both stay in the ledger.</div></div>
@endif
<article class="panel doc" id="print">
  <header class="doc-head">
    <div>
      <div class="d-flex align-items-center gap-2 mb-3"><span class="brand-mark" style="width:30px;height:30px;font-size:.75rem">SL</span><b>{{ config('finance.company_name') }}</b></div>
      <div class="text-muted small text-uppercase fw-semibold mb-1" style="letter-spacing:.06em">Received from</div>
      <div class="fw-semibold">{{ $p->distributor->business_name }} <span class="mono small text-muted">{{ $p->distributor->code }}</span></div>
      <div class="text-muted small">{{ collect([$p->distributor->contact_person, $p->distributor->phone])->filter()->implode(' · ') }}@if($p->distributor->address)<br>{{ $p->distributor->address }}@endif</div>
    </div>
    <div class="text-md-end">
      <div class="text-muted small text-uppercase fw-semibold" style="letter-spacing:.08em">Payment receipt</div>
      <div class="fs-4 fw-bold mono">{{ $p->receipt_number }}</div>
      <div class="fs-3 fw-bold mt-1 {{ $p->status === 'active' ? 'amt-paid' : 'text-muted text-decoration-line-through' }}">{{ Fmt::inr($p->amount, 2) }}</div>
    </div>
  </header>
  <div class="doc-body">
    <dl class="kv mb-4">
      <dt>Payment date</dt><dd>{{ $p->payment_date->format('d M Y') }}</dd>
      <dt>Payment method</dt><dd>{{ Fmt::label($p->method) }}</dd>
      <dt>Transaction ID / UTR</dt><dd class="mono">{{ $p->transaction_ref ?: '—' }}</dd>
      <dt>Payment reference</dt><dd>{{ $p->reference ?: '—' }}</dd>
      <dt>Remarks</dt><dd>{{ $p->remarks ?: '—' }}</dd>
      <dt>Recorded by</dt><dd>{{ $p->creator?->name ?? '—' }} · {{ $p->created_at->format('d M Y, H:i') }}</dd>
      <dt>Payment proof</dt><dd>@if($p->proof_path)<a href="{{ route('erp.finance.proof', $p) }}" data-no-load>{{ $p->proof_name ?: 'Download' }}</a>@else — @endif</dd>
    </dl>
    <div class="form-section">Allocated to invoices</div>
    <div class="table-wrap"><table class="table">
      <thead><tr><th>Invoice</th><th>Invoice date</th><th>Allocated on</th><th class="text-end">Amount</th><th>Status</th></tr></thead>
      <tbody>
      @forelse($p->allAllocations->sortBy('id') as $a)
        <tr @class(['text-muted' => $a->reversed_at])>
          <td><a href="{{ route('erp.finance.invoice', $a->invoice) }}" class="mono">{{ $a->invoice->number }}</a></td>
          <td>{{ $a->invoice->invoice_date->format('d M Y') }}</td>
          <td>{{ $a->created_at?->format('d M Y') }}</td>
          <td class="text-end num {{ $a->reversed_at ? 'text-decoration-line-through' : '' }}">{{ Fmt::inr($a->amount, 2) }}</td>
          <td>@if($a->reversed_at)<span class="badge-s warn"><span class="dot"></span>Released</span><span class="cell-sub">{{ $a->reversal_reason }}</span>@else<span class="badge-s ok"><span class="dot"></span>Applied</span>@endif</td>
        </tr>
      @empty
        <tr><td colspan="5" class="text-muted">Not allocated to any invoice.</td></tr>
      @endforelse
      </tbody>
    </table></div>
    <div class="totals mt-3 num">
      <div><span class="text-muted">Amount received</span><span>{{ Fmt::inr($p->amount, 2) }}</span></div>
      <div><span class="text-muted">Allocated to invoices</span><span>{{ Fmt::inr($p->allocatedAmount(), 2) }}</span></div>
      <div class="grand"><span>Advance (unallocated)</span><span class="amt-credit">{{ Fmt::inr($left, 2) }}</span></div>
    </div>
    <p class="text-muted small mt-4 mb-0">Computer-generated receipt. Advance is held against future invoices of this distributor.</p>
  </div>
</article>

@if($canWrite && $p->status === 'active')
  @if(bccomp($left, '0', 2) > 0 && $open->count())
    <x-erp.modal id="allocate" :title="'Allocate advance · '.$p->receipt_number" :subtitle="Fmt::inr($left).' of this payment is not yet set against any invoice.'" :action="route('erp.finance.payments.allocate', $p)" submit="Allocate" size="wide" data-alloc-form :data-available="$left">
      <input type="hidden" name="mode" value="manual">
      @include('erp.finance.partials.alloc-list', ['open' => $open, 'form' => 'allocate'])
    </x-erp.modal>
  @endif
  <x-erp.modal id="reverse" :title="'Reverse payment '.$p->receipt_number" subtitle="Use this for a bounced cheque, a duplicate or a wrong entry. The payment and its allocations stay on record, flagged reversed; the invoices it paid become pending again."
    :action="route('erp.finance.payments.reverse', $p)" submit="Reverse payment" submitClass="btn-danger" :confirm="'Reverse '.Fmt::inr($p->amount).' received from '.$p->distributor->business_name.'? This cannot be undone.'" tone="danger">
    <x-erp.field form="reverse" name="reason" label="Reason" required minlength="5" maxlength="255" placeholder="Cheque bounced / entered twice / wrong distributor"/>
  </x-erp.modal>
@endif
@endsection
@push('scripts')<script src="{{ asset('js/finance.js') }}?v={{ @filemtime(public_path('js/finance.js')) }}" defer></script>@endpush
