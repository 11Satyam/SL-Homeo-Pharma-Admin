@extends('erp.layout')
@use('App\Support\Fmt')
@section('title', 'Invoice '.$invoice->number)
@section('crumb')<a href="{{ route('erp.invoices') }}">Invoices</a>@endsection
@php($out = (float) $invoice->outstanding())
@php($st = $out <= 0.004 ? 'paid' : ($invoice->due_date->lt(today()) ? 'overdue' : ($out < (float) $invoice->total ? 'partial' : 'unpaid')))
@section('subtitle')
  <x-erp.status :value="$st"/> <span class="ms-2">Order {{ $order->number }} · {{ $invoice->shop->name }}</span>
  @if($invoice->revision)<span class="badge-s warn ms-2" data-tip="Corrected after issue|Last corrected {{ $invoice->revised_at?->setTimezone('Asia/Kolkata')->format('d M Y h:i A') }}"><span class="dot"></span>Revised · rev {{ $invoice->revision }}</span>@endif
@endsection
@section('actions')
  <a href="{{ route('erp.shop', $invoice->shop) }}" class="btn btn-light"><x-icon name="store" size="sm"/>Shop statement</a>
  @if($canCorrect)<button type="button" class="btn btn-light" data-open="correct-invoice"><x-icon name="edit" size="sm"/>Correct invoice</button>@endif
  @if(auth()->user()->hasRole('admin', 'distributor'))<x-erp.delete reason id="delete-invoice" :action="route('erp.invoices.delete', $invoice)" label="Delete invoice" class="btn btn-outline-danger" :confirm="'The delivered goods go back into '.$order->distributor->business_name.'’s stock, the order is cancelled, and any payment on it stays with the shop as an advance. Not possible once returns are recorded.'"/>@endif
  <button type="button" class="btn btn-primary" onclick="window.print()"><x-icon name="printer" size="sm"/>Print / PDF</button>
@endsection
@section('content')
<div class="ti-wrap">@include('erp.partials.tax-invoice', ['doc' => \App\Support\TaxInvoice::forShopInvoice($invoice, $order)])</div>

<section class="panel mt-3 no-print ti-side">
  <div class="panel-head"><div><h2>Payment summary</h2><p class="hint">Not printed. Payment terms: {{ $invoice->shop->payment_terms_days }} days, due {{ $invoice->due_date->format('d M Y') }}.@if($invoice->revision) Originally issued for {{ Fmt::money($invoice->original_total) }}.@endif</p></div><x-erp.status :value="$st"/></div>
  <div class="panel-body">
    <div class="doc"><div class="totals num" style="width:min(420px,100%)">
      <div class="grand mt-0 pt-0 border-0"><span>Invoice total</span><span>{{ Fmt::money($invoice->total) }}</span></div>
      <div><span class="text-muted">Payments allocated</span><span>− {{ Fmt::money($invoice->allocations->sum('amount')) }}</span></div>
      <div><span class="text-muted">Credit notes</span><span>− {{ Fmt::money($invoice->creditNotes->sum('amount')) }}</span></div>
      <div class="grand {{ $st === 'overdue' ? 'text-danger' : '' }}"><span>Balance due</span><span>{{ Fmt::money(max(0, $out)) }}</span></div>
    </div></div>
    @if($invoice->creditNotes->count())
      <div class="mt-3"><div class="form-section">Credit notes</div>
        @foreach($invoice->creditNotes as $cn)<div class="d-flex justify-content-between small py-1 border-bottom"><span>{{ $cn->created_at->format('d M Y') }} · {{ $cn->reason }}</span><span class="num">{{ Fmt::money($cn->amount) }}</span></div>@endforeach</div>
    @endif
  </div>
</section>

