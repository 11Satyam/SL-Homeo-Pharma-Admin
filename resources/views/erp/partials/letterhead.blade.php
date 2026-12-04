<div class="d-flex align-items-center gap-2 mb-2"><span class="brand-mark" style="width:30px;height:30px;font-size:.75rem">SL</span><b class="text-uppercase">{{ config('finance.company_name') }}</b></div>
<div class="text-muted small mb-3" style="line-height:1.5">
  {{ config('finance.company_address') }}<br>
  @if(config('finance.drug_licence_no'))Drug Licence No.: {{ config('finance.drug_licence_no') }}<br>@endif
  {{ collect([config('finance.company_mobile') ? 'Mobile: '.config('finance.company_mobile') : null, config('finance.company_web') ? 'Web: '.config('finance.company_web') : null])->filter()->implode(' · ') }}
</div>
