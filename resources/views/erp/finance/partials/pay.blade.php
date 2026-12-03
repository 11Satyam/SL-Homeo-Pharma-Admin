{{-- Record a distributor payment. Expects $distributor, $open (open invoices, oldest due first). --}}
@use('App\Support\Fmt')
@php($old = old('_form') === 'pay')
<x-erp.modal id="pay" :title="'Record payment · '.$distributor->business_name" subtitle="Money received from this distributor. Apply it to invoices now, or keep it as an advance to allocate later."
  :action="route('erp.finance.payments.store', $distributor)" submit="Save payment" size="wide" enctype="multipart/form-data" data-alloc-form>
  <input type="hidden" name="key" value="{{ (string) Str::uuid() }}">
  <div class="row g-3">
    <x-erp.field form="pay" class="col-sm-6 col-md-4" name="payment_date" label="Payment date" type="date" required :value="today()->toDateString()" max="{{ today()->toDateString() }}"/>
    <x-erp.field form="pay" class="col-sm-6 col-md-4" name="amount" label="Payment amount (₹)" type="number" required step="0.01" min="0.01" inputmode="decimal" placeholder="0.00" data-alloc-amount/>
    <x-erp.field form="pay" class="col-sm-6 col-md-4" name="method" label="Payment method" required id="pay-method">
      <select id="pay-method" name="method" class="form-select" required>
        @foreach(\App\Models\DistributorPayment::METHODS as $m)<option value="{{ $m }}" @selected(($old ? old('method') : 'bank_transfer') === $m)>{{ Fmt::label($m) }}</option>@endforeach
      </select>
    </x-erp.field>
    <x-erp.field form="pay" class="col-sm-6 col-md-4" name="transaction_ref" label="Transaction ID / UTR / Cheque no." id="pay-ref" maxlength="100" placeholder="e.g. UTR 4123 5567 8890"
      data-require-if="#pay-method:upi,bank_transfer,cheque" help="Required for UPI, bank transfer and cheque. Used to block duplicate entries."/>
    <x-erp.field form="pay" class="col-sm-6 col-md-4" name="reference" label="Payment reference" maxlength="100" placeholder="Bank / branch / deposit slip"/>
    <x-erp.field form="pay" class="col-sm-6 col-md-4" name="proof" label="Upload payment proof" type="file" accept=".jpg,.jpeg,.png,.webp,.pdf" help="JPG, PNG, WEBP or PDF, up to 5 MB."/>
    <x-erp.field form="pay" class="col-12" name="remarks" label="Remarks" maxlength="500" placeholder="Optional note"/>
  </div>

  <div class="form-section mt-4">Allocate to invoices</div>
  @if($open->count())
    @php($mode = $old ? old('alloc_mode', 'auto') : 'auto')
    <div class="d-flex flex-wrap gap-3 mb-3" role="radiogroup" aria-label="How to allocate">
      <label class="form-check"><input class="form-check-input" type="radio" name="alloc_mode" value="auto" id="am-auto" @checked($mode === 'auto')> <span class="form-check-label"><b>Oldest invoices first</b> (recommended)</span></label>
      <label class="form-check"><input class="form-check-input" type="radio" name="alloc_mode" value="manual" id="am-manual" @checked($mode === 'manual')> <span class="form-check-label">I'll choose invoices</span></label>
      <label class="form-check"><input class="form-check-input" type="radio" name="alloc_mode" value="advance" id="am-advance" @checked($mode === 'advance')> <span class="form-check-label">Keep as advance</span></label>
    </div>
    <div data-show-if="#am-manual:manual">
      @include('erp.finance.partials.alloc-list', ['open' => $open, 'form' => 'pay'])
    </div>
    <div class="callout" data-show-if="#am-auto:auto"><x-icon name="info" size="sm"/>The amount is applied to {{ $open->count() }} open {{ Str::plural('invoice', $open->count()) }} oldest due date first ({{ Fmt::inr($open->reduce(fn ($c, $i) => bcadd($c, $i->pendingAmount(), 2), '0')) }} pending). Anything extra is kept as advance.</div>
    <div class="callout" data-show-if="#am-advance:advance"><x-icon name="info" size="sm"/>The full amount is kept as advance. You can allocate it to invoices later from the receipt or the distributor page.</div>
  @else
    <input type="hidden" name="alloc_mode" value="advance">
    <div class="callout"><x-icon name="info" size="sm"/>This distributor has no open invoices. The payment will be kept as an advance and can be allocated to future invoices.</div>
  @endif
</x-erp.modal>
