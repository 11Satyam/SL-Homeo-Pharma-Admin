@extends('erp.layout')
@use('App\Support\Fmt')
@section('title', 'Doctor Visits')
@section('crumb')<span>Field team</span>@endsection
@section('subtitle', 'Visits recorded by field staff from the mobile app, with the location their phone reported at the time. Times are in IST.')
@php($tz = 'Asia/Kolkata')
@php($keep = fn (array $extra = []) => array_filter(array_merge(request()->only(['from', 'to', 'date', 'user_id', 'doctor_id', 'q', 'gps', 'tab']), $extra), fn ($v) => $v !== null && $v !== ''))
@section('content')
<div class="row g-3 mb-3">
  <div class="col-6 col-lg"><x-erp.stat mini label="Visits (this filter)" :value="Fmt::num($stats['visits'])" icon="map"/></div>
  <div class="col-6 col-lg"><x-erp.stat mini label="Doctors visited" :value="Fmt::num($stats['doctors'])" icon="user" tone="violet"/></div>
  <div class="col-6 col-lg"><x-erp.stat mini label="Representatives" :value="Fmt::num($stats['staff'])" icon="users" tone="ok"/></div>
  <div class="col-6 col-lg"><x-erp.stat mini label="Without GPS" :value="Fmt::num($stats['noGps'])" icon="alert" :tone="$stats['noGps'] ? 'warn' : 'ok'"/></div>
  <div class="col-6 col-lg"><x-erp.stat mini label="Visits today" :value="Fmt::num($stats['today'])" icon="calendar" :href="route('erp.doctor-visits', ['date' => \App\Support\BusinessDay::today()])"/></div>
</div>

@if($doctor || $person)
  <div class="callout mb-3 align-items-center"><x-icon name="{{ $doctor ? 'user' : 'users' }}" size="sm"/>
    <div class="flex-grow-1">
      @if($doctor)<b>Visit history of Dr. {{ $doctor->name }}</b> <span class="text-muted">{{ collect([$doctor->specialization, $doctor->clinic, $doctor->area, $doctor->phone])->filter()->implode(' · ') }}</span>@endif
      @if($doctor && $person)<span class="mx-1">·</span>@endif
      @if($person)<b>Visits by {{ $person->name }}</b> <span class="text-muted">{{ $person->distributor?->business_name }}</span>@endif
    </div>
    <a class="btn btn-sm btn-ghost" href="{{ route('erp.doctor-visits', $keep(['doctor_id' => null, 'user_id' => null])) }}">Show everyone</a>
  </div>
@endif

