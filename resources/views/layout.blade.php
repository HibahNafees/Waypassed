<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>@yield('title', 'Trip Planner')</title>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:opsz,wght@12..96,600;12..96,800&family=Space+Grotesk:wght@400;500;700&family=Space+Mono:wght@700&display=swap" rel="stylesheet">
@stack('head')
<style>
  /* Neo-brutalist look (T-216): thick ink outlines, flat loud colors, offset "sticker" shadows. */
  :root { --ink:#111; --paper:#fff8ec; --muted:#4a4744; --line:#111; --lime:#c8f560; --pink:#ff5ca8; --blue:#4d6bff; --yellow:#ffd84d; --red:#ff6b5e;
          --b:3px solid var(--ink); --sh:6px 6px 0 var(--ink); --sh-sm:3px 3px 0 var(--ink); --r:14px;
          --display:"Bricolage Grotesque", "Space Grotesk", system-ui, sans-serif; --mono:"Space Mono", ui-monospace, monospace; }
  * { box-sizing: border-box; }
  body { margin:0; font:17px/1.55 "Space Grotesk", system-ui, -apple-system, "Segoe UI", sans-serif; color:var(--ink); background:var(--paper);
         background-image: radial-gradient(rgba(17,17,17,.09) 1px, transparent 1px); background-size: 22px 22px; }
  html, body { overflow-x:clip; }
  ::selection { background:var(--lime); color:var(--ink); }
  header.top { background:var(--paper); border-bottom:var(--b); position:sticky; top:0; z-index:50; }
  header.top .wrap { display:flex; align-items:center; justify-content:space-between; gap:12px; padding:12px 20px; max-width:1200px; }
  header.top a { color:var(--ink); text-decoration:none; font-weight:700; }
  header.top .logo { white-space:nowrap; font-family:var(--display); font-size:1.5rem; font-weight:800; letter-spacing:-.02em; display:flex; align-items:center; gap:8px; }
  header.top .logo i { font-style:normal; display:inline-grid; place-items:center; width:34px; height:34px; background:var(--lime); border:var(--b); border-radius:10px; box-shadow:var(--sh-sm); transform:rotate(-8deg); font-size:1.1rem; }
  header.top nav { display:flex; gap:8px; }
  header.top nav a { white-space:nowrap; font-size:.95rem; padding:6px 12px; border:2px solid transparent; border-radius:99px; }
  header.top nav a:hover, header.top nav a[aria-current] { border-color:var(--ink); background:var(--yellow); }
  .wrap { max-width: 980px; margin: 0 auto; padding: 24px 20px; }
  h1, h2, .display { font-family:var(--display); letter-spacing:-.02em; }
  h1 { font-size:clamp(2rem, 4.5vw, 2.8rem); font-weight:800; line-height:1.05; margin:.3em 0 .4em; }
  h2 { font-size:1.6rem; font-weight:800; margin:1.6em 0 .6em; }
  .heading { text-align:center; margin:1.6em 0 .9em; font-size:clamp(1.5rem, 4vw, 2.1rem); line-height:1.7; font-weight:800; }
  .heading .word { display:inline-block; white-space:nowrap; margin:0 .3em; }
  .heading .word span { display:inline-block; min-width:1.35em; padding:0 .25em; margin:0 2px; border:var(--b); border-radius:10px; box-shadow:var(--sh-sm); background:var(--lime); text-transform:lowercase; line-height:1.35; }
  .heading .word span:nth-child(4n+2) { background:var(--pink); transform:rotate(4deg); }
  .heading .word span:nth-child(4n+3) { background:var(--yellow); transform:rotate(-3deg); }
  .heading .word span:nth-child(4n) { background:var(--blue); color:#fff; transform:rotate(3deg); }
  .heading .word span:nth-child(4n+1) { transform:rotate(-4deg); }
  .card { background:#fff; border:var(--b); border-radius:var(--r); box-shadow:var(--sh); padding:20px 22px; margin:18px 0; overflow-x:auto; }
  .muted { color:var(--muted); }
  .small { font-size:.88rem; }
  label { display:block; font-weight:700; margin:16px 0 6px; }
  textarea, input { width:100%; font:inherit; padding:12px 14px; border:var(--b); border-radius:12px; background:#fff; color:var(--ink); }
  textarea:focus, input:focus { outline:none; box-shadow:var(--sh-sm); background:#fffdf5; }
  textarea { min-height:140px; resize:vertical; }
  .row { display:flex; gap:16px; flex-wrap:wrap; } .row > div { flex:1 1 200px; }
  button, .btn { display:inline-block; background:var(--pink); color:var(--ink); border:var(--b); border-radius:12px; box-shadow:var(--sh-sm); padding:11px 22px; font:inherit; font-weight:700; cursor:pointer; text-decoration:none; transition:transform .12s, box-shadow .12s; }
  button:hover, .btn:hover { transform:translate(-2px,-2px); box-shadow:5px 5px 0 var(--ink); }
  button:active, .btn:active { transform:translate(3px,3px); box-shadow:0 0 0 var(--ink); }
  button:focus-visible, .btn:focus-visible, a:focus-visible { outline:3px solid var(--blue); outline-offset:3px; }
  .btn.alt { background:#fff; }
  .btn.lime, button.lime { background:var(--lime); }
  .examples button { background:#fff; font-weight:500; padding:7px 12px; margin:6px 8px 0 0; font-size:.9rem; border-width:2px; border-radius:99px; box-shadow:2px 2px 0 var(--ink); }
  .examples button:hover { background:var(--lime); }
  .error { color:#c0170c; font-weight:700; }
  .badge { display:inline-block; font-size:.75rem; font-weight:700; padding:1px 9px; border:2px solid var(--ink); border-radius:99px; white-space:nowrap; vertical-align:middle; color:var(--ink); }
  .badge.pass { background:var(--lime); } .badge.fail { background:var(--red); } .badge.unverified { background:var(--yellow); }
  .badge.pass::before { content:"✓ "; } .badge.fail::before { content:"✕ "; } .badge.unverified::before { content:"? "; }
  .stop { display:grid; grid-template-columns: 64px 1fr; gap:12px; padding:14px 0; border-top:2px dashed var(--ink); }
  .stop:first-child { border-top:0; }
  .time { font-variant-numeric: tabular-nums; font-weight:700; font-size:.92rem; padding-top:2px; }
  .kind, .badge, .mono { font-family:var(--mono); }
  .kind { display:inline-block; text-transform:uppercase; letter-spacing:.05em; font-size:.7rem; font-weight:700; background:var(--paper); border:2px solid var(--ink); border-radius:6px; padding:0 6px; margin-bottom:4px; }
  .why { font-size:.84rem; color:var(--muted); margin-top:4px; }
  .facts { display:flex; flex-wrap:wrap; gap:8px 18px; font-size:.92rem; margin:4px 0 6px; }
  #map { height: 420px; border-radius:var(--r); border:var(--b); box-shadow:var(--sh); }
  table { width:100%; border-collapse:collapse; } th, td { text-align:left; padding:9px 6px; border-bottom:2px solid var(--ink); vertical-align:top; }
  td.num, th.num { text-align:right; font-variant-numeric: tabular-nums; }
  .note { background:var(--yellow); border:var(--b); border-radius:var(--r); box-shadow:var(--sh-sm); padding:12px 16px; margin:14px 0; }
  .spinner { width:24px; height:24px; border:4px solid var(--ink); border-top-color:var(--pink); border-radius:50%; display:inline-block; animation:spin .9s linear infinite; vertical-align:middle; margin-right:10px; }
  @keyframes spin { to { transform: rotate(360deg); } }
  a { color: var(--ink); text-decoration-color: var(--pink); text-decoration-thickness: 3px; text-underline-offset: 3px; }
  a:hover { background:var(--lime); }
  footer.site { border-top:var(--b); background:var(--ink); color:#eee; font-size:.88rem; text-align:center; padding:22px 20px 30px; margin-top:40px; }
  footer.site a { color:#fff; } footer.site a:hover { background:none; color:var(--lime); }
  @media (max-width:560px) { header.top .wrap { padding:10px 14px; gap:6px; } header.top .logo { font-size:1.08rem; gap:6px; } header.top .logo i { width:26px; height:26px; font-size:.9rem; } header.top nav { gap:0; } header.top nav a { padding:4px 7px; font-size:.8rem; } .card { padding:16px; } }
  /* Effects (public/fx.js, T-217). Hidden-until-revealed only applies once the script has run. */
  .fx [data-reveal] { opacity:0; transform:translateY(28px) rotate(-1.5deg) scale(.97); transition:opacity .55s ease var(--d,0ms), transform .6s cubic-bezier(.34,1.56,.64,1) var(--d,0ms); }
  .fx [data-reveal].in { opacity:1; transform:none; }
  .bl { display:inline-block; animation:wave 3.2s cubic-bezier(.34,1.56,.64,1) infinite; animation-delay:calc(var(--i) * 70ms); }
  @keyframes wave { 0%, 60%, 100% { transform:translateY(0); } 12% { transform:translateY(-14%) rotate(-6deg); } 24% { transform:translateY(0) scale(1.06, .94); } }
  .jelly { animation:jelly .6s cubic-bezier(.34,1.56,.64,1) !important; }
  @keyframes jelly { 0% { scale:1 1; } 25% { scale:1.25 .75; } 45% { scale:.85 1.18; } 65% { scale:1.08 .94; } 100% { scale:1 1; } }
  .spark { position:fixed; z-index:999; pointer-events:none; font-size:20px; font-weight:800; -webkit-text-stroke:1px var(--ink); translate:-50% -50%; animation:spark .8s cubic-bezier(.2,.8,.3,1) forwards; }
  @keyframes spark { to { transform:translate(var(--x), var(--y)) rotate(180deg) scale(.4); opacity:0; } }
  [data-magnetic] { transition:translate .18s ease-out, transform .12s, box-shadow .12s; }
  [data-tilt] { transition:transform .25s ease-out; will-change:transform; }
  @media (prefers-reduced-motion: reduce) { *, *::before, *::after { animation-duration:.01ms !important; animation-iteration-count:1 !important; transition:none !important; } }
  @media print {
    body { background:#fff; font-size:12px; }
    header.top, footer.site, .no-print, .examples, .hero, .ticker { display:none !important; }
    .wrap { max-width:none; padding:0; }
    .card { border:0; box-shadow:none; padding:6px 0; margin:6px 0; }
    .stop, h2 { break-inside: avoid; page-break-inside: avoid; }
    h2 { break-after: avoid; }
    #map { height: 300px; break-inside: avoid; box-shadow:none; }
    a { color: inherit; text-decoration: none; }
    [data-reveal] { opacity:1 !important; transform:none !important; }
  }
</style>
</head>
<body>
<header class="top"><div class="wrap"><a class="logo" href="{{ route('trips.create') }}"><i aria-hidden="true">✦</i>trip planner</a><nav><a href="{{ route('trips.create') }}" @if (request()->routeIs('trips.create')) aria-current="page" @endif>plan</a><a href="{{ route('about') }}" @if (request()->routeIs('about')) aria-current="page" @endif>how it works</a><a href="{{ route('privacy') }}" @if (request()->routeIs('privacy')) aria-current="page" @endif>privacy</a></nav></div></header>
@yield('hero')
<main class="wrap">@yield('content')</main>
<footer class="site">Trail and road conditions change: confirm with the park before you go. <a href="{{ route('about') }}#safety">Safety</a> · <a href="{{ route('about') }}#affiliate">Booking links</a></footer>
<script src="/fx.js" defer></script>
@stack('scripts')
</body>
</html>
