@extends('layout')

@push('head')
<style>
  .hero { position:relative; min-height:calc(100vh - 60px); min-height:calc(100svh - 60px); display:flex; align-items:center; justify-content:center; overflow:hidden; color:#fff; text-align:center; padding:60px 20px 90px; background:#222; }
  .hero video { position:absolute; inset:0; width:100%; height:100%; object-fit:cover; z-index:0; }
  .hero::after { content:""; position:absolute; inset:0; background:linear-gradient(rgba(0,0,0,.35), rgba(0,0,0,.55)); z-index:1; }
  .hero .content { position:relative; z-index:2; max-width:760px; }
  .hero h1 { font-size:clamp(2.1rem, 5.5vw, 3.8rem); font-weight:800; line-height:1.1; margin:0 0 .35em; text-shadow:0 2px 14px rgba(0,0,0,.35); }
  .hero p { font-size:clamp(1.05rem, 2.2vw, 1.35rem); margin:0 auto 1.4em; max-width:620px; text-shadow:0 1px 8px rgba(0,0,0,.4); }
  .hero .btn { font-size:1.1rem; padding:12px 34px; }
  .hero .btn:hover { color:#fff; background:rgba(255,165,0,.35); }
  .hero .controls { position:absolute; left:0; right:0; bottom:28px; z-index:2; display:flex; justify-content:center; gap:12px; }
  .hero .vid-btn { width:16px; height:16px; padding:0; margin:0; border-radius:50%; background:rgba(255,255,255,.7); border:0; cursor:pointer; }
  .hero .vid-btn.active, .hero .vid-btn:hover { background:var(--orange); }
  #plan { scroll-margin-top:70px; }
</style>
@endpush

@section('hero')
<section class="hero">
  <video id="hero-video" src="/videos/vid-5.mp4" poster="/videos/vid-5.jpg" autoplay muted loop playsinline preload="auto" aria-hidden="true"></video>
  <div class="content">
    <h1>Adventure is worthwhile</h1>
    <p>Describe any trip and get a day-by-day plan where every hike, drive, closure and forecast is checked against live sources.</p>
    <a href="#plan" class="btn">Plan my trip</a>
  </div>
  <div class="controls" role="group" aria-label="Background video">
    @foreach ([5, 2, 3, 1, 4] as $i => $v)
      <button type="button" class="vid-btn{{ $i === 0 ? ' active' : '' }}" data-src="/videos/vid-{{ $v }}.mp4" aria-label="Video {{ $i + 1 }}"></button>
    @endforeach
  </div>
</section>
@endsection

@push('scripts')
<script>
  (() => {
    const video = document.getElementById('hero-video');
    document.querySelectorAll('.hero .vid-btn').forEach(btn => btn.addEventListener('click', () => {
      document.querySelector('.hero .vid-btn.active')?.classList.remove('active');
      btn.classList.add('active');
      video.poster = btn.dataset.src.replace('.mp4', '.jpg');
      video.src = btn.dataset.src;
      video.play().catch(() => {});
    }));
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) video.pause();
    @if ($errors->any()) document.getElementById('plan').scrollIntoView(); @endif
  })();
</script>
@endpush

@section('content')
@include('partials.heading', ['text' => 'plan a trip', 'id' => 'plan'])
<p class="muted" style="text-align:center;max-width:720px;margin:0 auto">Hikes, closures, drive times, weather, food and gas come from live sources, and each item is re-checked before you see it. Anything that can't be checked is labeled.</p>

<form class="card" method="post" action="{{ route('trips.store') }}">
  @csrf
  <label for="request">Your trip</label>
  <textarea id="request" name="request" required minlength="15" maxlength="2000" placeholder="e.g. Utah's Mighty 5 national parks in 6 days from Las Vegas. Easy to moderate hikes, at least 2 hours in each park, cheap local food, max 4 hours of driving a day.">{{ old('request') }}</textarea>
  <div class="examples small">
    @foreach ([
      "Utah's Mighty 5 national parks in 6 days from Las Vegas. Easy to moderate hikes, 2+ hours in each park, cheap local food, max 4 hours driving a day.",
      "3 days in Acadia National Park from Boston. Sunrise on Cadillac Mountain, an easy coastal hike, lobster that isn't overpriced.",
      "Weekend road trip from Phoenix to the Grand Canyon South Rim and Sedona. Two easy hikes and a sunset viewpoint.",
    ] as $ex)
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
    <p style="margin-top:18px"><button type="submit">Plan my trip</button> <span class="muted small">Takes a few minutes: every item is looked up and checked.</span></p>
  @else
    <p class="error" style="margin-top:18px">{{ $closedMessage }}</p>
  @endif
  <p class="muted small">Plans use free AI services first. Paid backup AI this month: ${{ number_format($budget->monthlyLimit() - $budget->remaining(), 2) }} of ${{ number_format($budget->monthlyLimit(), 2) }} used.</p>
</form>

@if ($recent->isNotEmpty())
  @include('partials.heading', ['text' => 'recent plans'])
  @foreach ($recent as $t)
    <p><a href="{{ route('trips.show', $t) }}">{{ $t->plan['title'] ?? 'Trip' }}</a> <span class="muted small">{{ $t->created_at->diffForHumans() }}</span></p>
  @endforeach
@endif
@endsection
