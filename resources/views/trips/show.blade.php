@extends('layout')
@section('title', ($trip->plan['title'] ?? 'Your trip').' · Waypassed')

@php
  $checks = $trip->checks['items'] ?? [];
  $freshWx = $trip->checks['weather'] ?? [];
  $fuel = $trip->checks['fuel'] ?? [];
  $counts = collect($checks)->countBy('status');
  $badgeText = ['pass' => 'Checked', 'fail' => 'Failed check', 'unverified' => 'Unverified'];
  $badge = function (?array $c) use ($badgeText) {
      $s = $c['status'] ?? 'unverified';
      return '<span class="badge '.$s.'" title="'.e($c['reason'] ?? 'No live check for this item.').'">'.$badgeText[$s].'</span>';
  };
  $why = fn (?array $c) => $c
      ? e($c['reason']).($c['source_url'] ? ' <a href="'.e($c['source_url']).'" target="_blank" rel="noopener">source</a>' : '')
      : 'Not checked live: confirm before you go.';
  $hm = fn ($m) => $m >= 60 ? intdiv($m, 60).' h '.($m % 60).' min' : $m.' min';
@endphp

@section('content')
@if (! $trip->isFinished())
  {{-- T-252: only the progress text changes while planning; a full reload every 4 s made the page blink. --}}
  @push('head')<noscript><meta http-equiv="refresh" content="10"></noscript>@endpush
  <h1>Planning your trip…</h1>
  <div class="card" data-reveal><span class="spinner"></span><strong id="progress" role="status">{{ $trip->progress ?? 'Queued' }}</strong>
    <p class="muted small">Every hike, drive, place and forecast is looked up, then re-checked. This can take a few minutes. Keep this page open: your plan appears here when it's ready.</p></div>
  <div class="card" data-reveal><div class="muted small">Your request</div>{{ $trip->request }}</div>
  @push('scripts')
  <script>
    (() => {
      const text = document.getElementById('progress'), url = @json(route('trips.status', $trip));
      const check = async () => {
        try {
          const r = await fetch(url, { headers: { Accept: 'application/json' }, cache: 'no-store' });
          if (r.ok) {
            const s = await r.json();
            if (s.finished) { location.reload(); return; }
            if (text.textContent !== s.progress) text.textContent = s.progress;
          }
        } catch { /* offline for a moment: try again */ }
        setTimeout(check, 3000);
      };
      setTimeout(check, 2000);
    })();
  </script>
  @endpush

@elseif ($trip->status === 'failed')
  <h1>We couldn't finish this plan</h1>
  <div class="card" data-reveal><p class="error">{{ $trip->error }}</p><p><a class="btn" href="{{ route('trips.create') }}">Try again</a></p></div>
  <div class="card" data-reveal><div class="muted small">Your request</div>{{ $trip->request }}</div>

