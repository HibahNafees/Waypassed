{{-- Letter-tile heading, as on the Explore.Travel.Discover site. Each word stays on one line. --}}
<h2 class="heading" @isset($id) id="{{ $id }}" @endisset aria-label="{{ $text }}">@foreach (explode(' ', $text) as $word)<span class="word" aria-hidden="true">@foreach (mb_str_split($word) as $c)<span>{{ $c }}</span>@endforeach</span>@endforeach</h2>