<section class="panel">
  <form class="toolbar flex-wrap" method="get">
    <input type="hidden" name="tab" value="{{ $tab }}">
    <label class="d-flex align-items-center gap-1 small text-muted">From <input type="date" name="from" value="{{ $f['from'] ?? '' }}" class="form-control" style="max-width:165px" aria-label="From date"></label>
    <label class="d-flex align-items-center gap-1 small text-muted">To <input type="date" name="to" value="{{ $f['to'] ?? '' }}" class="form-control" style="max-width:165px" aria-label="To date"></label>
    <select name="user_id" class="form-select" style="max-width:200px" aria-label="Representative"><option value="">All representatives</option>@foreach($staffList as $s)<option value="{{ $s->id }}" @selected(($f['user_id'] ?? null) == $s->id)>{{ $s->name }}</option>@endforeach</select>
    <select name="doctor_id" class="form-select" style="max-width:220px" aria-label="Doctor"><option value="">All doctors</option>@foreach($doctorList as $d)<option value="{{ $d->id }}" @selected(($f['doctor_id'] ?? null) == $d->id)>Dr. {{ $d->name }}{{ $d->area ? ' · '.$d->area : '' }}</option>@endforeach</select>
    <select name="gps" class="form-select" style="max-width:150px" aria-label="GPS"><option value="">Any location</option><option value="captured" @selected(($f['gps'] ?? '') === 'captured')>With GPS</option><option value="missing" @selected(($f['gps'] ?? '') === 'missing')>Without GPS</option></select>
    <div class="search-input" style="max-width:220px"><x-icon name="search" size="sm"/><input class="form-control" name="q" value="{{ $f['q'] ?? '' }}" placeholder="Doctor, purpose, notes…" aria-label="Search visits"></div>
    <button class="btn btn-light"><x-icon name="filter" size="sm"/>Apply</button>
    <a href="{{ route('erp.doctor-visits', ['tab' => $tab, 'date' => \App\Support\BusinessDay::today()]) }}" class="btn btn-ghost">Today</a>
    @if(request()->hasAny(['from', 'to', 'date', 'user_id', 'doctor_id', 'q', 'gps']))<a href="{{ route('erp.doctor-visits', ['tab' => $tab]) }}" class="btn btn-ghost">Reset</a>@endif
  </form>
  @if($errors->any())<div class="alert alert-danger mx-3" role="alert">{{ $errors->first() }}</div>@endif
  <div class="px-3 pb-2">
    <div class="seg">
      @foreach(['visits' => 'All visits', 'doctors' => 'By doctor', 'staff' => 'By representative'] as $k => $label)
        <a href="{{ route('erp.doctor-visits', $keep(['tab' => $k === 'visits' ? null : $k])) }}" class="{{ $tab === $k ? 'on' : '' }}">{{ $label }}</a>
      @endforeach
    </div>
  </div>

  @if($tab === 'visits')
    @if($points->count())
      <div class="px-3 pb-3">
        <div id="visit-map" class="visit-map" role="region" aria-label="Map of visit locations"></div>
        <div class="small text-muted mt-1">{{ $points->count() }} visit{{ $points->count() === 1 ? '' : 's' }} with GPS on the map{{ $points->count() >= 500 ? ' (latest 500)' : '' }}. Circles show the accuracy the phone reported. Locations are device-reported, not independently verified.</div>
      </div>
    @endif
    @if($rows->count())
    <div class="table-wrap"><table class="table table-hover">
      <thead><tr><th>Visited <span class="text-muted fw-normal">(IST)</span></th><th>Doctor</th><th>Representative</th><th>Purpose &amp; remarks</th><th>Location</th><th><span class="sr-only">Actions</span></th></tr></thead>
      <tbody>
      @foreach($rows as $v)
        <tr id="visit-{{ $v->id }}">
          <td class="text-nowrap"><b class="num">{{ $v->visited_at->setTimezone($tz)->format('d M Y') }}</b><span class="cell-sub">{{ $v->visited_at->setTimezone($tz)->format('h:i A') }}</span></td>
          <td><a href="{{ route('erp.doctor-visits', $keep(['doctor_id' => $v->doctor_id, 'tab' => null])) }}" class="fw-semibold">Dr. {{ $v->doctor_name }}</a><span class="cell-sub">{{ collect([$v->doctor_phone, $v->doctor?->specialization, $v->doctor?->area])->filter()->implode(' · ') }}</span></td>
          <td><a href="{{ route('erp.doctor-visits', $keep(['user_id' => $v->user_id, 'tab' => null])) }}">{{ $v->user->name }}</a>@unless(auth()->user()->scopedDistributorId())<span class="cell-sub">{{ $v->distributor->business_name }}</span>@endunless</td>
          <td style="max-width:280px"><span class="badge-s info">{{ $v->purpose }}</span>@if($v->remarks)<span class="cell-sub" style="white-space:normal">{{ Str::limit($v->remarks, 120) }}</span>@endif</td>
          <td style="max-width:260px">
            @if($v->hasLocation())
              <button type="button" class="btn btn-link p-0 text-start small" data-map-focus="{{ $v->id }}"><x-icon name="pin" size="sm"/>{{ $v->address ?: round($v->latitude, 5).', '.round($v->longitude, 5) }}</button>
              @if($v->accuracy_m !== null)<span class="cell-sub">±{{ round($v->accuracy_m) }} m</span>@endif
            @else
              <span class="badge-s warn" data-tip="No GPS|{{ $v->location_status === 'denied' ? 'Location permission was denied on the phone' : 'The phone could not get a location fix' }}"><span class="dot"></span>No GPS · {{ $v->location_status === 'denied' ? 'permission denied' : 'unavailable' }}</span>
            @endif
          </td>
          <td class="actions">@if($v->photo_path)<span class="text-muted me-1" data-tip="Photo attached"><x-icon name="eye" size="sm"/></span>@endif<a href="{{ route('erp.doctor-visits.show', $v) }}" class="btn btn-sm btn-light">Details</a></td>
        </tr>
      @endforeach
      </tbody>
    </table></div>
    <div class="pager">{{ $rows->links() }}</div>
    @else
      <x-erp.empty icon="map" title="No doctor visits" :text="request()->hasAny(['from','to','date','user_id','doctor_id','q','gps']) ? 'No visits match this filter.' : 'Field staff record doctor visits from the mobile app; they appear here with their GPS location.'"/>
    @endif

  @elseif($tab === 'doctors')
    @if($rows->count())
    <div class="table-wrap"><table class="table table-hover">
      <thead><tr><th>Doctor</th><th>Clinic / area</th><th class="text-end">Visits</th><th class="text-end">Representatives</th><th>Last visit <span class="text-muted fw-normal">(IST)</span></th><th></th></tr></thead>
      <tbody>@foreach($rows as $d)
        <tr><td><b>Dr. {{ $d->name }}</b><span class="cell-sub">{{ collect([$d->specialization, $d->phone])->filter()->implode(' · ') }}</span></td>
          <td>{{ collect([$d->clinic, $d->area])->filter()->implode(' · ') ?: '—' }}@unless(auth()->user()->scopedDistributorId())<span class="cell-sub">{{ $d->distributor->business_name }}</span>@endunless</td>
          <td class="text-end num">{{ $d->visits_n }}</td><td class="text-end num">{{ $d->reps }}</td>
          <td class="text-nowrap">{{ \Illuminate\Support\Carbon::parse($d->last_at, config('app.timezone'))->setTimezone($tz)->format('d M Y h:i A') }}</td>
          <td class="actions"><a class="btn btn-sm btn-light" href="{{ route('erp.doctor-visits', $keep(['doctor_id' => $d->id, 'tab' => null])) }}">History</a></td></tr>
      @endforeach</tbody>
    </table></div>
    <div class="pager">{{ $rows->links() }}</div>
    @else
      <x-erp.empty icon="user" title="No doctors visited" text="No doctor was visited in this filter."/>
    @endif

  @else
    @if($rows->count())
    <div class="table-wrap"><table class="table table-hover">
      <thead><tr><th>Representative</th><th class="text-end">Visits</th><th class="text-end">Doctors</th><th class="text-end">Without GPS</th><th>Last visit <span class="text-muted fw-normal">(IST)</span></th><th></th></tr></thead>
      <tbody>@foreach($rows as $u)
        <tr><td><span class="d-flex align-items-center gap-2"><span class="avatar sm" style="background: {{ Fmt::avatarColor($u->name) }}">{{ Fmt::initials($u->name) }}</span><span>{{ $u->name }}<span class="cell-sub">{{ $u->distributor?->business_name }}</span></span></span></td>
          <td class="text-end num">{{ $u->visits_n }}</td><td class="text-end num">{{ $u->docs }}</td>
          <td class="text-end num {{ $u->no_gps ? 'text-warning-emphasis fw-semibold' : '' }}">{{ $u->no_gps }}</td>
          <td class="text-nowrap">{{ \Illuminate\Support\Carbon::parse($u->last_at, config('app.timezone'))->setTimezone($tz)->format('d M Y h:i A') }}</td>
          <td class="actions"><a class="btn btn-sm btn-light" href="{{ route('erp.doctor-visits', $keep(['user_id' => $u->id, 'tab' => null])) }}">History</a></td></tr>
      @endforeach</tbody>
    </table></div>
    <div class="pager">{{ $rows->links() }}</div>
    @else
      <x-erp.empty icon="users" title="No visits by any representative" text="No visits in this filter."/>
    @endif
  @endif
</section>

@if($tab === 'visits' && $points->count())
  @include('erp.partials.visit-map', ['mapId' => 'visit-map', 'points' => $points])
@endif
@endsection
