@extends('erp.layout')
@use('App\Support\Fmt')
@section('title', 'Invoice '.$invoice->number)
@section('crumb')<a href="{{ route('erp.finance') }}">Distributor Outstanding</a><x-icon name="chev-right" size="sm" class="hide-xs"/><a href="{{ route('erp.finance.distributor', $invoice->distributor) }}">{{ $invoice->distributor->business_name }}</a>@endsection
@php($st = $invoice->paymentStatus())
@php($pending = $invoice->pendingAmount())
@php($canWrite = auth()->user()->hasRole('admin', 'accounts_manager'))
@php($dist = $invoice->distributor)
@section('subtitle')
  <x-erp.status :value="$st"/> <span class="ms-2">{{ $dist->business_name }} · Stock transfer {{ $invoice->transfer?->number ?? '—' }}</span>
@endsection
@section('actions')
  @if($invoice->transfer)<a href="{{ route('erp.transfers.invoice', $invoice->transfer) }}" class="btn btn-light"><x-icon name="truck" size="sm"/>Transfer</a>@endif
  @if($canWrite && $st !== 'cancelled')<button type="button" class="btn btn-light" data-open="gst-inv"><x-icon name="edit" size="sm"/>Change GST</button>@endif
  @if($canWrite && $st !== 'cancelled' && bccomp($pending, '0', 2) > 0)<button type="button" class="btn btn-light" data-open="remind-inv"><x-icon name="send" size="sm"/>Send reminder</button>@endif
  <button type="button" class="btn btn-primary" onclick="window.print()"><x-icon name="printer" size="sm"/>Print / PDF</button>
@endsection
@section('content')
@if($st === 'cancelled')
  <div class="alert alert-danger mb-3" role="alert"><x-icon name="ban" size="sm"/><div><b>Cancelled</b> on {{ $invoice->cancelled_at->format('d M Y, H:i') }} by {{ $invoice->canceller?->name ?? '—' }}: {{ $invoice->cancel_reason }}. It no longer counts as outstanding.</div></div>
@endif
<div class="row g-3">
  <div class="col-xl-8">
    <div class="ti-wrap">@include('erp.partials.tax-invoice', ['doc' => \App\Support\TaxInvoice::forDistributorInvoice($invoice)])</div>
  </div>

  <div class="col-xl-4 no-print">
    <section class="panel mb-3">
      <div class="panel-head"><div><h2>Payment status</h2></div><x-erp.status :value="$st"/></div>
      <div class="panel-body"><div class="fin-figs" style="grid-template-columns:1fr 1fr">
        <div class="fin-fig"><div class="k">Invoice</div><div class="v">{{ Fmt::inr($invoice->total) }}</div></div>
        <div class="fin-fig paid"><div class="k">Received</div><div class="v">{{ Fmt::inr($invoice->paidAmount()) }}</div></div>
        <div class="fin-fig pending" style="grid-column:1/-1"><div class="k">Pending</div><div class="v">{{ Fmt::inr($pending) }}</div></div>
      </div></div>
      @if($canWrite && $st !== 'cancelled' && bccomp($pending, '0', 2) > 0)
        <div class="divide">
          @forelse($advances as $p)
            @php($avail = $p->unallocated())
            <form method="post" action="{{ route('erp.finance.payments.allocate', $p) }}" class="alert-row flex-wrap">@csrf
              <input type="hidden" name="mode" value="manual">
              <span class="flex-fill small"><b class="mono">{{ $p->receipt_number }}</b> · {{ $p->payment_date->format('d M Y') }}<span class="d-block text-muted">{{ Fmt::inr($avail) }} advance available</span></span>
              <input type="number" name="alloc[{{ $invoice->id }}]" step="0.01" min="0.01" max="{{ min((float) $avail, (float) $pending) }}" value="{{ bccomp($avail, $pending, 2) < 0 ? $avail : $pending }}" class="form-control form-control-sm text-end" style="width:120px" aria-label="Amount to allocate from {{ $p->receipt_number }}" required>
              <button class="btn btn-sm btn-primary">Allocate</button>
            </form>
          @empty
            <div class="p-3 small text-muted">No advance is available to allocate. Record a new payment from the <a href="{{ route('erp.finance.distributor', $dist) }}#pay">distributor page</a>.</div>
          @endforelse
        </div>
      @endif
    </section>

    <section class="panel mb-3">
      <div class="panel-head"><div><h2>Payments against this invoice</h2><p class="hint">Partial payments and allocations, newest last</p></div></div>
      @if($invoice->allAllocations->count())
        <div class="divide">
          @foreach($invoice->allAllocations->sortBy('id') as $a)
            <div class="alert-row" @if($a->reversed_at) style="opacity:.65" @endif>
              <span class="a-ic {{ $a->reversed_at ? 'warn' : 'ok' }}"><x-icon :name="$a->reversed_at ? 'undo' : 'wallet'" size="sm"/></span>
              <span class="flex-fill small"><a href="{{ route('erp.finance.receipt', $a->payment) }}" class="mono fw-semibold">{{ $a->payment->receipt_number }}</a> · {{ $a->payment->payment_date->format('d M Y') }} · {{ Fmt::label($a->payment->method) }}
                <span class="d-block text-muted">Allocated {{ $a->created_at?->format('d M Y') }} by {{ $a->creator?->name ?? 'System' }}</span>
                @if($a->reversed_at)<span class="d-block text-danger">Released {{ $a->reversed_at->format('d M Y') }}: {{ $a->reversal_reason }}</span>@endif</span>
              <b class="num {{ $a->reversed_at ? 'text-decoration-line-through text-muted' : 'amt-paid' }}">{{ Fmt::inr($a->amount) }}</b>
              @if($canWrite && ! $a->reversed_at)<button type="button" class="btn btn-sm btn-ghost" data-open="release-{{ $a->id }}" title="Take this allocation off the invoice" aria-label="Release allocation"><x-icon name="undo" size="sm"/></button>@endif
            </div>
          @endforeach
        </div>
      @else
        <x-erp.empty icon="wallet" title="No payments yet" text="Payments allocated to this invoice appear here." style="padding:1.5rem 1rem"/>
      @endif
    </section>

    @if($invoice->reminders->count())
      <section class="panel mb-3"><div class="panel-head"><div><h2>Reminders</h2></div></div>
        <div class="divide">@foreach($invoice->reminders->sortByDesc('id') as $m)
          <div class="alert-row small"><span class="a-ic info"><x-icon name="send" size="sm"/></span><span class="flex-fill">{{ $m->created_at->format('d M Y, H:i') }} · {{ $m->channel === 'whatsapp' ? 'WhatsApp' : 'Copied' }}<span class="d-block text-muted">by {{ $m->sender?->name }}</span></span><b class="num">{{ Fmt::inr($m->amount_due) }}</b></div>
        @endforeach</div></section>
    @endif

    @if($canWrite && $st !== 'cancelled')
      <section class="panel"><div class="panel-body small text-muted">
        Raised in error? <button type="button" class="btn btn-sm btn-outline-danger ms-1" data-open="cancel-inv"><x-icon name="ban" size="sm"/>Cancel invoice</button>
        <div class="mt-2">Cancelling is only possible while no payment is allocated to it. Stock records are not changed.</div>
      </div></section>
    @endif
    <p class="small text-muted mt-3">Raised {{ $invoice->created_at->format('d M Y, H:i') }}{{ $invoice->creator ? ' by '.$invoice->creator->name : '' }} when the transfer was dispatched.</p>
  </div>
