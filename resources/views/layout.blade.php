<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="icon" href="/logo.svg?v={{ substr(md5_file(public_path('logo.svg')), 0, 8) }}" type="image/svg+xml"><link rel="alternate icon" href="/favicon.ico?v={{ substr(md5_file(public_path('favicon.ico')), 0, 8) }}"><link rel="apple-touch-icon" href="/apple-touch-icon.png?v={{ substr(md5_file(public_path('apple-touch-icon.png')), 0, 8) }}"><meta name="theme-color" content="#0b0d0e">
<meta property="og:image" content="{{ url('/logo-512.png') }}">
<title>@yield('title', 'Waypassed · trips that actually work')</title>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:opsz,wght@12..96,600;12..96,800&family=Space+Grotesk:wght@400;500;700&family=Space+Mono:wght@700&display=swap" rel="stylesheet">
@stack('head')
<style>
  /* Dark cinematic look (T-219): near-black, white type, one cream accent (T-253, was sunset), frosted glass. Nothing tilted. */
  :root { --bg:#0b0d0e; --bg2:#121517; --text:#f2f4f3; --muted:#a4aca9; --line:rgba(255,255,255,.13); --glass:rgba(255,255,255,.06);
          --accent:#efe4cd; --accent-ink:#17140e; --accent-fill:linear-gradient(120deg, #faf5e9 0%, #efe4cd 55%, #dfd1b4 100%); --pass:#5ee0a0; --fail:#ff7a6b; --unv:#ffc85c; --r:18px; --hh:64px;
          --display:"Bricolage Grotesque", "Space Grotesk", system-ui, sans-serif; --mono:"Space Mono", ui-monospace, monospace; }
  * { box-sizing: border-box; }
  html { color-scheme: dark; }
  html, body { overflow-x:clip; }
  body { margin:0; padding-top:var(--hh); font:17px/1.6 "Space Grotesk", system-ui, -apple-system, "Segoe UI", sans-serif; color:var(--text); background:var(--bg); }
  ::selection { background:var(--accent); color:var(--accent-ink); }
  header.top { position:fixed; inset:0 0 auto; height:var(--hh); z-index:50; background:rgba(11,13,14,.55); backdrop-filter:blur(14px) saturate(140%); -webkit-backdrop-filter:blur(14px) saturate(140%); border-bottom:1px solid var(--line); }
  header.top .wrap { display:flex; align-items:center; justify-content:space-between; gap:12px; height:100%; padding:0 24px; max-width:1240px; }
  header.top a { color:var(--text); text-decoration:none; }
  header.top .logo { white-space:nowrap; font-family:var(--display); font-size:1.35rem; font-weight:800; letter-spacing:-.02em; display:flex; align-items:center; gap:9px; }
  header.top .logo img { display:block; width:34px; height:34px; border-radius:9px; filter:drop-shadow(0 0 10px rgba(239,228,205,.22)); transition:transform .3s; } header.top .logo:hover img { transform:scale(1.08); }
  header.top nav { display:flex; gap:4px; }
  header.top nav a { white-space:nowrap; font-size:.93rem; padding:7px 14px; border-radius:99px; color:var(--muted); transition:color .2s, background .2s; }
  header.top nav a:hover { color:var(--text); background:var(--glass); }
  header.top nav a[aria-current] { color:var(--text); background:rgba(255,255,255,.1); }
  .wrap { max-width: 980px; margin: 0 auto; padding: 28px 20px; }
  h1, h2, h3, .display { font-family:var(--display); letter-spacing:-.025em; }
  h1 { font-size:clamp(2rem, 4.5vw, 3rem); font-weight:800; line-height:1.05; margin:.3em 0 .4em; }
  h2 { font-size:1.6rem; font-weight:800; margin:1.8em 0 .6em; }
  .heading { text-align:center; margin:1.4em 0 .5em; font-size:clamp(2rem, 5vw, 3.2rem); line-height:1.1; font-weight:800; }
  .heading .word { display:inline-block; white-space:nowrap; margin:0 .02em; }
  /* Decorative letter tiles: the real text sits beside them in .sr-only, so copying gives the words once (T-243). */
  .heading .tiles, [data-bouncy] .letters { -webkit-user-select:none; user-select:none; }
  .sr-only { position:absolute !important; width:1px; height:1px; padding:0; margin:-1px; overflow:hidden; clip:rect(0 0 0 0); clip-path:inset(50%); white-space:nowrap; border:0; }
  .heading .word span { display:inline-block; }
  .heading .word:last-child { color:var(--accent); text-shadow:0 0 28px rgba(239,228,205,.22); }
  .card { background:var(--glass); border:1px solid var(--line); border-radius:var(--r); padding:22px 24px; margin:18px 0; overflow-x:auto; backdrop-filter:blur(10px); -webkit-backdrop-filter:blur(10px); }
  .muted { color:var(--muted); }
  .small { font-size:.88rem; }
  label { display:block; font-weight:500; margin:16px 0 7px; }
  textarea, input { width:100%; font:inherit; padding:13px 15px; border:1px solid var(--line); border-radius:14px; background:rgba(0,0,0,.35); color:var(--text); transition:border-color .2s, box-shadow .2s; }
  textarea::placeholder, input::placeholder { color:#7d8582; }
  textarea:focus, input:focus { outline:none; border-color:var(--accent); box-shadow:0 0 0 4px rgba(239,228,205,.15); }
  textarea { min-height:140px; resize:vertical; }
  .row { display:flex; gap:16px; flex-wrap:wrap; } .row > div { flex:1 1 200px; }
  button, .btn { display:inline-block; background:var(--accent); background-image:var(--accent-fill); color:var(--accent-ink); border:1px solid transparent; border-radius:99px; padding:12px 24px; font:inherit; font-weight:700; cursor:pointer; text-decoration:none; transition:box-shadow .2s, background .2s, color .2s; }
  button:hover, .btn:hover { box-shadow:0 0 0 4px rgba(239,228,205,.18), 0 8px 30px rgba(239,228,205,.22); }
  button:focus-visible, .btn:focus-visible, a:focus-visible { outline:2px solid var(--accent); outline-offset:3px; }
  .btn.alt, button.alt { background:rgba(255,255,255,.08); color:var(--text); border-color:rgba(255,255,255,.22); backdrop-filter:blur(10px); -webkit-backdrop-filter:blur(10px); }
  .btn.alt:hover, button.alt:hover { background:rgba(255,255,255,.16); box-shadow:none; }
  .examples button { background:rgba(255,255,255,.05); color:var(--text); border:1px solid var(--line); font-weight:400; padding:7px 13px; margin:7px 8px 0 0; font-size:.88rem; }
  .examples button:hover { border-color:var(--accent); box-shadow:none; color:var(--accent); }
  .error { color:var(--fail); font-weight:700; }
  .badge { display:inline-block; font-family:var(--mono); font-size:.7rem; font-weight:700; padding:2px 9px; border-radius:99px; white-space:nowrap; vertical-align:middle; color:#0b0d0e; }
  .badge.pass { background:var(--pass); } .badge.fail { background:var(--fail); } .badge.unverified { background:var(--unv); }
  .badge.pass::before { content:"✓ "; } .badge.fail::before { content:"✕ "; } .badge.unverified::before { content:"? "; }
  .stop { display:grid; grid-template-columns: 64px 1fr; gap:12px; padding:14px 0; border-top:1px solid var(--line); }
  .stop:first-child { border-top:0; }
  .time { font-variant-numeric: tabular-nums; font-weight:700; font-size:.92rem; padding-top:2px; color:var(--accent); }
  .kind { display:inline-block; font-family:var(--mono); text-transform:uppercase; letter-spacing:.06em; font-size:.68rem; color:var(--muted); margin-bottom:3px; }
  .why { font-size:.84rem; color:var(--muted); margin-top:4px; }
  .facts { display:flex; flex-wrap:wrap; gap:8px 18px; font-size:.92rem; margin:4px 0 6px; color:var(--muted); }
  #map { height: 440px; border-radius:var(--r); border:1px solid var(--line); }
  #map { background:#1a1d1f; } #map .leaflet-tile-pane { filter:invert(1) hue-rotate(180deg) brightness(.85) contrast(.9) saturate(.6); }
  .leaflet-popup-content-wrapper, .leaflet-popup-tip { background:#15191b; color:var(--text); } .leaflet-bar a { background:#15191b; color:var(--text); border-color:var(--line); }
  table { width:100%; border-collapse:collapse; } th, td { text-align:left; padding:9px 6px; border-bottom:1px solid var(--line); vertical-align:top; }
  td.num, th.num { text-align:right; font-variant-numeric: tabular-nums; }
  .note { background:rgba(239,228,205,.08); border:1px solid rgba(239,228,205,.3); border-radius:var(--r); padding:14px 18px; margin:14px 0; }
  .spinner { width:24px; height:24px; border:3px solid var(--line); border-top-color:var(--accent); border-radius:50%; display:inline-block; animation:spin .9s linear infinite; vertical-align:middle; margin-right:10px; }
  @keyframes spin { to { transform: rotate(360deg); } }
  a { color: var(--accent); text-decoration-thickness: 1px; text-underline-offset: 3px; }
  a:hover { text-decoration-thickness: 2px; }
  footer.site { border-top:1px solid var(--line); color:var(--muted); font-size:.86rem; text-align:center; padding:28px 20px 36px; margin-top:40px; }
  .mono { font-family:var(--mono); }
  /* Effects (public/fx.js). Hidden-until-revealed only applies once the script has run. */
  .fx [data-reveal] { opacity:0; transform:translateY(26px); transition:opacity .7s ease var(--d,0ms), transform .8s cubic-bezier(.2,.8,.2,1) var(--d,0ms); }
  .fx [data-reveal].in { opacity:1; transform:none; }
  .bl { display:inline-block; }
  .jelly { animation:jelly .6s cubic-bezier(.34,1.56,.64,1) !important; }
  @keyframes jelly { 0% { scale:1 1; } 25% { scale:1.2 .8; } 45% { scale:.9 1.12; } 65% { scale:1.05 .96; } 100% { scale:1 1; } }
  .spark { position:fixed; z-index:999; pointer-events:none; font-size:16px; translate:-50% -50%; text-shadow:0 0 10px currentColor; animation:spark .8s cubic-bezier(.2,.8,.3,1) forwards; }
  @keyframes spark { to { transform:translate(var(--x), var(--y)) scale(.3); opacity:0; } }
  [data-magnetic] { transition:translate .2s ease-out, box-shadow .2s, background .2s, color .2s; }
  @media (max-width:560px) { :root { --hh:56px; } header.top .wrap { padding:0 14px; } header.top .logo { font-size:1.1rem; } header.top nav a { padding:6px 9px; font-size:.82rem; } .card { padding:18px; } }
  @media (prefers-reduced-motion: reduce) { *, *::before, *::after { animation-duration:.01ms !important; animation-iteration-count:1 !important; transition:none !important; } }
  @media print {
    :root { --text:#000; --muted:#444; --line:#ccc; --accent:#000; }
    html { color-scheme: light; }
    body { background:#fff; color:#000; font-size:12px; padding-top:0; }
    header.top, footer.site, .no-print, .examples, .hero, .ticker { display:none !important; }
    .wrap { max-width:none; padding:0; }
    .card { border:0; background:none; backdrop-filter:none; padding:6px 0; margin:6px 0; }
    .stop, h2 { break-inside: avoid; page-break-inside: avoid; }
    h2 { break-after: avoid; }
    #map { height: 300px; break-inside: avoid; }
    #map .leaflet-tile-pane { filter:none; }
    a { color: inherit; text-decoration: none; }
    .badge { border:1px solid #000; }
    [data-reveal] { opacity:1 !important; transform:none !important; }
  }
</style>
</head>
<body>
<header class="top"><div class="wrap"><a class="logo" href="{{ route('trips.create') }}"><img src="/logo.svg?v={{ substr(md5_file(public_path('logo.svg')), 0, 8) }}" alt="" width="34" height="34">waypassed</a><nav><a href="{{ route('trips.create') }}" @if (request()->routeIs('trips.create')) aria-current="page" @endif>plan</a><a href="{{ route('about') }}" @if (request()->routeIs('about')) aria-current="page" @endif>how it works</a><a href="{{ route('privacy') }}" @if (request()->routeIs('privacy')) aria-current="page" @endif>privacy</a></nav></div></header>
@yield('hero')
<main class="wrap">@yield('content')</main>
<footer class="site">Trail and road conditions change: confirm with the park before you go. <a href="{{ route('about') }}#safety">Safety</a> · <a href="{{ route('about') }}#affiliate">Booking links</a></footer>
<script src="/fx.js?v={{ substr(md5_file(public_path('fx.js')), 0, 8) }}" defer></script>
@stack('scripts')
</body>
</html>
