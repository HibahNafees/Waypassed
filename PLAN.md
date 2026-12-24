# PLAN — Waypassed (trip planner, Product A)

Product plan: `~/travel-site/docs/PRODUCT-PLAN.md` (devbox, kept local) (Product A).
Goal: one request in, one fact-checked plan out, with map downloads. Phases below.

## Status (2026-12-24)
- **Live:** https://waypassed.66-135-1-187.sslip.io at commit `8af8652` (T-249). 84/84 tests pass on main.
  Domain **waypassed.site** chosen; not bought yet (owner buys it later, ~$12/yr).
- **Phases:** 1 done · 2 done except two owner items · 3 done · 4 and 5 not started.
- **Open tickets:** T-248 and T-250 are fixed on main, waiting for the deploy.
- **Owner page:** https://waypassed.66-135-1-187.sslip.io/admin (Basic auth, user `admin`, password in vault row
  `waypassed-admin`, copied to the live `.env` as `ADMIN_PASSWORD`). Paid AI spend, plans this month, latest 25 plans.
  Budget figures appear nowhere on public pages (T-240).

## Decisions
- **Stack:** Laravel 13 + PHP 8.3, SQLite locally (TiDB/MySQL later), database queue.
- **Money (owner, 2026-12-08):** $0 except the Fire API, hard-capped at **$2.00 per calendar month**
  (1st to last day, America/New_York). Hosting stays on free/already-paid infra.
- **AI order (owner, 2026-12-08):** free Google Gemini 3.5 Flash (`gemini-3.5-flash`, reasoning minimal, vault `gemini`) first,
  free Gemini 3.5 Flash-Lite (`gemini-lite`, same key, own quota) second (owner, 2026-12-08: Lite left days thin), free Groq (`openai/gpt-oss-120b`,
  vault `groq`; 1,000 req/day but only 8,000 tokens/min, smaller than a 15-18k-token planning call, so small calls only) third, paid Fire last under the $2 cap (`app/Ai/ChatRouter.php`,
  `PLANNER_PROVIDERS`). Overloaded (5xx) or short 429: wait 5s/15s/Retry-After and retry (max 30s). Then a failing provider is skipped for a while (429: Retry-After or 1h for daily quota;
  5xx: 2 min; bad key: 1h). Free calls are logged in `fire_calls` at $0. Never attach billing to the free accounts.
  The form stays open while a free provider is up, even if the $2 is used.
- **Paid fallback AI:** `gpt-4o-mini` via the Fire gateway (`POST /v1/chat`, `app/Ai/FireClient.php`). Fire chat is
  text-only, so tools run over a JSON protocol: the model replies `{"calls":[...]}` or `{"plan":{...}}`.
- **Budget stages (owner, 2026-12-08):** $2/month until there is real attention + a paying user; then public launch at $10–20/month.
- **Spend cap (`app/Ai/FireBudget.php`, table `fire_calls`):** every call reserves its worst-case cost
  (all input + full max_tokens out, +25%) before sending; refused if month-to-date + in-flight + this
  would pass $2.00. Settled with Fire's `meta.price.usd`. Also $0.15 max per plan; the form closes when
  less than $0.15 is left, and reopens on the 1st. Env: `FIRE_MONTHLY_BUDGET_USD`, `FIRE_MAX_USD_PER_PLAN`.
- **Keys:** devbox vault (`fireapi`, `nps`); env `FIRE_API_KEY` / `NPS_API_KEY` override. NPS falls back to `DEMO_KEY`.
- **First trip type:** short national park trip. The prompt stays general so any trip type works;
  pieces with no data source yet (flights, hotel prices, cars, visas) are labeled unverified.
- **Data sources (all free):** NPS API (parks, hikes, alerts, fees, campgrounds), OSRM public server
  (drive times + route lines), Open-Meteo (forecast ≤15 days, else same dates last year as "typical"),
  Nominatim/OpenStreetMap (geocoding, restaurants, gas, lodging, opening hours).
  Places use Nominatim: `amenity=` for food/fuel, `q=[tourism=motel]`-style phrases for lodging, sights and shops (T-189).
  Overpass (unreachable on 2026-12-07, working since) is used only for gas stations along a route (T-234): box
  queries, 3 public servers, retries. NPS park boundaries keep "things to do" inside the park (T-235).
  OSRM table API orders parks (T-234). Nominatim reverse names the town of an unnamed gas station.
