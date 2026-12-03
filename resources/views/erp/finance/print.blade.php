@extends('erp.layout')
@use('App\Support\Fmt')
@section('title', $title)
@section('crumb')<a href="{{ route('erp.finance') }}">Finance</a>@endsection
@section('subtitle'){{ $range ? $range.' · ' : '' }}Generated {{ now()->format('d M Y, H:i') }} by {{ auth()->user()->name }} · {{ config('finance.company_name') }}@endsection
@section('actions')
  <a href="{{ url()->previous() }}" class="btn btn-light">Back</a>
  <button type="button" class="btn btn-primary" onclick="window.print()"><x-icon name="printer" size="sm"/>Print / Save as PDF</button>
@endsection
@php($cell = fn ($c) => is_float($c) ? Fmt::inr($c, 2) : (is_int($c) ? Fmt::num($c) : $c))
@section('content')
<section class="panel print-report finance-print">
  <div class="table-wrap"><table class="table">
    <thead><tr>@foreach($headers as $h)<th>{{ $h }}</th>@endforeach</tr></thead>
    <tbody>
    @forelse($rows as $r)
      <tr>@foreach($r as $c)<td class="{{ is_int($c) || is_float($c) ? 'text-end num text-nowrap' : '' }}">{{ $cell($c) }}</td>@endforeach</tr>
    @empty
      <tr><td colspan="{{ count($headers) }}" class="text-muted">Nothing to report.</td></tr>
    @endforelse
    </tbody>
    <tfoot class="sum"><tr>@foreach($foot as $c)<td class="{{ is_int($c) || is_float($c) ? 'text-end num text-nowrap' : '' }}">{{ $cell($c) }}</td>@endforeach</tr></tfoot>
  </table></div>
</section>
@if($autoprint)<script>window.addEventListener('load', function () { setTimeout(function () { window.print(); }, 300); });</script>@endif
@endsection
