<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>@yield('title', 'Trip Planner')</title>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Nunito:wght@400;600;700;800&display=swap" rel="stylesheet">
@stack('head')
<style>
  :root { --ink:#1d2b2a; --muted:#5d6b69; --line:#dfe6e4; --bg:#f6f8f7; --brand:#a35f00; --orange:#ffa500; --dark:#333; --pass:#1f7a4d; --fail:#b3261e; --unv:#8a6200; }
  * { box-sizing: border-box; }
  body { margin:0; font:16px/1.55 Nunito, system-ui, -apple-system, "Segoe UI", sans-serif; color:var(--ink); background:var(--bg); }
  header.top { background:var(--dark); position:sticky; top:0; z-index:50; }
  header.top .wrap { display:flex; align-items:center; justify-content:space-between; gap:12px; padding:14px 20px; max-width:1200px; }
  header.top a { color:#fff; text-decoration:none; }
  header.top a:hover { color:var(--orange); }
  header.top .logo { font-size:1.45rem; font-weight:800; text-transform:uppercase; letter-spacing:.02em; }
  header.top .logo span { color:var(--orange); }
  header.top nav a { font-size:1rem; margin-left:18px; }
  .wrap { max-width: 980px; margin: 0 auto; padding: 24px 20px; }
  .heading { text-align:center; margin:1.4em 0 .8em; font-size:1.9rem; line-height:1.6; }
  .heading .word { display:inline-block; white-space:nowrap; margin:0 .25em; }
  .heading .word span { display:inline-block; background:rgba(255,165,0,.2); color:var(--brand); border-radius:6px; padding:0 .4em; margin:0 1px; text-transform:lowercase; }
  @media (max-width:560px) { .heading { font-size:1.5rem; } .heading .word span { padding:0 .3em; } }
  h1 { font-size:1.8rem; line-height:1.2; margin:.2em 0 .4em; }
  h2 { font-size:1.25rem; margin:1.6em 0 .6em; }
  .card { background:#fff; border:1px solid var(--line); border-radius:10px; padding:18px 20px; margin:14px 0; }
  .muted { color:var(--muted); }
  .small { font-size:.88rem; }
  label { display:block; font-weight:600; margin:14px 0 6px; }
  textarea:focus, input:focus { outline:2px solid var(--orange); outline-offset:1px; border-color:var(--orange); }
  textarea, input { width:100%; font:inherit; padding:10px 12px; border:1px solid #c9d3d0; border-radius:8px; background:#fff; }
  textarea { min-height:130px; resize:vertical; }
  .row { display:flex; gap:16px; flex-wrap:wrap; } .row > div { flex:1 1 200px; }
  button, .btn { display:inline-block; background:var(--orange); color:#fff; border:2px solid var(--orange); border-radius:6px; padding:10px 24px; font:inherit; font-weight:600; cursor:pointer; text-decoration:none; }
  button:hover, .btn:hover { background:rgba(255,165,0,.2); color:var(--brand); }
  .btn.alt { background:#fff; color:var(--brand); border:2px solid var(--orange); }
  .btn.alt:hover { background:rgba(255,165,0,.2); }
  @media (max-width:560px) { header.top .logo { font-size:1.15rem; } header.top nav a { margin-left:12px; font-size:.92rem; } }
  .examples button:hover { border-color:var(--orange); background:#fff7e8; }
  .examples button { background:#fff; color:var(--ink); border:1px solid var(--line); font-weight:400; padding:7px 11px; margin:4px 6px 0 0; font-size:.9rem; }
  .error { color:var(--fail); }
  .badge { display:inline-block; font-size:.76rem; font-weight:700; padding:2px 8px; border-radius:99px; white-space:nowrap; vertical-align:middle; }
  .badge.pass { background:#e3f3ea; color:var(--pass); } .badge.fail { background:#fbe5e3; color:var(--fail); } .badge.unverified { background:#fdf1d6; color:var(--unv); }
  .stop { display:grid; grid-template-columns: 64px 1fr; gap:12px; padding:12px 0; border-top:1px solid var(--line); }
  .stop:first-child { border-top:0; }
  .time { font-variant-numeric: tabular-nums; color:var(--muted); font-size:.92rem; padding-top:2px; }
  .kind { text-transform:uppercase; letter-spacing:.04em; font-size:.72rem; color:var(--muted); font-weight:700; }
  .why { font-size:.84rem; color:var(--muted); margin-top:4px; }
  .facts { display:flex; flex-wrap:wrap; gap:6px 18px; font-size:.92rem; color:var(--muted); margin:6px 0 4px; }
  #map { height: 420px; border-radius:10px; border:1px solid var(--line); }
  table { width:100%; border-collapse:collapse; } th, td { text-align:left; padding:8px 6px; border-bottom:1px solid var(--line); vertical-align:top; }
  td.num, th.num { text-align:right; font-variant-numeric: tabular-nums; }
  .note { background:#fff8e6; border:1px solid #f0dca8; border-radius:10px; padding:12px 16px; }
  .spinner { width:22px; height:22px; border:3px solid var(--line); border-top-color:var(--brand); border-radius:50%; display:inline-block; animation:spin 1s linear infinite; vertical-align:middle; margin-right:10px; }
  @keyframes spin { to { transform: rotate(360deg); } }
  a { color: var(--brand); }
  footer.site { color:var(--muted); font-size:.82rem; text-align:center; padding:10px 20px 30px; }
  @media print {
    body { background:#fff; font-size:12px; }
    header.top, footer.site, .no-print, .examples, .hero { display:none !important; }
    .wrap { max-width:none; padding:0; }
    .card { border:0; padding:6px 0; margin:6px 0; }
    .stop, h2 { break-inside: avoid; page-break-inside: avoid; }
    h2 { break-after: avoid; }
    #map { height: 300px; break-inside: avoid; }
    a { color: inherit; text-decoration: none; }
  }
</style>
</head>
<body>
<header class="top"><div class="wrap"><a class="logo" href="{{ route('trips.create') }}">Trip<span>Planner</span></a><nav><a href="{{ route('trips.create') }}">Plan</a><a href="{{ route('about') }}">How it works</a><a href="{{ route('privacy') }}">Privacy</a></nav></div></header>
@yield('hero')
<main class="wrap">@yield('content')</main>
<footer class="site">Trail and road conditions change: confirm with the park before you go. <a href="{{ route('about') }}#safety">Safety</a> · <a href="{{ route('about') }}#affiliate">Booking links</a></footer>
@stack('scripts')
</body>
</html>