@if($invoice->revisions->count())
<section class="panel mt-3 no-print">
  <div class="panel-head"><div><h2>Correction history</h2><p class="hint">Every change to this invoice after it was issued. The original lines are kept under revision 1.</p></div></div>
  <div class="table-wrap"><table class="table">
    <thead><tr><th>Rev.</th><th>When <span class="text-muted fw-normal">(IST)</span></th><th>By</th><th>Reason</th><th>What changed</th><th class="text-end">Total before → after</th><th></th></tr></thead>
    <tbody>
    @foreach($invoice->revisions as $rv)
      <tr>
        <td class="mono">{{ $rv->revision }}</td>
        <td class="text-nowrap">{{ $rv->created_at->setTimezone('Asia/Kolkata')->format('d M Y h:i A') }}</td>
        <td>{{ $rv->user?->name ?? '—' }}</td>
        <td>{{ $rv->reason }}</td>
        <td class="small">@foreach($rv->changes as $c)<div>{{ $c['product'] }}: {{ $c['before'] }} → <b>{{ $c['after'] }}</b> <span class="{{ $c['difference'] > 0 ? 'text-success' : 'text-danger' }}">({{ $c['difference'] > 0 ? '+' : '' }}{{ $c['difference'] }})</span>@if(! $c['before']) <span class="badge-s info">added</span>@elseif(! $c['after']) <span class="badge-s bad">removed</span>@endif</div>@endforeach
          @foreach($rv->released ?? [] as $x)<div class="text-muted">{{ Fmt::money($x['amount']) }} of payment {{ $x['receipt'] ?? '#'.$x['payment_id'] }} moved to the shop’s advance</div>@endforeach</td>
        <td class="text-end num text-nowrap">{{ Fmt::money($rv->total_before) }} → <b>{{ Fmt::money($rv->total_after) }}</b></td>
        <td><button type="button" class="icon-btn" data-expand="rv-{{ $rv->id }}" aria-expanded="false" aria-label="Show lines before this revision"><x-icon name="chev-right" size="sm" class="chev"/></button></td>
      </tr>
      <tr class="subrow" id="rv-{{ $rv->id }}" hidden><td colspan="7"><div class="p-2 small">
        <div class="form-section">Invoice lines before revision {{ $rv->revision }}</div>
        <table class="table table-sm mb-0"><thead><tr><th>Product</th><th class="text-end">Qty</th><th class="text-end">Rate</th><th class="text-end">Disc.</th><th class="text-end">GST</th><th class="text-end">Amount</th></tr></thead>
          <tbody>@foreach($rv->lines_before as $lb)<tr><td>{{ $lb['product'] }}</td><td class="text-end num">{{ $lb['qty'] }}</td><td class="text-end num">{{ Fmt::money($lb['price']) }}</td><td class="text-end num">{{ $lb['discount_pct'] ? $lb['discount_pct'].'%' : '—' }}</td><td class="text-end num">{{ $lb['tax_rate'] }}%</td><td class="text-end num">{{ Fmt::money($lb['amount']) }}</td></tr>@endforeach</tbody>
          <tfoot><tr><td colspan="5" class="text-end text-muted">Total</td><td class="text-end num fw-semibold">{{ Fmt::money($rv->total_before) }}</td></tr></tfoot></table>
      </div></td></tr>
    @endforeach
    </tbody>
  </table></div>
</section>
@endif

