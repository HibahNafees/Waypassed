@extends('layout')
@section('title', 'How it works · Waypassed')
@section('content')
<h1>How the planner works</h1>
<div class="card">
  <p>You describe a trip in plain words. An AI model picks what to look up and arranges the days, but it never supplies facts from memory: every hike, fee, alert, place, drive time and forecast comes from a live public source, and each stop links to it.</p>
  <ul>
    <li><strong>Parks, hikes, fees, alerts, campgrounds:</strong> U.S. National Park Service Data API</li>
    <li><strong>Restaurants, gas, lodging, opening hours:</strong> OpenStreetMap (Nominatim)</li>
    <li><strong>Driving distances and times:</strong> OSRM on OpenStreetMap roads</li>
    <li><strong>Bike routes, riding times and climbing:</strong> openrouteservice by HeiGIT, on OpenStreetMap roads and paths</li>
    <li><strong>Campgrounds outside the parks too (forests, lakes, BLM) and how to book them:</strong> Recreation.gov (RIDB)</li>
    <li><strong>Weather, sunrise and sunset:</strong> Open-Meteo</li>
  </ul>
  <p>After the plan is written, a separate checker (plain code, no AI) re-fetches every item: closures, opening hours at your arrival time, drive times, daylight, links. Road trips also get your own daily driving limit, the order the parks are visited in, and a warning wherever the route has a long stretch with no gas station. City trips without a car get walking and transit time estimates between stops, labeled as estimates rather than timetables. Bike trips get real bike routes with distance, riding time and climbing for each day, checked against your own daily limit (or 6 hours and 1,500 m / 4,900 ft of climbing), and the map download carries elevation for bike computers. Camping trips get campgrounds from Recreation.gov, with whether each one takes reservations. Each item shows <span class="badge pass">Checked</span>, <span class="badge unverified">Unverified</span> or <span class="badge fail">Failed check</span> with the reason.</p>
</div>
<h2 id="safety">Safety</h2>
<div class="card"><p>Trail, road and weather conditions change quickly. Read the current park alerts and confirm with the park before you hike or drive remote roads. Drive times are estimates without traffic or stops. Prices marked "Estimate" are rough guesses, not quotes.</p></div>
<h2 id="affiliate">Booking links</h2>
<div class="card"><p>Plans include links to search for lodging, flights and rental cars on other sites. We don't sell travel; you book directly with them.
  @if (\App\Planner\BookingLinks::affiliateActive()) Some of these are affiliate links: if you book through them we may earn a small commission, at no extra cost to you. This never changes which places the planner suggests. @else These links are not affiliate links today. @endif</p></div>
<p><a href="{{ route('privacy') }}">Privacy</a></p>
@endsection
