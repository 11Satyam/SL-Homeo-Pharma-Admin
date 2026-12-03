{{-- Head-office financial overview. $kpis from DistributorAccounts::kpis(); totals equal the distributor-wise table's totals. --}}
@use('App\Support\Fmt')
<div class="row g-3 mb-3">
  <div class="col-xl-4">
    <a href="{{ route('erp.finance') }}" class="stat stat-hero" aria-label="Total outstanding {{ Fmt::inr($kpis['pending']) }} — open distributor-wise pending payments">
      <div class="label"><span class="tile-ic bad"><x-icon name="rupee" size="sm"/></span><span>Total outstanding</span></div>
      <div class="value num">{{ Fmt::inr($kpis['pending']) }}</div>
      <div class="meta">Pending from <b>{{ $kpis['owing'] }}</b> {{ Str::plural('distributor', $kpis['owing']) }}@if(bccomp($kpis['advance'], '0', 2) > 0) · {{ Fmt::inr($kpis['advance']) }} advance not yet applied @endif</div>
      <span class="cta">View distributor-wise pending<x-icon name="arrow-right" size="sm"/></span>
    </a>
  </div>
  <div class="col-xl-8"><div class="row g-3">
    <div class="col-sm-6 col-lg-4"><x-erp.stat label="Total stock dispatched" class="c-blue" :value="Fmt::inr($kpis['invoiced'])" icon="truck" :href="route('erp.finance.report')"
      :meta="Fmt::num($kpis['units']).' units · '.$kpis['invoice_count'].' '.Str::plural('invoice', $kpis['invoice_count'])"/></div>
    <div class="col-sm-6 col-lg-4"><x-erp.stat label="Stock value with distributors" class="c-violet" :value="Fmt::inr($kpis['stock_value'])" icon="box" tone="violet" meta="On hand at distributors, current rates"/></div>
    <div class="col-sm-6 col-lg-4"><x-erp.stat label="Total payment received" class="c-green" :value="Fmt::inr($kpis['received'])" icon="wallet" tone="ok" :href="route('erp.finance', ['sort' => 'received'])" meta="Active payments (reversals excluded)"/></div>
    <div class="col-sm-6 col-lg-4"><x-erp.stat label="Overdue payments" class="c-rose" :value="Fmt::inr($kpis['overdue'])" icon="clock" :tone="bccomp($kpis['overdue'], '0', 2) > 0 ? 'bad' : ''" :href="route('erp.finance', ['status' => 'overdue'])"
      :meta="$kpis['overdue_invoices'].' '.Str::plural('invoice', $kpis['overdue_invoices']).' · '.$kpis['overdue_distributors'].' '.Str::plural('distributor', $kpis['overdue_distributors'])"/></div>
    <div class="col-sm-6 col-lg-4"><x-erp.stat label="Active distributors" class="c-teal" :value="Fmt::num($kpis['active_distributors'])" icon="building" :href="route('erp.finance', ['all' => 1, 'sort' => 'name'])"
      :meta="$kpis['owing'].' with pending dues'"/></div>
    <div class="col-sm-6 col-lg-4"><x-erp.stat label="Advance held" class="c-amber" :value="Fmt::inr($kpis['advance'])" icon="inbox" tone="warn" meta="Received, not yet allocated to invoices"/></div>
  </div></div>
</div>
