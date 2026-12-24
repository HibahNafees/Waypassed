@extends('layout')
@section('title', 'Admin · Waypassed')
@push('head')<meta name="robots" content="noindex, nofollow">@endpush

@section('content')
<h1>Admin</h1>
<div class="card">
  <strong>Paid backup AI this month</strong>
  <p style="font-size:1.6rem;margin:.3em 0">${{ number_format($used, 2) }} <span class="muted small">of ${{ number_format($limit, 2) }} used · ${{ number_format(max(0, $limit - $used), 2) }} left</span></p>
  <p class="muted small">{{ $calls }} paid call(s) this month. Resets {{ $reset->toFormattedDateString() }}. New plans {{ $canPlan ? 'can' : 'cannot' }} use the paid backup right now. Free AI services are always tried first.</p>
</div>
<div class="card">
  <strong>Plans this month</strong>
  <p class="small">@forelse ($counts as $status => $n){{ $status }}: {{ $n }}@if (! $loop->last) · @endif @empty none yet @endforelse</p>
</div>
<div class="card">
  <strong>Latest 25 plans</strong>
  <table class="small" style="width:100%;border-collapse:collapse;margin-top:10px">
    <thead><tr style="text-align:left;white-space:nowrap"><th>When (UTC)</th><th>Status</th><th>Request</th><th>Paid AI</th></tr></thead>
    <tbody>
    @foreach ($trips as $t)
      <tr style="border-top:1px solid var(--line);vertical-align:top">
        <td style="padding:6px 8px 6px 0;white-space:nowrap">{{ $t->created_at->format('M j H:i') }}</td>
        <td style="padding:6px 8px 6px 0">{{ $t->status }}</td>
        <td style="padding:6px 8px 6px 0"><a href="{{ route('trips.show', $t) }}">{{ \Illuminate\Support\Str::limit($t->request, 90) }}</a>@if ($t->error)<div class="error">{{ \Illuminate\Support\Str::limit($t->error, 120) }}</div>@endif</td>
        <td style="padding:6px 0;white-space:nowrap">${{ number_format((float) ($t->usage['usd'] ?? 0), 4) }}</td>
      </tr>
    @endforeach
    </tbody>
  </table>
</div>
@endsection
