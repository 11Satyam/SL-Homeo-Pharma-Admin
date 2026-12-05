<div class="d-flex align-items-center gap-2 mb-2"><img src="{{ asset('img/slpharma-logo.png') }}" alt="{{ config('finance.company_name') }} logo" style="width:56px;height:56px;object-fit:contain;border-radius:6px"><b class="text-uppercase">{{ config('finance.company_name') }}</b></div>
<div class="text-muted small mb-3" style="line-height:1.5">
  {{ config('finance.company_address') }}<br>
  @if(config('finance.company_gstin'))GSTIN: <b class="mono text-body">{{ config('finance.company_gstin') }}</b><br>@endif
  @if(config('finance.drug_licence_no'))Drug Licence No.: {{ config('finance.drug_licence_no') }}<br>@endif
  {{ collect([config('finance.company_mobile') ? 'Mobile: '.config('finance.company_mobile') : null, config('finance.company_web') ? 'Web: '.config('finance.company_web') : null])->filter()->implode(' · ') }}
</div>
