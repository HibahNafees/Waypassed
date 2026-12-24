{{-- Letter-tile heading, as on the Explore.Travel.Discover site. Each word stays on one line.
     T-243: the real text is in the heading (visually hidden) with real spaces, so screen readers, copy, find-in-page
     and search engines get "plan a trip", not "planatrip". The tiles are decoration, hidden from assistive tech. --}}
<h2 class="heading" @isset($id) id="{{ $id }}" @endisset><span class="sr-only">{{ $text }}</span><span class="tiles" aria-hidden="true">@foreach (explode(' ', $text) as $word)<span class="word">@foreach (mb_str_split($word) as $c)<span>{{ $c }}</span>@endforeach</span>{{ $loop->last ? '' : ' ' }}@endforeach</span></h2>
