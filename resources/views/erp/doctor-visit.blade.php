@extends('erp.layout')
@use('App\Support\Fmt')
@php($tz = 'Asia/Kolkata')
@section('title', 'Visit to Dr. '.$v->doctor_name)
@section('crumb')<a href="{{ route('erp.doctor-visits') }}">Doctor Visits</a>@endsection
@section('subtitle', $v->visited_at->setTimezone($tz)->format('l, d M Y · h:i A').' IST · by '.$v->user->name)
@section('actions')
  <a href="{{ route('erp.doctor-visits', ['doctor_id' => $v->doctor_id]) }}" class="btn btn-light"><x-icon name="user" size="sm"/>Doctor’s history</a>
  <a href="{{ route('erp.doctor-visits', ['user_id' => $v->user_id]) }}" class="btn btn-light"><x-icon name="users" size="sm"/>{{ $v->user->name }}’s visits</a>
  @if(auth()->user()->hasRole('admin', 'distributor'))<x-erp.delete :action="route('erp.doctor-visits.delete', $v)" :confirm="'Delete this visit to '.$v->doctor_name.'? Its photo is deleted too.'" class="btn btn-outline-danger"/>@endif
@endsection
@section('content')
<div class="row g-3">
  <div class="col-lg-5">
    <section class="panel p-3 h-100">
      <div class="form-section">Visit</div>
      <dl class="kv">
        <dt>Doctor</dt><dd>Dr. {{ $v->doctor_name }}</dd>
        <dt>Doctor ID</dt><dd class="mono">{{ $v->doctor_id }}</dd>
        <dt>Mobile</dt><dd>{{ $v->doctor_phone ?: '—' }}</dd>
        @if($v->doctor?->qualification)<dt>Qualification</dt><dd>{{ $v->doctor->qualification }}</dd>@endif
        @if($v->doctor?->specialization)<dt>Specialization</dt><dd>{{ $v->doctor->specialization }}</dd>@endif
        @if($v->doctor?->email)<dt>Email</dt><dd>{{ $v->doctor->email }}</dd>@endif
        @if($v->doctor?->clinic || $v->doctor?->area)<dt>Clinic / area</dt><dd>{{ collect([$v->doctor->clinic, $v->doctor->area])->filter()->implode(' · ') }}</dd>@endif
        <dt>Representative</dt><dd>{{ $v->user->name }} <span class="text-muted small">(staff ID {{ $v->user_id }})</span></dd>
        <dt>Distributor</dt><dd>{{ $v->distributor->business_name }}</dd>
        <dt>Visited (IST)</dt><dd>{{ $v->visited_at->setTimezone($tz)->format('d M Y, h:i A') }}</dd>
        <dt>Received by server</dt><dd>{{ $v->created_at->setTimezone($tz)->format('d M Y, h:i A') }}</dd>
        <dt>Purpose</dt><dd><span class="badge-s info">{{ $v->purpose }}</span></dd>
        <dt>Remarks</dt><dd style="white-space:pre-line">{{ $v->remarks ?: '—' }}</dd>
      </dl>
      <div class="form-section mt-3">Location</div>
      @if($v->hasLocation())
        <dl class="kv">
          <dt>Coordinates</dt><dd class="mono">{{ round($v->latitude, 6) }}, {{ round($v->longitude, 6) }}</dd>
          <dt>Accuracy</dt><dd>{{ $v->accuracy_m !== null ? '±'.round($v->accuracy_m).' m' : 'not reported' }}</dd>
          <dt>Address</dt><dd>{{ $v->address ?: '—' }}@if($v->address)<span class="text-muted small"> ({{ $v->address_source === 'device' ? 'from the phone' : 'from the map service' }})</span>@endif</dd>
        </dl>
        <a class="small" target="_blank" rel="noopener" href="https://maps.google.com/?q={{ $v->latitude }},{{ $v->longitude }}"><x-icon name="pin" size="sm"/>Open in Google Maps</a>
        <p class="text-muted small mt-2 mb-0">Reported by the representative’s phone; not independently verified.</p>
      @else
        <div class="callout"><x-icon name="alert" size="sm"/>No GPS location: {{ $v->location_status === 'denied' ? 'location permission was denied on the phone.' : 'the phone could not get a location fix.' }}</div>
      @endif
    </section>
  </div>
  <div class="col-lg-7">
    @if($v->hasLocation())
      <section class="panel p-2 mb-3"><div id="visit-map" class="visit-map" role="region" aria-label="Map of this visit"></div></section>
    @endif
    @if($v->photo_path)
      <section class="panel p-3 mb-3"><div class="form-section">Photo</div>
        <a href="{{ route('erp.doctor-visits.photo', $v) }}" target="_blank" rel="noopener"><img src="{{ route('erp.doctor-visits.photo', $v) }}" alt="Photo taken at the visit" style="max-width:100%;max-height:420px;border-radius:8px"></a>
      </section>
    @endif
    <section class="panel">
      <div class="panel-head"><div><h2>Other visits to Dr. {{ $v->doctor_name }}</h2></div></div>
      @if($recent->count())
        <div class="table-wrap"><table class="table table-sm">
          <tbody>@foreach($recent as $o)<tr><td class="text-nowrap">{{ $o->visited_at->setTimezone($tz)->format('d M Y h:i A') }}</td><td>{{ $o->user->name }}</td><td>{{ $o->purpose }}</td><td>@if($o->hasLocation())<x-icon name="pin" size="sm"/>@else<span class="badge-s warn">No GPS</span>@endif</td><td class="actions"><a href="{{ route('erp.doctor-visits.show', $o) }}" class="btn btn-sm btn-light">Open</a></td></tr>@endforeach</tbody>
        </table></div>
      @else
        <p class="text-muted p-3 mb-0">This is the only visit recorded for this doctor.</p>
      @endif
    </section>
  </div>
</div>
@if($v->hasLocation())
  @include('erp.partials.visit-map', ['mapId' => 'visit-map', 'points' => [[
    'id' => $v->id, 'lat' => $v->latitude, 'lng' => $v->longitude, 'acc' => $v->accuracy_m, 'doctor' => $v->doctor_name, 'staff' => $v->user->name,
    'purpose' => $v->purpose, 'address' => $v->address, 'at' => $v->visited_at->setTimezone($tz)->format('d M Y h:i A'), 'url' => null]]])
@endif
@endsection
