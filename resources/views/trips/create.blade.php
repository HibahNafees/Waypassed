@extends('layout')
@section('content')
<h1>Describe any trip. Get a plan where every fact is checked.</h1>
<p class="muted">Hikes, closures, drive times, weather, food and gas come from live sources, and each item is re-checked before you see it. Anything that can't be checked is labeled.</p>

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
  @if ($budget->canStartPlan())
    <p style="margin-top:18px"><button type="submit">Plan my trip</button> <span class="muted small">Takes a few minutes: every item is looked up and checked.</span></p>
  @else
    <p class="error" style="margin-top:18px">This month's AI budget is used up. New plans open again on {{ $budget->nextReset()->toFormattedDateString() }}.</p>
  @endif
  <p class="muted small">AI budget this month: ${{ number_format($budget->monthlyLimit() - $budget->remaining(), 2) }} of ${{ number_format($budget->monthlyLimit(), 2) }} used.</p>
</form>

@if ($recent->isNotEmpty())
  <h2>Recent plans</h2>
  @foreach ($recent as $t)
    <p><a href="{{ route('trips.show', $t) }}">{{ $t->plan['title'] ?? 'Trip' }}</a> <span class="muted small">{{ $t->created_at->diffForHumans() }}</span></p>
  @endforeach
@endif
@endsection
