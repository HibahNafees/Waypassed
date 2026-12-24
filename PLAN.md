# PLAN — Trip Planner (Product A)

Product plan: `~/travel-site/docs/PRODUCT-PLAN.md` (devbox) (Product A).
Goal: one request in, one fact-checked plan out, with map downloads. Phases below.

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
  Overpass was unreachable from devbox on 2026-12-07, so places use Nominatim: `amenity=` for food/fuel,
  `q=[tourism=motel]`-style phrases for lodging, sights and shops (T-189).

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

**Phase 2 — free public beta**
- [x] Print / Save as PDF (print stylesheet), shareable plan link (already per-trip URL)
- [x] "Book it" links (lodging, flights, cars), affiliate-ready via Travelpayouts env ids (`config/booking.php`)
- [x] How it works / safety / affiliate disclosure page, privacy page, site footer
- [x] Per-visitor limits: 3 plans/hour, 5/day per IP (on top of the $2/month and $0.15/plan caps)
- [ ] Owner: join Travelpayouts (free), set TRAVELPAYOUTS_MARKER + program ids
- [x] GitHub repo: https://github.com/HibahNafees/Waypassed (public; Waypassed is the product name, 2026-12-23)
- [x] Deployed on devbox: https://waypassed.66-135-1-187.sslip.io (T-191, T-198). Live end-to-end test passed
      2026-12-08 ($0). Updates: commit+push, pending_review ticket, `pm approve`, then the travel-site agent deploys (owner asked, 2026-12-23) and tells master; composer runs as the
      owner with --no-scripts (vendor/ is owner-owned), then package:discover + caches as www-data;
      `sudo systemctl restart waypassed-queue` after each deploy. Script/icon URLs carry a content hash (T-230), so browsers never mix old JS with a new page.
- [x] Product name: Waypassed. [ ] Domain (optional, ~$12/yr; free sslip.io host until then)

**Phase 3 — more trip types** (free data only)
- [x] Road-trip mode (T-234): the traveler's own daily limit ("max 4 hours of driving a day", "250 miles a day") is read
      from the request, told to the model and enforced per day; each day over 60 mi gets the gas stations along its route
      (OSM via Overpass, box queries, 3 public servers with retries) and any stretch over 100 mi with no gas is shown as
      "fill up at X"; with 2+ parks the order is compared with the shortest (OSRM table) and a clearly longer one is sent back.
- Camping: Recreation.gov RIDB (free key) for campsites and booking windows
- Bike mode: OpenRouteService (free key) bike profile + elevation, GPX per day
- [x] City trips (T-238): `city_details` gathers a city's sights, museums, viewpoints, food, cafes, hotels and weather (OSM);
      geocoded hotels/restaurants keep their OSM ref and get the same checks; "no car"/transit/on-foot requests are car-free:
      walk (<=2 km) and transit estimates between stops, labeled as estimates, no drive limit or gas checks. Live-tested on
      "3 days in Chicago... no car" (local, free AI): 0 failed checks. Not yet: real transit timetables (no free US-wide source).

**Phase 4 — only when someone would pay** (then AI budget $10-20/month, owner decision)
- Accounts + saved trips, traveler profiles (passport country + expiry only) and visa checks (Travel Buddy free tier)
- Pro tier ($5/month): Stripe, unlimited plans, price-drop alerts, re-check a week before departure

**Phase 5 — booking platform for tour operators** (Product B, summer 2027)