@else
  @php
    $plan = $trip->plan;
    // Blade's @json() splits its argument on commas, so build the map data here.
    $mapDays = collect($plan['days'])->map(fn ($d) => collect($d['stops'])->map(fn ($s) => ['name' => $s['name'], 'kind' => $s['kind'], 'lat' => $s['lat'], 'lon' => $s['lon']])->values())->values();
  @endphp
  <h1>{{ $plan['title'] }}</h1>
  <p>{{ $plan['summary'] }}</p>
  @if (! empty($plan['scope_note']))<div class="note">{{ $plan['scope_note'] }}</div>@endif

  <div class="card" data-reveal>
    <strong>Fact check</strong>
    <span class="badge pass">{{ $counts['pass'] ?? 0 }} checked</span>
    <span class="badge unverified">{{ $counts['unverified'] ?? 0 }} unverified</span>
    @if (($counts['fail'] ?? 0) > 0)<span class="badge fail">{{ $counts['fail'] }} failed</span>@endif
    <div class="muted small" style="margin-top:6px">Checked {{ $trip->checked_at->format('M j, Y g:i A') }} UTC against NPS, OpenStreetMap, OSRM and Open-Meteo. Hover or read the line under each item to see why. Unverified items: confirm before you go.</div>
  </div>

  @isset($checks['trip.order'])
    <p class="small">🧭 {{ $checks['trip.order']['reason'] }} {!! $badge($checks['trip.order']) !!}</p>
  @endisset

  <div id="map"></div>
  <p class="no-print"><a class="btn alt" href="{{ route('trips.download', [$trip, 'gpx']) }}">Download GPX</a>
     <a class="btn alt" href="{{ route('trips.download', [$trip, 'kml']) }}">Download KML</a>
     <button type="button" class="btn alt" onclick="window.print()">Print / Save as PDF</button>
     <span class="muted small">GPX opens in Gaia GPS, Organic Maps and bike computers; KML in Google My Maps and Google Earth, for offline use.</span></p>

  @foreach ($plan['days'] as $di => $day)
    @php $wx = $freshWx[$di]['days'][0] ?? null; @endphp
    <h2>Day {{ $day['day'] ?? $di + 1 }}@if (! empty($day['date'])) · {{ \Carbon\Carbon::parse($day['date'])->format('D, M j') }}@endif — {{ $day['title'] }}</h2>
    <div class="card" data-reveal>
      <div class="facts">
        @if (! empty($day['transit']))<span>🚶 {{ $hm((int) $day['transit']['walk_minutes']) }} walking @if ($day['transit']['transit_rides']) · 🚇 {{ $day['transit']['transit_rides'] }} transit {{ $day['transit']['transit_rides'] > 1 ? 'rides' : 'ride' }} ({{ $hm((int) $day['transit']['transit_minutes']) }})@endif {!! $badge($checks["d$di.transit"] ?? null) !!}</span>@endif
        @if (! empty($day['ride']))<span>🚲 {{ $day['ride']['miles'] }} mi ({{ $day['ride']['km'] }} km) · {{ $hm((int) $day['ride']['minutes']) }} riding · ⛰️ {{ number_format($day['ride']['climb_ft']) }} ft climbing {!! $badge($checks["d$di.ride"] ?? null) !!}</span>@endif
        @if (! empty($day['drive']))<span>🚗 {{ $day['drive']['miles'] }} mi · {{ $hm((int) $day['drive']['minutes']) }} driving {!! $badge($checks["d$di.drive"] ?? null) !!}</span>@endif
        @if ($wx)
          <span>☀️ {{ $wx['conditions'] ?? '' }} {{ isset($wx['high_f']) ? round($wx['high_f']).'° / '.round($wx['low_f']).'°F' : '' }}
            · sunrise {{ $wx['sunrise'] ?? '?' }}, sunset {{ $wx['sunset'] ?? '?' }}
            <span class="muted small">({{ $freshWx[$di]['kind'] }})</span></span>
        @elseif (! empty($day['weather']))
          <span>☀️ {{ $day['weather']['summary'] }} {!! $badge($checks["d$di.weather"] ?? null) !!}</span>
        @endif
        @isset($checks["d$di.timing"])<span>⏱ Timing {!! $badge($checks["d$di.timing"]) !!}</span>@endisset
        @isset($checks["d$di.fuel"])<span>⛽ Gas {!! $badge($checks["d$di.fuel"]) !!}</span>@endisset
      </div>
      @if (! empty($fuel[$di]['gaps']))
        <p class="note small">⛽ {{ $checks["d$di.fuel"]['reason'] ?? '' }}</p>
      @endif
      {{-- T-246: a day without a drive check (car-free, bike) must not break the page when its timing fails. --}}
      @php $dayFails = collect(["d$di.drive", "d$di.ride", "d$di.timing"])->filter(fn ($k) => ($checks[$k]['status'] ?? '') === 'fail')->map(fn ($k) => $checks[$k]['reason']); @endphp
      @if ($dayFails->isNotEmpty())
        <p class="error small">{{ $dayFails->implode(' ') }}</p>
      @endif

      @foreach ($day['stops'] as $si => $stop)
        @php $c = $checks["d$di.s$si"] ?? null; $lc = $checks["d$di.s$si.link"] ?? null; @endphp
        <div class="stop">
          <div class="time">{{ $stop['arrive'] ?? '' }}@if (! empty($stop['minutes']))<br><span class="small">{{ $hm((int) $stop['minutes']) }}</span>@endif</div>
          <div>
            <div class="kind">{{ str_replace('_', ' ', $stop['kind']) }}@if (! empty($stop['pick'])) · {{ $stop['pick'] }} pick @endif @if (! empty($stop['difficulty'])) · {{ $stop['difficulty'] }} @endif</div>
            <strong>@if (! empty($stop['url']))<a href="{{ $stop['url'] }}" target="_blank" rel="noopener">{{ $stop['name'] }}</a>@else{{ $stop['name'] }}@endif</strong>
            @if (! in_array($stop['kind'], ['start'], true)) {!! $badge($c) !!} @endif
            @if (isset($stop['cost_usd'])) <span class="muted small">${{ number_format($stop['cost_usd'], 2) }}</span>@endif
            @if (! empty($stop['details']))<div>{{ $stop['details'] }}</div>@endif
            @if (! in_array($stop['kind'], ['start'], true))<div class="why">{!! $why($c) !!}@if ($lc && $lc['status'] === 'fail') · <span class="error">{{ $lc['reason'] }}</span>@endif</div>@endif
          </div>
        </div>
      @endforeach

      @if (! empty($day['skip_if_short']))
        <p class="small"><strong>Short on time? Skip:</strong> {{ implode('; ', $day['skip_if_short']) }}</p>
      @endif
    </div>
  @endforeach

  @if (! empty($plan['budget']))
    <h2>Budget for {{ $trip->travelers }} {{ \Illuminate\Support\Str::plural('traveler', $trip->travelers) }}</h2>
    <div class="card" data-reveal>
      <table>
        <tr><th>Item</th><th class="num">Cheapest</th><th class="num">Popular</th><th></th></tr>
        @foreach ($plan['budget'] as $b)
          <tr><td>{{ $b['item'] }}</td>
            <td class="num">{{ isset($b['cheapest_usd']) ? '$'.number_format($b['cheapest_usd']) : '—' }}</td>
            <td class="num">{{ isset($b['popular_usd']) ? '$'.number_format($b['popular_usd']) : '—' }}</td>
            <td>@if (($b['basis'] ?? '') === 'estimate')<span class="badge unverified">Estimate</span>@else<span class="badge pass">From source</span>@endif</td></tr>
        @endforeach
        <tr><th>Total</th>
          <th class="num">${{ number_format(collect($plan['budget'])->sum(fn ($b) => $b['cheapest_usd'] ?? 0)) }}</th>
          <th class="num">${{ number_format(collect($plan['budget'])->sum(fn ($b) => $b['popular_usd'] ?? $b['cheapest_usd'] ?? 0)) }}</th><th></th></tr>
      </table>
    </div>
  @endif

  @php $bookLinks = \App\Planner\BookingLinks::forPlan($plan, $trip->start_date?->toDateString()); @endphp
  @if ($bookLinks !== [])
    <h2>Book it</h2>
    <div class="card" data-reveal>
      <ul>@foreach ($bookLinks as $l)<li><a href="{{ $l['url'] }}" target="_blank" rel="noopener sponsored">{{ $l['label'] }}</a></li>@endforeach</ul>
      <p class="muted small">These links search other sites; prices and availability are theirs, not checked by us.
        @if (\App\Planner\BookingLinks::affiliateActive()) Some are affiliate links: we may earn a commission at no cost to you. <a href="{{ route('about') }}#affiliate">More</a>@endif</p>
    </div>
  @endif

  @if (! empty($plan['tips']))
    <h2>Good to know</h2>
    <div class="card" data-reveal><ul>@foreach ($plan['tips'] as $t)<li>{{ $t['text'] }}</li>@endforeach</ul></div>
  @endif

  @if (! empty($plan['unverified']))
    <h2>Confirm before you go</h2>
    <div class="card note"><ul>@foreach ($plan['unverified'] as $u)<li>{{ $u }}</li>@endforeach</ul></div>
  @endif

  <h2>Sources</h2>
  <div class="card small">
    @foreach ($trip->evidence ?? [] as $id => $ev)
      @if ($ev['url'])<div>{{ $id }} · {{ str_replace('_', ' ', $ev['tool']) }} · <a href="{{ $ev['url'] }}" target="_blank" rel="noopener">{{ parse_url($ev['url'], PHP_URL_HOST) }}</a> <span class="muted">{{ \Carbon\Carbon::parse($ev['fetched_at'])->format('M j g:i A') }}</span></div>@endif
    @endforeach
    <p class="muted">Trail and road conditions change. Check park alerts and confirm with the park before you hike.</p>
  </div>

  @push('head')
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="">
  @endpush
  @push('scripts')
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
    <script>
      const days = {!! json_encode($mapDays, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!};
      const routes = @json((object) ($trip->routes ?? []));
      const colors = ['#efe4cd', '#5ee0a0', '#7fa8ff', '#ff7ac8', '#e8ff5c', '#5ce1ff', '#ff7a6b'];
      const map = L.map('map');
      L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 18, attribution: '&copy; OpenStreetMap contributors' }).addTo(map);
      const bounds = [];
      days.forEach((stops, i) => {
        const color = colors[i % colors.length];
        if (routes[i]) L.polyline(routes[i].map(([lon, lat]) => [lat, lon]), { color, weight: 4, opacity: .8 }).addTo(map).bindTooltip('Day ' + (i + 1));
        stops.forEach(s => {
          bounds.push([s.lat, s.lon]);
          L.circleMarker([s.lat, s.lon], { radius: 6, color, fillColor: '#0b0d0e', fillOpacity: 1, weight: 3 })
            .addTo(map).bindPopup('<strong>' + s.name.replace(/[<>&]/g, '') + '</strong><br>Day ' + (i + 1) + ' · ' + s.kind);
        });
      });
      if (bounds.length) map.fitBounds(bounds, { padding: [24, 24] }); else map.setView([39, -98], 4);
    </script>
  @endpush
@endif
@endsection
