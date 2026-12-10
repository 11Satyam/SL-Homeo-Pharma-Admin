@extends('erp.layout')
@use('App\Support\Fmt')
@section('title', 'Transfer invoice '.$t->invoiceNumber())
@section('crumb')<a href="{{ route('erp.transfers') }}">Transfers</a>@endsection
@php($tot = $t->totals())
@php($dist = $t->to->distributor)
@section('subtitle')
  <x-erp.status :value="$t->status"/> <span class="ms-2">Transfer {{ $t->number }} · {{ $t->from->name }} → {{ $t->to->name }}</span>
@endsection
@section('actions')
  <a href="{{ route('erp.transfers') }}" class="btn btn-light"><x-icon name="truck" size="sm"/>All transfers</a>
  <button type="button" class="btn btn-primary" onclick="window.print()"><x-icon name="printer" size="sm"/>Print / PDF</button>
@endsection
@section('content')
@if($billed ?? null)
  <div class="callout mb-3 no-print align-items-center"><x-icon name="rupee" size="sm"/>
    <span class="flex-fill">Payment: <x-erp.status :value="$billed->paymentStatus()"/> · Paid <b class="amt-paid">{{ Fmt::inr($billed->paidAmount()) }}</b> of {{ Fmt::inr($billed->total) }}
      @if(bccomp($billed->pendingAmount(), '0', 2) > 0) · <span class="amt-pending">{{ Fmt::inr($billed->pendingAmount()) }}</span> pending, due {{ $billed->due_date->format('d M Y') }}@endif</span>
    <a href="{{ route('erp.finance.invoice', $billed) }}" class="btn btn-sm btn-light">Payments<x-icon name="arrow-right" size="sm"/></a>
  </div>
@endif
<div class="ti-wrap">@include('erp.partials.tax-invoice', ['doc' => \App\Support\TaxInvoice::forTransfer($t)])</div>
@endsection