@if($canCorrect)
  @php($paid = (float) $invoice->allocations->sum('amount'))
  @php($credited = (float) $invoice->creditNotes->sum('amount'))
  <x-erp.modal id="correct-invoice" :title="'Correct invoice '.$invoice->number" size="wide" submit="Save correction"
    :subtitle="'Change quantities, remove a product (set 0) or add one. Prices stay as invoiced; stock at '.$order->distributor->business_name.' is adjusted by the difference only.'"
    :action="route('erp.invoices.correct', $invoice)" confirm="Save this correction? The invoice total, the stock and the balance due will change, and the change is recorded in the invoice history." data-correct-invoice>
    <input type="hidden" name="expected_revision" value="{{ $invoice->revision }}">
    <div class="table-wrap"><table class="table table-sm align-middle">
      <thead><tr><th>Product</th><th class="text-end">Rate</th><th class="text-end">Disc.</th><th class="text-end">Invoiced</th><th style="width:120px">New qty</th><th class="text-end">In stock</th><th class="text-end">New amount</th></tr></thead>
      <tbody>
      @foreach($order->lines as $l)
        @php($old = old('_form') === 'correct-invoice' ? old('qty.'.$l->id, $l->delivered_qty) : $l->delivered_qty)
        <tr data-cline data-price="{{ (float) $l->price }}" data-tax="{{ (float) $l->tax_rate }}" data-disc="{{ (float) ($l->discount_pct ?? 0) }}" data-was="{{ (int) $l->delivered_qty }}" data-free="{{ (int) ($distributorStock[$l->product_id] ?? 0) }}">
          <td>{{ $l->product->name }}<span class="cell-sub mono">{{ $l->product->sku }}@if($l->returned_qty) · {{ $l->returned_qty }} returned (minimum)@endif</span></td>
          <td class="text-end num">{{ Fmt::money($l->price) }}</td>
          <td class="text-end num">{{ (float) $l->discount_pct ? (float) $l->discount_pct.'%' : '—' }}</td>
          <td class="text-end num">{{ $l->delivered_qty }}</td>
          <td><input type="number" name="qty[{{ $l->id }}]" value="{{ $old }}" min="{{ (int) $l->returned_qty }}" step="1" inputmode="numeric" class="form-control form-control-sm text-end" aria-label="New quantity of {{ $l->product->name }}"></td>
          <td class="text-end num text-muted">{{ (int) ($distributorStock[$l->product_id] ?? 0) }}</td>
          <td class="text-end num" data-camt></td>
        </tr>
      @endforeach
      </tbody>
    </table></div>
    @if($products->count())
      <div class="form-section mt-3">Add products</div>
      @for($n = 0; $n < 3; $n++)
        <div class="row g-2 mb-2" data-cadd>
          <div class="col-md-6"><select name="add[{{ $n }}][product_id]" class="form-select form-select-sm" aria-label="Product to add">
            <option value="">— Product —</option>
            @foreach($products as $p)<option value="{{ $p->id }}" data-price="{{ (float) $p->selling_price }}" data-tax="{{ (float) $p->tax_rate }}" data-free="{{ (int) ($distributorStock[$p->id] ?? 0) }}" @selected(old('add.'.$n.'.product_id') == $p->id)>{{ $p->name }} · {{ Fmt::money($p->selling_price) }} · {{ (int) ($distributorStock[$p->id] ?? 0) }} in stock</option>@endforeach
          </select></div>
          <div class="col-md-2"><input type="number" name="add[{{ $n }}][qty]" min="1" step="1" inputmode="numeric" class="form-control form-control-sm text-end" placeholder="Qty" value="{{ old('add.'.$n.'.qty') }}" aria-label="Quantity to add"></div>
          <div class="col-md-2"><input type="number" name="add[{{ $n }}][discount_pct]" min="0" max="100" step="0.01" class="form-control form-control-sm text-end" placeholder="Disc. %" value="{{ old('add.'.$n.'.discount_pct') }}" aria-label="Discount percent"></div>
          <div class="col-md-2 text-end num small pt-1" data-camt></div>
        </div>
      @endfor
    @endif
    <x-erp.field form="correct-invoice" name="reason" label="Reason for the correction" required maxlength="255" placeholder="e.g. Shop asked for 5 more strips of Arnica 30"/>
    <div class="order-sum mt-3">
      <div><span class="text-muted">Current total {{ Fmt::money($invoice->total) }}</span><span class="cell-sub">Paid {{ Fmt::money($paid) }}@if($credited) · credit notes {{ Fmt::money($credited) }}@endif</span></div>
      <div class="sum-figs"><span>Difference <b data-cdiff>₹0.00</b></span><span>New total <b class="fs-5 ms-1" data-ctotal>{{ Fmt::money($invoice->total) }}</b></span></div>
    </div>
    <div class="callout mt-2" data-cnote data-paid="{{ $paid + $credited }}" data-old="{{ (float) $invoice->total }}"><x-icon name="info" size="sm"/><span data-cnote-text>Totals are recalculated by the server when you save.</span></div>
  </x-erp.modal>
  @push('scripts')
  <script>
  (function () {
    var f = document.querySelector('[data-correct-invoice]'); if (!f) return;
    var inr = function (x) { return '₹' + x.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); };
    var r2 = function (x) { return Math.round((x + Number.EPSILON) * 100) / 100; };
    var amt = function (price, tax, disc, q) { var g = r2(price * q), dsc = r2(g * disc / 100), net = g - dsc; return r2(net + net * tax / 100); };
    var note = f.querySelector('[data-cnote]'), paid = parseFloat(note.dataset.paid) || 0, old = parseFloat(note.dataset.old) || 0;
    var calc = function () {
      var total = 0, short = [];
      f.querySelectorAll('[data-cline]').forEach(function (tr) {
        var inp = tr.querySelector('input'), q = parseInt(inp.value, 10); if (isNaN(q)) q = parseInt(tr.dataset.was, 10);
        var a = amt(+tr.dataset.price, +tr.dataset.tax, +tr.dataset.disc, Math.max(0, q)); total += a;
        tr.querySelector('[data-camt]').textContent = inr(a);
        var up = q - parseInt(tr.dataset.was, 10), free = parseInt(tr.dataset.free, 10);
        inp.setCustomValidity(up > free ? 'Only ' + free + ' more in stock at the distributor.' : '');
        if (up > free) short.push(tr.cells[0].firstChild.textContent.trim());
      });
      f.querySelectorAll('[data-cadd]').forEach(function (row) {
        var o = row.querySelector('select').selectedOptions[0], q = parseInt(row.querySelector('input[name$="[qty]"]').value, 10) || 0;
        var dsc = Math.min(100, Math.max(0, parseFloat(row.querySelector('input[name$="[discount_pct]"]').value) || 0)), cell = row.querySelector('[data-camt]');
        if (!o || !o.value || q <= 0) { cell.textContent = ''; return; }
        var a = amt(+o.dataset.price, +o.dataset.tax, dsc, q); total += a; cell.textContent = inr(a);
        row.querySelector('input[name$="[qty]"]').setCustomValidity(q > +o.dataset.free ? 'Only ' + o.dataset.free + ' in stock at the distributor.' : '');
      });
      total = r2(total); var diff = r2(total - old);
      f.querySelector('[data-ctotal]').textContent = inr(total);
      f.querySelector('[data-cdiff]').textContent = (diff < 0 ? '− ' : '+ ') + inr(Math.abs(diff));
      f.querySelector('[data-cnote-text]').textContent = paid > total + 0.004
        ? inr(r2(paid - total)) + ' already paid/credited is more than the new total. That amount will be taken off this invoice and kept as the shop’s advance.'
        : (paid > 0 ? 'Balance due after saving: ' + inr(r2(total - paid)) + '.' : 'Nothing has been paid on this invoice yet.');
    };
    f.addEventListener('input', calc); f.addEventListener('change', calc); calc();
  })();
  </script>
  @endpush
@endif
@endsection
