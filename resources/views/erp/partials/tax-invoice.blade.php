{{-- GST tax invoice in the SL Homoeo Pharma print layout. Expects $doc from App\Support\TaxInvoice. --}}
@php($n2 = fn ($v) => number_format((float) $v, 2))
@php($s = $doc['seller'])
@php($b = $doc['buyer'])
@php($fill = max(0, 14 - count($doc['lines'])))
<div class="tax-inv" id="print">
  <div class="ti-head">
    <div class="ti-row3">
      <span>@if($s['gstin'])GSTIN : <b class="mono">{{ $s['gstin'] }}</b>@endif</span>
      <span class="ti-title">TAX INVOICE</span>
      <span class="text-end">{{ $doc['copy'] ?? 'Original Copy' }}</span>
    </div>
    <div class="ti-seller">
      <img src="{{ asset('img/slpharma-logo.png') }}" alt="" class="ti-logo">
      <div class="ti-name">{{ $s['name'] }}</div>
      @if($s['address'])<div class="ti-addr">{!! nl2br(e($s['address'])) !!}</div>@endif
      @if($s['dl'])<div class="ti-small">Drug Licence No. : {{ $s['dl'] }}</div>@endif
      <div>{{ collect([$s['phone'] ? 'Mobile:- '.$s['phone'] : null, ($s['web'] ?? null) ? 'Web:- '.$s['web'] : null, ($s['email'] ?? null) ? 'Email:- '.$s['email'] : null])->filter()->implode('  ') }}</div>
    </div>
  </div>

  @if($doc['note'] ?? null)<div class="ti-note">{{ $doc['note'] }}</div>@endif

  <div class="ti-grid">
    <div>
      <dl class="ti-kv">
        <dt>Invoice No.</dt><dd><b class="mono">{{ $doc['number'] }}</b></dd>
        <dt>Dated</dt><dd>{{ ($doc['issue_date'] ?? $doc['date'])?->format('d-m-Y') }}@if($doc['date']) &nbsp;( {{ $doc['date']->format('h:i A') }} )@endif</dd>
        @foreach($doc['refs'] as $k => $v)<dt>{{ $k }}</dt><dd>{{ $v }}</dd>@endforeach
      </dl>
    </div>
    <div>
      <dl class="ti-kv">
        <dt>Place of Supply</dt><dd>{{ $doc['place_of_supply'] }}</dd>
        <dt>Reverse Charge</dt><dd>N</dd>
      </dl>
    </div>
  </div>

  <div class="ti-grid ti-parties">
    @foreach(['Billed to', 'Shipped to'] as $cap)
      <div>
        <div class="ti-cap">{{ $cap }} :</div>
        <div class="fw-semibold">{{ $b['name'] }}</div>
        @if($b['contact'] ?? null)<div>{{ $b['contact'] }}</div>@endif
        @if($b['address'] ?? null)<div>{!! nl2br(e($b['address'])) !!}</div>@endif
        @if(($b['area'] ?? null) && ! str_contains((string) ($b['address'] ?? ''), $b['area']))<div>{{ $b['area'] }}</div>@endif
        @if($b['phone'] ?? null)<div>Mobile : {{ $b['phone'] }}</div>@endif
        <dl class="ti-kv mt-auto pt-2">
          <dt>GSTIN / UIN</dt><dd class="mono">{{ $b['gstin'] ?? '' }}</dd>
          <dt>D.L. No.</dt><dd>{{ $b['dl'] ?? '' }}</dd>
        </dl>
      </div>
    @endforeach
  </div>

  <table class="ti-items">
    <thead><tr>
      <th style="width:4%">S.N.</th><th>Description of Goods</th><th style="width:10%">HSN/SAC Code</th><th class="text-end" style="width:8%">Qty.</th>
      <th style="width:6%">Unit</th><th class="text-end" style="width:10%">List Price</th><th style="width:9%">Discount</th><th class="text-end" style="width:9%">Price</th><th class="text-end" style="width:12%">Amount(₹)</th>
    </tr></thead>
    <tbody>
      @foreach($doc['lines'] as $i => $l)
        <tr>
          <td class="text-end">{{ $i + 1 }}.</td>
          <td>{{ $l['name'] }}@if($l['sku']) <span class="ti-sku">{{ $l['sku'] }}</span>@endif</td>
          <td class="mono">{{ $l['hsn'] }}</td>
          <td class="text-end">{{ $n2($l['qty']) }}</td>
          <td>{{ $l['unit'] ? ucfirst($l['unit']).'.' : '' }}</td>
          <td class="text-end">{{ $n2($l['price']) }}</td>
          <td>{{ $n2($l['disc_pct']) }} %</td>
          <td class="text-end">{{ $n2($l['net']) }}</td>
          <td class="text-end">{{ $n2($l['amount']) }}</td>
        </tr>
      @endforeach
      @if($doc['tax'] > 0 || $doc['round_off'] != 0)
        <tr class="ti-gap"><td></td><td></td><td></td><td></td><td></td><td></td><td></td><td></td><td class="text-end ti-sub">{{ $n2($doc['taxable']) }}</td></tr>
      @endif
      @foreach($doc['taxes'] as $t)
        @continue($t['tax'] == 0)
        @if($doc['igst'])
          <tr class="ti-add"><td></td><td class="text-end"><i>Add : IGST @ {{ (float) $t['rate'] }}%</i></td><td></td><td></td><td></td><td></td><td></td><td></td><td class="text-end">{{ $n2($t['igst']) }}</td></tr>
        @else
          <tr class="ti-add"><td></td><td class="text-end"><i>Add : CGST @ {{ (float) $t['rate'] / 2 }}%</i></td><td></td><td></td><td></td><td></td><td></td><td></td><td class="text-end">{{ $n2($t['cgst']) }}</td></tr>
          <tr class="ti-add"><td></td><td class="text-end"><i>Add : SGST @ {{ (float) $t['rate'] / 2 }}%</i></td><td></td><td></td><td></td><td></td><td></td><td></td><td class="text-end">{{ $n2($t['sgst']) }}</td></tr>
        @endif
      @endforeach
      @if($doc['round_off'] != 0)
        <tr class="ti-add"><td></td><td class="text-end"><i>{{ $doc['round_off'] > 0 ? 'Add' : 'Less' }} : Rounded Off</i></td><td></td><td></td><td></td><td></td><td></td><td></td><td class="text-end">{{ $n2(abs($doc['round_off'])) }}</td></tr>
      @endif
      @for($k = 0; $k < $fill; $k++)<tr class="ti-fill{{ $k >= 5 ? ' ti-fill-more' : '' }}"><td></td><td></td><td></td><td></td><td></td><td></td><td></td><td></td><td></td></tr>@endfor
    </tbody>
    <tfoot><tr>
      <td></td><td class="text-end">Grand Total</td><td></td><td class="text-end ti-qty">{{ $n2($doc['qty']) }}</td><td colspan="4">Units</td>
      <td class="text-end"><b>₹ {{ $n2($doc['total']) }}</b></td>
    </tr></tfoot>
  </table>

  <div class="ti-block">
    <table class="ti-taxes">
      <thead><tr><th>Tax Rate</th><th class="text-end">Taxable Amt.</th>@if($doc['igst'])<th class="text-end">IGST Amt.</th>@else<th class="text-end">CGST Amt.</th><th class="text-end">SGST Amt.</th>@endif<th class="text-end">Total Tax</th></tr></thead>
      <tbody>@foreach($doc['taxes'] as $t)<tr><td>{{ (float) $t['rate'] }}%</td><td class="text-end">{{ $n2($t['taxable']) }}</td>@if($doc['igst'])<td class="text-end">{{ $n2($t['igst']) }}</td>@else<td class="text-end">{{ $t['cgst'] ? $n2($t['cgst']) : '--' }}</td><td class="text-end">{{ $t['sgst'] ? $n2($t['sgst']) : '--' }}</td>@endif<td class="text-end">{{ $n2($t['tax']) }}</td></tr>@endforeach</tbody>
    </table>
  </div>

  <div class="ti-block ti-words">{{ $doc['words'] }}</div>

  @if($s['company'] && (config('finance.bank_details') || config('finance.upi_id')))
    <div class="ti-block ti-bank"><span>Bank Details :</span><div>{{ config('finance.bank_details') }}@if(config('finance.upi_id'))<br>UPI ID - {{ config('finance.upi_id') }}@endif</div></div>
  @endif

  <div class="ti-foot">
    <div class="ti-terms">
      <div class="ti-cap"><u>Terms &amp; Conditions</u></div>
      <div>E.&amp; O.E.</div>
      <div>1. Goods once sold will not be taken back.</div>
      <div>2. Interest @ {{ config('finance.interest_rate') }}% p.a. will be charged if the payment is not made with in the stipulated time.</div>
      <div>3. Subject to '{{ config('finance.jurisdiction') }}' Jurisdiction only.</div>
    </div>
    <div class="ti-sign">
      <div class="ti-recv">Receiver's Signature :</div>
      <div class="ti-auth"><div>for {{ $s['name'] }}</div><div class="mt-auto">Authorised Signatory</div></div>
    </div>
  </div>
</div>