- **Design (owner, 2026-12-23):** dark cinematic, full-screen hero clips that crossfade every 6 s with 5 dots and
  ripple under the cursor (still when the cursor is still), sunset accent (pink #ff5f6d → orange #ff8a4c → gold
  #ffc35c), logo = a W drawn as a trail with a waypoint pin and a sparkle. Nothing tilted. Script/icon URLs carry a
  content hash so a deploy never mixes old JS with a new page (T-230).
- **Deploys (owner, 2026-12-23):** commit + push → `pending_review` ticket with a deploy plan → owner runs
  `pm approve T-n` → the travel-site agent runs the plan, verifies, closes the ticket and tells master.

## How a plan is made (T-188, 2026-12-08)
1. **Research** (`PlanBuilder`, 1-3 model calls, short prompt): the model asks for data in batches over a JSON
   protocol. Each `park_details` also fetches, in code, nearby restaurants/fuel/motels/hotels and the weather
   for the trip dates. The model sees compact `Digest`s; full results stay in the evidence log (S1, S2, ...).
2. **Compose** (usually 1 call): request + all digests in; plan out, each stop naming a `ref` from the data.
3. **Enrich** (`PlanEnricher`, code): refs become coordinates/ids/links/sources; each day's drive (OSRM),
   weather/sunrise/sunset (Open-Meteo) and feasible arrival times are filled in. Unknown refs or schema
   problems go back to the model for a repair round (max 4 compose rounds).
4. **Fact check** (`FactChecker`, code, cache bypassed): closures, hikes in season, places still in OSM and
   open on arrival, drive ±20%, timing, daylight, weather, links. One fix round, then re-check.
5. Page: badge + reason + source per item, Leaflet map, GPX/KML, print/PDF, "Book it" search links.
Offline run with a scripted model: 3 model calls, largest prompt ~12k chars; est. ~$0.005/plan on gpt-4o-mini.

## Phases (all $0 except Fire AI, capped at $2/month)
**Phase 1 — prototype** (done 2026-12-08)
- [x] Request in, fact-checked plan out, map + GPX/KML; Fire + $2 cap; T-188 cost cut; tests (19 passing)
- [x] T-187 (closed 2026-12-08, fixed by going free-first): Fire's EdenAI models (gpt-4o-mini) return 502 upstream ("Insufficient custom token balance"),
      re-checked 2026-12-08 22:00 UTC: still down. Not billed. Fire is a third-party gateway: we can't fix it.
  - [x] Fallback (2026-12-08): `PLANNER_FALLBACK_MODELS` (comma list). A refused model is skipped for
        `PLANNER_MODEL_DOWN_SECONDS` (600) and the next one is tried; every attempt stays under the $2 cap.
        Off by default. Candidate: `qwen-3-8-27b` (Venice, works; ~3x input / ~5x output price of gpt-4o-mini,
        so ~$0.02/plan instead of ~$0.005) — needs owner OK because it changes spend.
  - [x] Free providers first (2026-12-08): Gemini, then Groq, then Fire. Keys in vault; each verified with a tiny request 2026-12-08 ($0).
  - [x] 5 real test trips 2026-12-08, all on free Gemini, $0 (Fire off for the runs). 4 plans, 1 failure.
        Size per plan: 4-6 AI calls, 13k-90k input + 4k-12k output tokens. On paid gpt-4o-mini that would be
        ~$0.01-0.03/plan, more than the old ~$0.005 estimate: another reason to stay free-first.
        Gemini 3.5 Flash-Lite answered trips 2-5; trip 1 needed the 3.5 Flash backup (Lite overloaded).
  - [x] Plan quality (2026-12-08, all closed): T-194 late/too-long days, T-195 thin or mislabeled plans, T-196 failure
        reasons, T-197 keys invisible under config:cache (live). Checker now: trip length vs request, 2+ things to do
        per full day, wishes (walks/views/geysers...), stop kind vs OSM type, campgrounds, 21:30/22:30/8 h limits.
        Data: viewpoints/attractions/trailheads (+ geysers/waterfalls/... on request) fetched around each park.
        Reruns on Flash-Lite: Utah 0 fail, Yosemite weekend 0 fail, Yellowstone 0 fail (real geysers); 3-7 calls, $0.
  - Free Gemini 3.5 Flash quota is ~20 requests/day (~3 plans); then Flash-Lite answers (also free).
- [x] NPS key in the vault (slug `nps`), verified 2026-12-08: 1,000 requests/hour

**Phase 2 — free public beta** (done except the two owner items below)
- [x] Print / Save as PDF (print stylesheet), shareable plan link (already per-trip URL)
- [x] "Book it" links (lodging, flights, cars), affiliate-ready via Travelpayouts env ids (`config/booking.php`)
- [x] How it works / safety / affiliate disclosure page, privacy page, site footer
- [x] Per-visitor limits: 3 plans/hour, 5/day per IP (on top of the $2/month and $0.15/plan caps)
- [x] GitHub repo: https://github.com/HibahNafees/Waypassed (public). Product name: **Waypassed** (2026-12-23)
- [x] Deployed on devbox (T-191, T-198); live end-to-end tests pass. Process: see Decisions → Deploys.
      composer runs as the owner with --no-scripts (vendor/ is owner-owned), then package:discover + caches as
      www-data; `sudo systemctl restart waypassed-queue` after each deploy.
- [x] Redesign (T-219 … T-232): dark cinematic hero, crossfading clips (T-229/T-230), logo + favicon (T-225),
      sunset colors (T-232), accessible letter-tile headings (T-243)
- [x] Owner-only /admin page; budget removed from public pages (T-240)
- [ ] **Owner:** join Travelpayouts (free), then set TRAVELPAYOUTS_MARKER + program ids (vault row, copied to .env)
- [ ] **Owner:** buy **waypassed.site** (~$12/yr, later). Then: DNS A record → 66.135.1.187, nginx server_name,
      `certbot --nginx -d waypassed.site -d www.waypassed.site`, APP_URL, keep the sslip.io host redirecting to it.

**Phase 3 — more trip types** (free data only; done)
- [x] Road-trip mode (T-234, T-235): the traveler's own daily limit ("max 4 hours of driving a day", "250 miles a
      day") is read from the request, told to the model and enforced per day; each day over 60 mi gets the gas
      stations along its route and any stretch over 100 mi with no gas is shown as "fill up at X"; with 2+ parks the
      order is compared with the shortest (OSRM table) and a clearly longer one is sent back. Things to do around a
      park are kept inside its NPS boundary, and a detour check rejects same-named places on back roads.
      Live test 2026-12-24 (Arches/Zion/Bryce, max 5 h/day): 0 failed checks, $0.
- [x] City trips (T-238): `city_details` gathers a city's sights, museums, viewpoints, food, cafes, hotels and
      weather (OSM); geocoded hotels/restaurants keep their OSM ref and get the same checks; "no car" / transit /
      on-foot requests are car-free: walk (<=2 km) and transit estimates between stops, labeled as estimates, no
      drive limit or gas checks. Live test 2026-12-24 (San Francisco weekend without a car): 0 failed checks, $0.
      Not included: real transit timetables (no free US-wide source).
- [x] Camping (T-245): camping requests get the Recreation.gov (RIDB) campgrounds within 30 miles of each park, with
      reservable / first-come and a booking link; each one is re-checked. Open dates and free sites are not checked.
      Key: vault row `ridb`, env `RIDB_API_KEY`.
- [x] Bike mode (T-244): OpenRouteService routes (api.heigit.org) with distance, riding time and climbing; the traveler's
      own daily limits, or 6 h and 1,500 m; GPX/KML carry elevation. A car trip with one bike outing stays a car trip.
      Key: vault row `ors`, env `ORS_API_KEY` (2,000 requests/day).
      Climbing is measured on a smoothed height profile, not ORS's own ascent, which is far too high (T-247).
      Live test 2026-12-24 (3-day Zion bike + camping, max 40 mi and 2,000 ft a day): 0 failed checks, $0.
- Plan page no longer crashes on a day without a drive check (T-246).
- Stargazing and night-sky stops go after dark, last before the overnight stop; daylight ones fail the check (T-248).
- Sunrise/sunset use the clock of the trip's own date; Open-Meteo answers in today's UTC offset (T-250).
- Also fixed on the way: past seasons move to next year (T-237); "skip if short" shows names, not map ids.

**Phase 4 — only when someone would pay** (not started; owner decision, AI budget then $10-20/month)
- Accounts + saved trips, traveler profiles (passport country + expiry only) and visa checks (Travel Buddy free tier)
- Pro tier ($5/month): Stripe, unlimited plans, price-drop alerts, re-check a week before departure

**Phase 5 — booking platform for tour operators** (Product B, summer 2027)
- Not started.

## Next steps (in order)
1. **Owner:** approve the stargazing + sunset deploy (`pm approve`, see the open run ticket); the agent then deploys it.
2. **Owner, free:** join Travelpayouts so "Book it" links earn commission; give the marker id (vault, then `.env`).
3. **Owner, later (~$12/yr):** buy waypassed.site; then the agent sets up DNS, nginx, HTTPS and APP_URL (see Phase 2).
4. **Watch:** the free Gemini 3.5 Flash quota (~20 requests/day) runs out after ~3 plans, then Flash-Lite answers.
   Paid Fire spend this month: see /admin (cap $2.00).
5. **Phase 4** only when real users would pay (owner decision: raises the AI budget to $10-20/month).
