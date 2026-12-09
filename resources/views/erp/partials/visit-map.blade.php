{{-- Interactive map (Leaflet + OpenStreetMap tiles, no API key) of doctor-visit points.
     $points: [{id, lat, lng, acc, doctor, staff, purpose, address, at, url}]. Buttons with data-map-focus="{id}" fly to a point. --}}
@push('scripts')
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="">
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
<script type="application/json" id="{{ $mapId }}-data">@json($points)</script>
<script>
(function () {
  var el = document.getElementById(@json($mapId)); if (!el) return;
  if (!window.L) { el.innerHTML = '<div class="p-3 text-muted small">The map could not load (no internet connection to the map service). Use the coordinates links instead.</div>'; return; }
  var pts = JSON.parse(document.getElementById(@json($mapId.'-data')).textContent);
  var map = L.map(el, { scrollWheelZoom: false });
  L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap contributors' }).addTo(map);
  var esc = function (s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; };
  var byId = {}, bounds = [];
  pts.forEach(function (p) {
    var m = L.marker([p.lat, p.lng]).addTo(map).bindPopup(
      '<b>Dr. ' + esc(p.doctor) + '</b><br>' + esc(p.at) + (p.staff ? ' · ' + esc(p.staff) : '') + '<br>' + esc(p.purpose)
      + (p.address ? '<br><span style="color:#667">' + esc(p.address) + '</span>' : '')
      + '<br>' + esc(p.lat.toFixed(5) + ', ' + p.lng.toFixed(5)) + (p.acc != null ? ' (±' + Math.round(p.acc) + ' m)' : '')
      + (p.url ? '<br><a href="' + esc(p.url) + '">Visit details</a>' : '')
      + ' · <a target="_blank" rel="noopener" href="https://maps.google.com/?q=' + p.lat + ',' + p.lng + '">Google Maps</a>');
    if (p.acc) L.circle([p.lat, p.lng], { radius: p.acc, weight: 1, fillOpacity: .08 }).addTo(map);
    byId[p.id] = m; bounds.push([p.lat, p.lng]);
  });
  if (bounds.length === 1) map.setView(bounds[0], 16); else map.fitBounds(bounds, { padding: [30, 30], maxZoom: 16 });
  map.on('click', function () { map.scrollWheelZoom.enable(); });
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-map-focus]'); if (!b) return;
    var m = byId[b.getAttribute('data-map-focus')]; if (!m) return;
    e.preventDefault(); el.scrollIntoView({ behavior: 'smooth', block: 'center' });
    map.setView(m.getLatLng(), 17); m.openPopup();
  });
})();
</script>
@endpush