</div>

@if($canWrite)
  @foreach($invoice->allAllocations->whereNull('reversed_at') as $a)
    <x-erp.modal :id="'release-'.$a->id" :title="'Release '.Fmt::inr($a->amount).' from '.$invoice->number" subtitle="The amount goes back to the payment as advance, so it can be allocated to the right invoice." :action="route('erp.finance.allocations.release', $a)" submit="Release allocation" submitClass="btn-danger">
      <x-erp.field :form="'release-'.$a->id" name="reason" label="Reason" required minlength="5" maxlength="255" placeholder="Allocated to the wrong invoice"/>
    </x-erp.modal>
  @endforeach
  @if($st !== 'cancelled')
    @php($rates = $invoice->items->pluck('tax_rate')->map(fn ($x) => (float) $x)->unique())
    <x-erp.modal id="gst-inv" :title="'Change GST on '.$invoice->number" subtitle="Totals are recalculated and the change is written to the audit log. The new total cannot be less than what is already received." :action="route('erp.finance.invoices.gst', $invoice)" submit="Save GST">
      <div class="row g-3">
        <x-erp.field form="gst-inv" class="col-md-5" name="gst_rate" label="GST %" id="gi-rate">
          <select id="gi-rate" name="gst_rate" class="form-select">
            <option value="">Keep current ({{ $rates->count() === 1 ? $rates->first().'%' : 'as per product' }})</option>
            @foreach(config('finance.gst_rates') as $g)<option value="{{ $g }}" @selected(old('_form') === 'gst-inv' && (string) old('gst_rate') === (string) $g)>{{ $g }}%</option>@endforeach
          </select>
        </x-erp.field>
        <x-erp.field form="gst-inv" class="col-md-7" name="gstin" label="Distributor GSTIN on this invoice" maxlength="15" style="text-transform:uppercase"
          :value="old('_form') === 'gst-inv' ? old('gstin') : ($invoice->buyer_gstin ?? $dist->gstin)" :placeholder="$dist->gstin ?: '09ABCDE1234F1Z5'"
          help="Saved for this invoice only; the distributor record is not changed. Leave blank to use the GSTIN saved on the distributor."/>
      </div>
    </x-erp.modal>
    <x-erp.modal id="cancel-inv" :title="'Cancel invoice '.$invoice->number" subtitle="The invoice stops counting as outstanding. This is recorded in the ledger and the audit log and cannot be undone." :action="route('erp.finance.invoices.cancel', $invoice)" submit="Cancel invoice" submitClass="btn-danger"
      :confirm="'Cancel '.$invoice->number.' of '.Fmt::inr($invoice->total).'?'" tone="danger">
      <x-erp.field form="cancel-inv" name="reason" label="Reason" required minlength="5" maxlength="255" placeholder="Transfer dispatched to the wrong distributor"/>
    </x-erp.modal>
    @if(bccomp($pending, '0', 2) > 0)
      @include('erp.finance.partials.remind', ['distributor' => $dist, 'invoice' => $invoice, 'text' => $reminderText, 'id' => 'remind-inv', 'last' => $invoice->reminders->sortByDesc('id')->first()])
    @endif
  @endif
@endif
@endsection
@push('scripts')<script src="{{ asset('js/finance.js') }}?v={{ @filemtime(public_path('js/finance.js')) }}" defer></script>@endpush
