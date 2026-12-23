@extends('layout')

@push('head')
<style>
  /* Full-screen cinematic hero (T-219): the video covers the first screen and ripples under the cursor. */
  .hero { position:relative; isolation:isolate; height:100vh; height:100svh; min-height:560px; margin-top:calc(-1 * var(--hh)); overflow:hidden; background:#000 center/cover no-repeat; display:flex; align-items:flex-end; }
  .hero video, .hero .ripple-canvas { position:absolute; inset:0; width:100%; height:100%; object-fit:cover; z-index:-2; }
  .hero.rippling video { visibility:hidden; }
  .hero::after { content:""; position:absolute; inset:0; z-index:-1; pointer-events:none;
                 background:linear-gradient(180deg, rgba(11,13,14,.55) 0%, rgba(11,13,14,0) 22%, rgba(11,13,14,0) 45%, rgba(11,13,14,.82) 88%, var(--bg) 100%),
                            radial-gradient(70% 60% at 15% 85%, rgba(11,13,14,.55), transparent 70%); }
  .hero .inner { width:100%; max-width:1240px; margin:0 auto; padding:0 24px 96px; }
  .hero .tag { display:inline-flex; align-items:center; gap:8px; font-family:var(--mono); font-size:.78rem; letter-spacing:.04em; color:var(--text); background:rgba(255,255,255,.08); border:1px solid rgba(255,255,255,.18); border-radius:99px; padding:6px 14px; backdrop-filter:blur(10px); -webkit-backdrop-filter:blur(10px); }
  .hero .tag i { width:7px; height:7px; border-radius:50%; background:var(--accent); box-shadow:0 0 10px var(--accent); font-style:normal; animation:pulse 2s ease-in-out infinite; }
  @keyframes pulse { 50% { opacity:.35; } }
  .hero h1 { font-size:clamp(3rem, 9vw, 7.4rem); line-height:.92; letter-spacing:-.045em; margin:.22em 0 .22em; text-shadow:0 4px 40px rgba(0,0,0,.35); }
  .hero h1 .hl { display:inline-block; white-space:nowrap; color:var(--accent); text-shadow:0 0 40px rgba(255,138,76,.45); }
  /* Sunset across the word, letter by letter (each letter waves on its own, so no background-clip). */
  .hero h1 .hl .bl { color:var(--accent); color:color-mix(in oklab, #ffc35c calc(var(--i) * 14%), #ff5f6d); }
  .hero .lead { font-size:clamp(1.02rem, 1.7vw, 1.2rem); max-width:560px; margin:0 0 1.5em; color:rgba(242,244,243,.86); }
  .hero .ctas { display:flex; flex-wrap:wrap; gap:12px; }
  .hero .ctas .btn { font-size:1.04rem; padding:14px 28px; }
  /* Five dots: which clip is playing; the clips change on their own every few seconds (T-221). */
  .hero .dots { position:absolute; left:50%; bottom:20px; translate:-50% 0; display:flex; gap:0; z-index:1; }
  .hero .dots button { width:28px; height:28px; padding:0; border:0; border-radius:50%; background:none; display:grid; place-items:center; }
  .hero .dots button:hover { box-shadow:none; }
  .hero .dots button::before { content:""; width:12px; height:12px; border-radius:50%; background:rgba(255,255,255,.35); border:1px solid rgba(255,255,255,.55); transition:background .3s, box-shadow .3s, scale .3s; }
  .hero .dots button:hover::before { background:rgba(255,255,255,.7); }
  .hero .dots button[aria-current="true"]::before { background:var(--accent); border-color:var(--accent); box-shadow:0 0 12px rgba(255,138,76,.8); scale:1.25; }
  /* Two stacked clips crossfade straight into each other; the next one is already loaded and playing (T-229). */
  .hero video { opacity:0; transition:opacity 1.2s ease; }
  .hero video.on { opacity:1; }
  .hero .hint { position:absolute; top:calc(var(--hh) + 22px); right:24px; font-family:var(--mono); font-size:.72rem; color:rgba(242,244,243,.7); letter-spacing:.06em; }
  .hero .scroll { position:absolute; right:28px; bottom:24px; translate:-50% 0; width:22px; height:36px; border:1.5px solid rgba(255,255,255,.5); border-radius:12px; }
  .hero .scroll::after { content:""; position:absolute; left:50%; top:7px; width:3px; height:7px; margin-left:-1.5px; border-radius:2px; background:#fff; animation:scrolly 1.8s ease-in-out infinite; }
  @keyframes scrolly { 60% { transform:translateY(10px); opacity:0; } }
  .ticker { overflow:hidden; white-space:nowrap; border-block:1px solid var(--line); background:var(--bg2); }
  .ticker div { display:inline-block; padding:14px 0; font-family:var(--display); font-weight:600; font-size:1.05rem; color:var(--muted); animation:tick 46s linear infinite; }
  .ticker span { margin:0 22px; } .ticker span:nth-child(even) { color:var(--accent); }
  .ticker:hover div { animation-play-state:paused; }
  @keyframes tick { to { transform:translateX(-50%); } }
  #plan { scroll-margin-top:calc(var(--hh) + 16px); }
  .plan-intro { text-align:center; max-width:620px; margin:0 auto; color:var(--muted); }
  .steps { display:grid; grid-template-columns:repeat(3, 1fr); gap:16px; margin:36px 0 8px; }
  .step { background:var(--glass); border:1px solid var(--line); border-radius:var(--r); padding:22px 20px 20px; }
  .step b.n { display:block; font-family:var(--mono); font-size:.8rem; color:var(--accent); margin-bottom:10px; }
  .step h3 { font-size:1.25rem; margin:0 0 6px; }
  .step p { margin:0; font-size:.94rem; color:var(--muted); }
  .recent a { font-weight:500; }
  @media (max-width:820px) {
    .hero .inner { padding-bottom:84px; }
    .hero .scroll { display:none; }
    .hero .hint { display:none; }
    .steps { grid-template-columns:1fr; }
  }
</style>
@endpush

@php
  $examples = [
      "Utah's Mighty 5 national parks in 6 days from Las Vegas. Easy to moderate hikes, 2+ hours in each park, cheap local food, max 4 hours driving a day.",
      "3 days in Acadia National Park from Boston. Sunrise on Cadillac Mountain, an easy coastal hike, lobster that isn't overpriced.",
      "Weekend road trip from Phoenix to the Grand Canyon South Rim and Sedona. Two easy hikes and a sunset viewpoint.",
  ];
  $clips = [['vid-1', 'ocean'], ['vid-2', 'sand dunes'], ['vid-5', 'forest'], ['vid-3', 'fall colors'], ['vid-4', 'city at night']];
  $parks = ['zion', 'yosemite', 'grand canyon', 'acadia', 'yellowstone', 'arches', 'glacier', 'joshua tree', 'great smoky mtns', 'olympic', 'bryce canyon', 'rocky mountain'];
@endphp

@section('hero')
<section class="hero" data-ripple style="background-image:url('/videos/{{ $clips[0][0] }}.jpg')">
  <video class="on" src="/videos/{{ $clips[0][0] }}.mp4" poster="/videos/{{ $clips[0][0] }}.jpg" autoplay muted loop playsinline preload="auto" aria-hidden="true"></video>
  <video src="/videos/{{ $clips[1][0] }}.mp4" poster="/videos/{{ $clips[1][0] }}.jpg" muted loop playsinline preload="auto" aria-hidden="true"></video>
  <span class="hint" aria-hidden="true">move your cursor ✦</span>
  <div class="inner">
    <div>
      <span class="tag"><i></i>ai trip planner · live-checked</span>
      <h1>trips that <span class="hl" data-bouncy>actually</span> work.</h1>
      <p class="lead">Tell it your vibe in plain words. Get a day-by-day plan where every hike, drive, closure and forecast is checked against live sources. No made-up stops, no 11 pm hikes.</p>
      <div class="ctas">
        <a href="#plan" class="btn" data-magnetic>plan my trip →</a>
        <a href="{{ route('about') }}" class="btn alt" data-magnetic>how it works</a>
      </div>
    </div>
  </div>
  <div class="dots" role="group" aria-label="Background video">
    @foreach ($clips as $i => [$file, $name])
      <button type="button" data-src="/videos/{{ $file }}" aria-label="Video {{ $i + 1 }}: {{ $name }}" aria-current="{{ $i === 0 ? 'true' : 'false' }}"></button>
    @endforeach
  </div>
  <span class="scroll" aria-hidden="true"></span>
</section>
<div class="ticker" aria-hidden="true"><div>@foreach (array_merge($parks, $parks) as $p)<span>{{ $p }}</span><span>✦</span>@endforeach</div></div>
@endsection

@push('scripts')
<script>
  (() => {
    const hero = document.querySelector('.hero');
    const vids = [...hero.querySelectorAll('video')];
    const dots = [...document.querySelectorAll('.hero .dots button')];
    const still = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const EVERY = 6000; // ms per clip
    const FADE = 1200;  // crossfade length, matches the CSS and hero-ripple.js
    let current = 0, timer, active = 0, token = 0;
    // autoplay off before reloading, or the hidden clip would start playing in the background.
    const load = (v, src) => { v.autoplay = false; if (!v.src.endsWith(src + '.mp4')) { v.poster = src + '.jpg'; v.src = src + '.mp4'; v.load(); } };
    // Crossfade: start the hidden clip from the top, wait for its first frame, then fade it in over the playing one.
    // Once the fade is over, the old element quietly loads the clip after that, so the next switch is instant too.
    const show = (i) => {
      current = (i + dots.length) % dots.length;
      dots.forEach((d, j) => d.setAttribute('aria-current', j === current ? 'true' : 'false'));
      const src = dots[current].dataset.src, inc = vids[1 - active], out = vids[active], my = ++token;
      load(inc, src);
      if (inc.currentTime > 0) { try { inc.currentTime = 0; } catch {} } // rewinding briefly unloads the frame, so only when needed
      if (!still) inc.play().catch(() => {});
      let done = false;
      const swap = () => {
        if (done || my !== token) return; done = true;
        active = 1 - active;
        inc.classList.add('on'); out.classList.remove('on');
        hero.style.backgroundImage = `url('${src}.jpg')`;
        setTimeout(() => { if (my !== token) return; out.pause(); load(out, dots[(current + 1) % dots.length].dataset.src); }, FADE + 50);
      };
      if (inc.readyState >= 2) swap();
      else { ['loadeddata', 'seeked', 'playing'].forEach(ev => inc.addEventListener(ev, swap, { once: true })); setTimeout(swap, 2500); } // slow clip: fade to its poster
    };
    const schedule = () => { clearInterval(timer); if (!still) timer = setInterval(() => { if (!document.hidden) show(current + 1); }, EVERY); };
    dots.forEach((d, i) => d.addEventListener('click', () => { show(i); schedule(); }));
    schedule();
    @if ($errors->any()) document.getElementById('plan').scrollIntoView(); @endif
  })();
</script>
<script src="/hero-ripple.js?v={{ substr(md5_file(public_path('hero-ripple.js')), 0, 8) }}" defer></script>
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
    <p style="margin-top:18px"><button type="submit" data-magnetic data-sparkle>plan my trip →</button> <span class="muted small">Takes a few minutes: every item is looked up and checked.</span></p>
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
