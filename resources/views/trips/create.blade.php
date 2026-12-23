@extends('layout')

@push('head')
<style>
  .hero { position:relative; isolation:isolate; max-width:1200px; margin:0 auto; padding:56px 20px 40px; display:grid; grid-template-columns: 1.05fr 1fr; gap:48px; align-items:center; }
  .hero .tag { display:inline-block; background:var(--lime); border:var(--b); border-radius:99px; box-shadow:var(--sh-sm); padding:4px 14px; font-weight:700; font-size:.9rem; transform:rotate(-2deg); }
  .hero h1 { font-size:clamp(2.7rem, 6.4vw, 5rem); line-height:.95; margin:.35em 0 .3em; }
  .hero h1 .hl { display:inline-block; background:var(--pink); border:var(--b); border-radius:14px; box-shadow:var(--sh-sm); padding:0 .18em .06em; transform:rotate(-2deg); }
  .hero h1 .ul { background:linear-gradient(transparent 62%, var(--yellow) 62%, var(--yellow) 92%, transparent 92%); }
  .hero .lead { font-size:clamp(1.05rem, 1.8vw, 1.22rem); max-width:520px; margin:0 0 1.4em; }
  .hero .ctas { display:flex; flex-wrap:wrap; gap:14px; align-items:center; }
  .hero .ctas .btn { font-size:1.08rem; padding:13px 26px; }
  .hero .perks { display:flex; flex-wrap:wrap; gap:8px 16px; margin-top:22px; font-weight:700; font-size:.92rem; }
  .vidcard { --rot:2deg; position:relative; border:var(--b); border-radius:20px; box-shadow:10px 10px 0 var(--ink); background:#fff; transform:rotate(var(--rot)); }
  /* Grainy color glow behind the hero (grainient-style) and floating doodles. */
  .hero .glow { position:absolute; z-index:-1; inset:-40px -20px 0 30%; pointer-events:none; filter:blur(48px); opacity:.55;
                background: radial-gradient(40% 45% at 30% 40%, var(--pink), transparent 70%), radial-gradient(35% 40% at 75% 60%, var(--lime), transparent 70%), radial-gradient(30% 35% at 60% 15%, var(--blue), transparent 70%);
                animation:drift 14s ease-in-out infinite alternate; }
  .hero .grain { position:absolute; z-index:-1; inset:0; pointer-events:none; opacity:.16; mix-blend-mode:multiply;
                 -webkit-mask-image:radial-gradient(60% 60% at 62% 45%, #000 30%, transparent 75%); mask-image:radial-gradient(60% 60% at 62% 45%, #000 30%, transparent 75%);
                 background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='160' height='160'%3E%3Cfilter id='n'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='.85' numOctaves='2' stitchTiles='stitch'/%3E%3CfeColorMatrix values='0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 .5 0'/%3E%3C/filter%3E%3Crect width='100%25' height='100%25' filter='url(%23n)'/%3E%3C/svg%3E"); }
  @keyframes drift { to { transform:translate(-30px, 20px) rotate(8deg) scale(1.08); } }
  .doodle { position:absolute; z-index:-1; font-size:2rem; font-weight:800; -webkit-text-stroke:2px var(--ink); pointer-events:none; animation:float 6s ease-in-out infinite; }
  .doodle.d1 { top:6%; left:47%; color:var(--yellow); } .doodle.d2 { bottom:10%; left:2%; color:var(--pink); animation-delay:-2s; font-size:2.6rem; } .doodle.d3 { top:58%; left:49%; color:var(--lime); animation-delay:-4s; }
  @keyframes float { 50% { transform:translateY(-14px) rotate(20deg); } }
  .hero h1 .hl .bl { animation-duration:3.6s; }
  .ticker:hover div { animation-play-state:paused; }
  .steps { display:grid; grid-template-columns:repeat(3, 1fr); gap:22px; margin:34px 0 6px; }
  .step { position:relative; background:#fff; border:var(--b); border-radius:var(--r); box-shadow:var(--sh); padding:26px 20px 18px; }
  .step:nth-child(1) { --c:var(--lime); } .step:nth-child(2) { --c:var(--pink); } .step:nth-child(3) { --c:var(--yellow); }
  .step b.n { position:absolute; top:-20px; left:16px; display:grid; place-items:center; width:42px; height:42px; background:var(--c); border:var(--b); border-radius:12px; box-shadow:var(--sh-sm); font-family:var(--mono); font-size:1.1rem; transform:rotate(-8deg); }
  .step h3 { font-family:var(--display); font-size:1.3rem; margin:6px 0 4px; letter-spacing:-.01em; }
  .step p { margin:0; font-size:.95rem; color:var(--muted); }
  @media (max-width:760px) { .steps { grid-template-columns:1fr; gap:30px; } }
  .vidcard .bar { display:flex; align-items:center; gap:7px; padding:9px 12px; border-bottom:var(--b); font-size:.85rem; font-weight:700; }
  .vidcard .bar b { width:13px; height:13px; border:2px solid var(--ink); border-radius:50%; background:var(--red); } .vidcard .bar b + b { background:var(--yellow); } .vidcard .bar b + b + b { background:var(--lime); }
  .vidcard .bar span { margin-left:6px; }
  .vidcard video { display:block; width:100%; aspect-ratio:16/10; object-fit:cover; background:#ddd; }
  .vidcard .clips { display:flex; flex-wrap:wrap; gap:8px; padding:12px; border-top:var(--b); }
  .vidcard .clips button { padding:5px 11px; font-size:.84rem; border-width:2px; border-radius:99px; box-shadow:2px 2px 0 var(--ink); background:#fff; font-weight:700; }
  .vidcard .clips button[aria-pressed="true"] { background:var(--lime); }
  .sticker { position:absolute; z-index:2; display:grid; place-items:center; text-align:center; font-family:var(--display); font-weight:800; line-height:1.05; border:var(--b); box-shadow:var(--sh-sm); }
  .sticker.round { top:-34px; right:-22px; width:112px; height:112px; border-radius:50%; background:var(--yellow); transform:rotate(12deg); font-size:1rem; animation:wobble 4s ease-in-out infinite; }
  .sticker.flat { top:38%; left:-30px; background:var(--blue); color:#fff; border-radius:10px; padding:6px 12px; transform:rotate(-7deg); font-size:.95rem; }
  @keyframes wobble { 50% { transform:rotate(-6deg) scale(1.05); } }
  .ticker { background:var(--ink); color:var(--lime); border-block:var(--b); overflow:hidden; white-space:nowrap; margin:10px 0 0; transform:rotate(-1deg); }
  .ticker div { display:inline-block; padding:12px 0; font-family:var(--display); font-weight:800; font-size:1.3rem; animation:tick 38s linear infinite; }
  .ticker span { margin:0 18px; } .ticker span:nth-child(even) { color:var(--pink); }
  @keyframes tick { to { transform:translateX(-50%); } }
  #plan { scroll-margin-top:80px; }
  .plan-intro { text-align:center; max-width:640px; margin:0 auto; font-size:1.05rem; }
  .recent a { font-weight:700; }
  @media (max-width:860px) {
    .hero { grid-template-columns:1fr; gap:44px; padding-top:36px; }
    .vidcard { --rot:1.5deg; margin:0 8px; }
    .doodle.d1, .doodle.d3 { display:none; }
    .sticker.round { width:88px; height:88px; font-size:.82rem; top:-30px; right:-10px; }
    .sticker.flat { left:-10px; top:30%; font-size:.85rem; }
  }
</style>
@endpush

@php
  $examples = [
      "Utah's Mighty 5 national parks in 6 days from Las Vegas. Easy to moderate hikes, 2+ hours in each park, cheap local food, max 4 hours driving a day.",
      "3 days in Acadia National Park from Boston. Sunrise on Cadillac Mountain, an easy coastal hike, lobster that isn't overpriced.",
      "Weekend road trip from Phoenix to the Grand Canyon South Rim and Sedona. Two easy hikes and a sunset viewpoint.",
  ];
  $clips = [['vid-5', '🌲 forest trail'], ['vid-2', '🏜️ dunes'], ['vid-3', '🍂 fall colors'], ['vid-1', '🌊 beach'], ['vid-4', '🌃 city nights']];
  $parks = ['zion', 'yosemite', 'grand canyon', 'acadia', 'yellowstone', 'arches', 'glacier', 'joshua tree', 'great smoky mtns', 'olympic', 'bryce canyon', 'rocky mountain'];
@endphp

@section('hero')
<section class="hero">
  <div class="glow" aria-hidden="true"></div><div class="grain" aria-hidden="true"></div>
  <span class="doodle d1" aria-hidden="true">★</span><span class="doodle d2" aria-hidden="true">✿</span><span class="doodle d3" aria-hidden="true">✦</span>
  <div>
    <span class="tag mono">✦ ai trip planner · fact-checked</span>
    <h1>trips that <span class="hl" data-bouncy>actually</span> <span class="ul">work.</span></h1>
    <p class="lead">Tell it your vibe in plain words. Get a day-by-day plan where every hike, drive, closure and forecast is checked against live sources. No made-up stops, no 11 pm hikes.</p>
    <div class="ctas">
      <a href="#plan" class="btn" data-magnetic>plan my trip →</a>
      <a href="{{ route('about') }}" class="btn alt" data-magnetic>how it works</a>
    </div>
    <div class="perks"><span>✓ free</span><span>✓ no sign-up</span><span>✓ GPX + KML maps</span></div>
  </div>
  <div class="vidcard" data-tilt>
    <div class="sticker round" aria-hidden="true">0 made-up<br>facts</div>
    <div class="sticker flat" aria-hidden="true">live-checked ✓</div>
    <div class="bar" aria-hidden="true"><b></b><b></b><b></b><span id="now-playing">now playing: {{ $clips[0][1] }}</span></div>
    <video id="hero-video" src="/videos/{{ $clips[0][0] }}.mp4" poster="/videos/{{ $clips[0][0] }}.jpg" autoplay muted loop playsinline preload="auto" aria-hidden="true"></video>
    <div class="clips" role="group" aria-label="Background video">
      @foreach ($clips as $i => [$file, $name])
        <button type="button" data-sparkle data-src="/videos/{{ $file }}" aria-pressed="{{ $i === 0 ? 'true' : 'false' }}">{{ $name }}</button>
      @endforeach
    </div>
  </div>
</section>
<div class="ticker" aria-hidden="true"><div>@foreach (array_merge($parks, $parks) as $p)<span>{{ $p }}</span><span>✦</span>@endforeach</div></div>
@endsection

@push('scripts')
<script>
  (() => {
    const video = document.getElementById('hero-video');
    const label = document.getElementById('now-playing');
    document.querySelectorAll('.vidcard .clips button').forEach(btn => btn.addEventListener('click', () => {
      document.querySelector('.vidcard .clips [aria-pressed="true"]')?.setAttribute('aria-pressed', 'false');
      btn.setAttribute('aria-pressed', 'true');
      label.textContent = 'now playing: ' + btn.textContent;
      video.poster = btn.dataset.src + '.jpg';
      video.src = btn.dataset.src + '.mp4';
      video.play().catch(() => {});
    }));
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) video.pause();
    @if ($errors->any()) document.getElementById('plan').scrollIntoView(); @endif
  })();
</script>
@endpush

@section('content')
@include('partials.heading', ['text' => 'plan a trip', 'id' => 'plan'])
<p class="plan-intro">Hikes, closures, drive times, weather, food and gas come from live sources, and each item is re-checked before you see it. Anything that can't be checked is labeled.</p>

<div class="steps">
  <div class="step" data-reveal><b class="n">01</b><h3>spill the vibe</h3><p>Where, how long, how hard you want to hike, what you want to eat. Plain words, no forms.</p></div>
  <div class="step" data-reveal><b class="n">02</b><h3>we check everything</h3><p>Hikes, closures, drives, weather and food come from live sources, then each one is re-checked.</p></div>
  <div class="step" data-reveal><b class="n">03</b><h3>grab your map</h3><p>Day-by-day plan with a ✓ on every checked item, plus GPX and KML files for offline maps.</p></div>
</div>

<form class="card" data-reveal method="post" action="{{ route('trips.store') }}">
  @csrf
  <label for="request">Your trip</label>
  <textarea id="request" name="request" data-typewriter="{{ json_encode($examples) }}" required minlength="15" maxlength="2000" placeholder="e.g. Utah's Mighty 5 national parks in 6 days from Las Vegas. Easy to moderate hikes, at least 2 hours in each park, cheap local food, max 4 hours of driving a day.">{{ old('request') }}</textarea>
  <div class="examples small">
    @foreach ($examples as $ex)
      <button type="button" onclick="document.getElementById('request').value=this.dataset.v" data-v="{{ $ex }}">{{ \Illuminate\Support\Str::limit($ex, 60) }}</button>
    @endforeach
  </div>
  <div class="row">
    <div><label for="start_date">Start date <span class="muted small">(optional; within 2 weeks gets a real forecast)</span></label>
      <input type="date" id="start_date" name="start_date" value="{{ old('start_date') }}" min="{{ now()->toDateString() }}"></div>
    <div><label for="travelers">Travelers</label>
      <input type="number" id="travelers" name="travelers" value="{{ old('travelers', 2) }}" min="1" max="20" required></div>
  </div>
  @if ($errors->any())<p class="error">{{ $errors->first() }}</p>@endif
  @if ($canPlan)
    <p style="margin-top:18px"><button type="submit" class="lime" data-magnetic data-sparkle>plan my trip →</button> <span class="muted small">Takes a few minutes: every item is looked up and checked.</span></p>
  @else
    <p class="error" style="margin-top:18px">{{ $closedMessage }}</p>
  @endif
  <p class="muted small">Plans use free AI services first. Paid backup AI this month: ${{ number_format($budget->monthlyLimit() - $budget->remaining(), 2) }} of ${{ number_format($budget->monthlyLimit(), 2) }} used.</p>
</form>

@if ($recent->isNotEmpty())
  @include('partials.heading', ['text' => 'recent plans'])
  <div class="card recent" data-reveal>
  @foreach ($recent as $t)
    <p><a href="{{ route('trips.show', $t) }}">{{ $t->plan['title'] ?? 'Trip' }}</a> <span class="muted small">{{ $t->created_at->diffForHumans() }}</span></p>
  @endforeach
  </div>
@endif
@endsection
