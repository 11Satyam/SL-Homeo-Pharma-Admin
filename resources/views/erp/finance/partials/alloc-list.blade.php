{{-- Invoice rows with an amount input each (name="alloc[invoice_id]"). Expects $open (invoices with paid/pending), optional $form (modal id for old input). --}}
@use('App\Support\Fmt')
@php($form = $form ?? null)
<div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
  <span class="text-muted small">Oldest due first. Enter how much of this payment goes to each invoice.</span>
  <button type="button" class="btn btn-sm btn-light" data-alloc-fill><x-icon name="check" size="sm"/>Fill oldest first</button>
</div>
<div class="alloc-list">
  @foreach($open as $i)
    @php($pend = $i->pendingAmount())
    <div class="alloc-item">
      <div><b class="mono">{{ $i->number }}</b>
        <div class="due">{{ $i->invoice_date->format('d M Y') }} · Due {{ $i->due_date->format('d M Y') }}@if($i->isOverdue()) · <span class="text-danger fw-semibold">{{ $i->daysOverdue() }} days overdue</span>@endif · Total {{ Fmt::inr($i->total) }}</div></div>
      <div class="pend text-end"><span class="amt-pending">{{ Fmt::inr($pend) }}</span><div class="due">pending · <a href="#" data-alloc-full>pay in full</a></div></div>
      <input type="number" name="alloc[{{ $i->id }}]" min="0" max="{{ $pend }}" step="0.01" inputmode="decimal" class="form-control text-end" placeholder="0.00"
        data-alloc-input data-pending="{{ $pend }}" value="{{ ($form === null || old('_form') === $form) ? old('alloc.'.$i->id) : '' }}" aria-label="Amount for {{ $i->number }}">
    </div>
  @endforeach
</div>
<div class="alloc-summary mt-2" data-alloc-summary aria-live="polite">
  <span>Allocated <b data-alloc-total>₹0</b></span><span>Left as advance <b data-alloc-left>₹0</b></span><span class="over" data-alloc-over hidden>More than the amount available</span>
</div>
