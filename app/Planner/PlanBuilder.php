<?php

namespace App\Planner;

use App\Ai\ChatClient;
use App\Ai\ChatRouter;

/**
 * Builds a plan in two short stages, so a small, cheap model can do it (T-188):
 *
 * 1. RESEARCH (1-3 calls, small prompt): the model asks for data in batches. Code adds the
 *    obvious follow-ups itself: every park_details also fetches nearby food, fuel and lodging,
 *    plus the weather for the trip dates. The model sees short digests, not raw results.
 * 2. COMPOSE (usually 1 call): the model gets the request and all digests and writes the plan,
 *    naming each stop by its ref. PlanEnricher (code) fills coordinates, links, drive times,
 *    weather and feasible arrival times from the data. Problems go back for a repair round.
 *
 * Fire's chat endpoint is text-only, so both stages use a small JSON protocol.
 * Fact-check failures go back into the compose conversation (fix()).
 */
class PlanBuilder
{
    private const MAX_CALLS_PER_TURN = 12;

    private const AUTO_PLACES = [['restaurant', 25], ['fuel', 30], ['motel', 30], ['hotel', 30],
        // Things to do (T-195): parks are big, so search wider. Without these, models filled days with lodges and stores.
        ['viewpoint', 45], ['attraction', 45], ['trailhead', 40]];

    /** Fetched around parks only when the request asks for them (T-195). */
    private const WISH_PLACES = ['geyser' => 'geyser', 'waterfall' => 'waterfall', 'hot spring' => 'hot_spring',
        'beach' => 'beach', 'peak' => 'peak', 'summit' => 'peak'];

    private string $request = '';

    private const RESEARCH = <<<'TXT'
    You gather data for a trip planner. You do NOT write the plan now: ask for the data needed to plan the trip well.

    TOOLS
    - geocode {"query"}: coordinates of the start city, airports, towns, landmarks (anywhere in the world).
    - search_parks {"query"?, "state_code"?}: find US National Park Service sites and their park codes.
    - park_details {"park_code"}: official hikes and things to do, fees, hours, campgrounds and CURRENT alerts.
      It also returns nearby restaurants, gas and lodging, and the weather for the trip dates, so don't ask for those separately for the same park.
    - city_details {"query"}: a city or town to spend time in (anywhere): its location plus nearby sights, museums, viewpoints,
      restaurants, cafes and hotels, and the weather for the trip dates. Call it for every city where the traveler spends a day or a night.
    - nearby_places {"lat","lon","kind","radius_km"?}: kind is one of: restaurant, fast_food, cafe, fuel, ev_charging, hotel, motel, campground, viewpoint, attraction, museum, supermarket, trailhead, geyser, waterfall, hot_spring, peak, beach.
      park_details already brings nearby viewpoints, attractions, trailheads, food, gas and lodging; ask nearby_places for anything else.
    - drive_time {"points": [{"lat","lon"}, ...]}: driving time between points, in order.
    - bike_route {"points": [{"lat","lon"}, ...], "profile"?}: bike distance, riding time and climbing between points. Bike trips use it instead of drive_time.
    - campgrounds {"lat","lon","radius_miles"?}: Recreation.gov campgrounds (parks, forests, lakes) near a point, and whether they take reservations.
      For camping trips code already fetches them around each park in park_details.
    - weather {"lat","lon","start_date","end_date"}: forecast up to 15 days ahead, otherwise typical weather.
    If you already know a park code (e.g. zion, brca, arch, cany, care, grca, yose, acad, yell), call park_details directly.

    Reply with exactly ONE JSON object and nothing else.
    First reply: {"trip": {"days": <number of days>, "start_date": "YYYY-MM-DD" or null}, "calls": [{"tool": "...", "input": {...}}, ...]}
    Ask for everything you can in ONE reply (up to 12 calls). Usually one or two replies are enough.
    When you have enough data to plan (start point located, parks or cities detailed, food/gas/lodging near where the traveler sleeps): {"ready": true}
    TXT;

    private const COMPOSE = <<<'TXT'
    You write the day-by-day plan for a trip planner, using ONLY the DATA given (tool results with source ids S1, S2, ...).
    Rules:
    - Every stop names a `ref` copied exactly from the DATA: a geocode ref (like "S1#0"), a park code (like "zion"), a things_to_do ref (a long id), a campground ref (like "camp:zion:0" or "rec:272266"), or a place ref from nearby places (like "N12345" or "W678").
      Never invent a place. Coordinates, links, drive times and weather are filled in by code from your refs: don't write them.
    - Follow the traveler's wishes: time per stop, hike difficulty, driving limits, food style, budget.
    - Keep the same lodging for all nights in one place unless the traveler asks to move; a day that stays in town starts at last night's lodging.
    - Car-free trips (no car, transit, on foot): keep each day's stops close together, a walk or one transit ride apart; code
      estimates walking and transit times between stops and labels them as estimates. City stops come from city_details places.
    - Bike trips: every leg is ridden. Keep each day within the riding limit in the context (time, distance and climbing); pick stops
      close together on the way, and end every day at lodging or a campground. Code works out bike routes with climbing
      (OpenRouteService); don't add fuel stops or drive times.
    - Camping trips: overnight stops are campgrounds from the DATA (camp: or rec: refs). Say in details whether it takes reservations.
    - Road trips: split long drives across days to stay under the driving limit, and before a long empty stretch (remote desert or
      mountain roads) add a fuel stop from nearby_places. Code warns the traveler about any stretch over 100 miles with no gas.
    - Never schedule a trail, road or area that an alert says is closed; put important alert cautions in tips, citing the park's source id.
    - Each day: start point first, then stops in visiting order, then the overnight stop (lodging or campground). Day 1 starts at the trip's start point.
    - `arrive` is the planned time (HH:MM); for the first stop it is the departure time. Code moves times later if the drive needs it.
    - Stargazing and night-sky stops happen after dark: the last stop before the overnight stop, never in daytime. They are the exception to the
      sunset and late-stop rules below (start by 23:30, overnight stop by 00:30).
    - Give `minutes` for each stop. Food and lodging: where useful, give a "cheapest" and a "popular" pick.
    - Flights, hotel prices, rental cars, permits you can't confirm from the DATA: list them in `unverified` and mention them in `scope_note`. Never state such facts as true.
    - Budget lines: basis "sourced" only when the price is in the DATA (cite its source id, e.g. a park fee); otherwise basis "estimate".
    - If the request is too big for one trip, say so in scope_note, plan the first sensible part, and suggest how to split the rest.
    - The plan is checked by code, which rejects: a different number of days than the traveler asked for ("weekend" = 2 days);
      a full day (not a long travel day at the start or end) with fewer than 2 hikes, viewpoints, sights or parks, so a day titled
      "Geysers" must include geyser stops; outdoor stops ending after sunset (in the weather DATA); any stop after 21:30; reaching the
      overnight stop after 22:30; more driving in one day than the traveler's limit (8 hours when they give none); on bike trips, more riding or
      climbing in one day than the limit (6 hours and 1,500 m / 4,900 ft when they give none); parks visited in a
      roundabout order (code compares it with the shortest order between the trip's start and end: visit them in route order); a wish in the request (walks, views, geysers, wildlife...) with
      no stop for it: walks need a hike stop, views a viewpoint stop, other wishes a thing to do whose name or details names it.
      Lodges, villages, stores and parking lots are not things to do. Too many places for the days? Drop places, and say so in scope_note.

    Reply with exactly ONE JSON object and nothing else. Keep text fields short.
    {"plan": {
      "title": "...", "summary": "2-3 sentences", "scope_note": "...",
      "days": [{"day": 1, "title": "...", "stops": [
        {"ref": "...", "name": "...", "kind": "start|airport|park|hike|viewpoint|sight|restaurant|fuel|ev_charging|lodging|campground|other",
         "arrive": "HH:MM", "minutes": 60, "details": "what to do / why it fits", "difficulty": "easy|moderate|strenuous (hikes only)",
         "pick": "cheapest|popular (food/lodging only)", "cost_usd": 0}
      ], "skip_if_short": ["..."]}],
      "budget": [{"item": "...", "cheapest_usd": 0, "popular_usd": 0, "basis": "sourced|estimate", "sources": ["S3"]}],
      "tips": [{"text": "...", "sources": ["S3"]}],
      "unverified": ["..."]
    }}
    If you truly need more data first, reply {"calls": [...]} using the same tools as listed in the DATA (geocode, city_details, nearby_places, park_details, drive_time, weather), then write the plan.
    TXT;

    /** @var list<array{role: string, content: string}> */
    private array $compose = [];

    private array $usage = ['input' => 0, 'output' => 0, 'requests' => 0, 'usd' => 0.0];

    private ChatClient $client;

    private ?string $startDate = null;

    private ?int $days = null;

    /** Season the model picked when the traveler gave no date: only used for typical weather. */
    private ?string $weatherStart = null;

    public function __construct(private ToolBox $tools, ?ChatClient $client = null, private ?int $tripId = null)
    {
        $this->client = $client ?? new ChatRouter;
    }

    /** First build. Returns the accepted plan. */
    public function build(string $request, ?string $startDate, int $travelers, ?callable $onProgress = null): array
    {
        $this->request = $request;
        $this->startDate = $startDate;
        $context = 'Today is '.now()->toDateString().'. Travelers: '.$travelers.'.'
            .($startDate ? " Trip starts on $startDate." : ' No start date given: pick a sensible season and say which in the summary.');
        // T-234: spell out the traveler's own driving limit, so the plan is written to it rather than fixed later.
        if (RoadTrip::bike($request)) {
            // T-244: bike trip: say so, with the riding limit, instead of a driving limit.
            $b = self::bikeLimitsFor($request);
            $context .= ' Travel mode: bicycle ('.str_replace('cycling-', '', RoadTrip::bikeProfile($request)).' bike). Riding limit per day: at most '
                .self::hm($b['minutes']).' of riding'.($b['km'] ? ', '.round($b['km']).' km ('.round($b['km'] / 1.609344).' mi)' : '')
                .' and '.$b['climb_m'].' m ('.round($b['climb_m'] * 3.28084).' ft) of climbing.';
            $limits = ['minutes' => null, 'miles' => null];
        } else {
            $limits = RoadTrip::limits($request);
        }
        $context .= ($limits['minutes'] ? ' Driving limit: at most '.intdiv($limits['minutes'], 60).' h'.($limits['minutes'] % 60 ? ' '.($limits['minutes'] % 60).' min' : '').' per day.' : '')
            .($limits['miles'] ? " Driving limit: at most {$limits['miles']} miles per day." : '');

        $this->research("$context\n\nTrip request:\n$request", $onProgress);

        $onProgress && $onProgress('Writing the plan');
        $data = array_map(fn ($id, $e) => Digest::of($id, $e['tool'], $e['data'], $e['input'], $this->tripYears()), array_keys($this->tools->evidence), $this->tools->evidence);
        if ($this->startDate === null && $this->weatherStart !== null) {
            $context .= ' Season used for the weather DATA: '.(new \DateTimeImmutable($this->weatherStart))->format('F Y').'. If the summary names a month, use this one and this year.';
        }
        $this->compose = [['role' => 'user', 'content' => "$context\n\nTrip request:\n$request\n\nDATA:\n".self::json($data)]];

        return $this->composeUntilAccepted($onProgress);
    }

    /** Send fact-check failures back and get a corrected plan. */
    public function fix(array $failures, ?callable $onProgress = null): array
    {
        $this->tools->submittedPlan = null;
        $this->compose[] = ['role' => 'user', 'content' => "The fact checker re-checked the plan against live sources. These items failed:\n- "
            .implode("\n- ", $failures)
            ."\n\nReplace or correct each one with another ref from the DATA (or ask for more data with {\"calls\": [...]}), keep everything else, and reply with the full corrected {\"plan\": ...}."];

        return $this->composeUntilAccepted($onProgress);
    }

    public function usage(): array
    {
        return $this->usage;
    }

    // ------------------------------------------------------------- research

    private function research(string $request, ?callable $onProgress): void
    {
        $messages = [['role' => 'user', 'content' => $request]];
        $rounds = (int) config('planner.max_research_rounds', 3);
        for ($round = 0; $round < $rounds; $round++) {
            $msg = $this->ask(self::RESEARCH, $messages, 1500);
            if ($msg === null) {
                $messages[] = ['role' => 'user', 'content' => 'Reply with exactly one JSON object: {"calls": [...]} or {"ready": true}.'];

                continue;
            }
            if (is_array($msg['trip'] ?? null)) {
                $this->days ??= isset($msg['trip']['days']) && is_numeric($msg['trip']['days']) ? max(1, min(16, (int) $msg['trip']['days'])) : null;
                $d = $msg['trip']['start_date'] ?? null;
                if ($this->startDate === null && is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
                    // T-237: a season in the past ("May 2026" asked in December 2026) moves to its next occurrence.
                    $when = new \DateTimeImmutable($d);
                    for ($i = 0; $i < 3 && $when->format('Y-m-d') < now()->toDateString(); $i++) {
                        $when = $when->modify('+1 year');
                    }
                    $this->weatherStart ??= $when->format('Y-m-d');
                }
            }
            $calls = is_array($msg['calls'] ?? null) ? array_values($msg['calls']) : [];
            $results = $calls === [] ? [] : $this->runCalls($calls, $onProgress);
            if ($calls === [] || ! empty($msg['ready'])) {
                return;
            }
            $messages[] = ['role' => 'user', 'content' => "Results:\n".self::json($results)."\n\nAsk for anything still missing in one reply, or reply {\"ready\": true}."];
        }
    }

    /** Run a batch of tool calls (plus automatic follow-ups) and return their digests. */
    private function runCalls(array $calls, ?callable $onProgress): array
    {
        $results = [];
        foreach (array_slice($calls, 0, self::MAX_CALLS_PER_TURN) as $call) {
            $name = is_array($call) ? (string) ($call['tool'] ?? '') : '';
            $input = is_array($call['input'] ?? null) ? $call['input'] : [];
            $onProgress && $onProgress(self::describe($name, $input));
            $r = $this->tools->call($name, $input);
            if ($r['error'] !== null) {
                $results[] = ['tool' => $name, 'input' => $input, 'error' => $r['error']];

                continue;
            }
            $results[] = Digest::of($r['id'], $name, $r['data'], $input, $this->tripYears());
            if ($name === 'park_details') {
                array_push($results, ...$this->parkFollowUps($r['data'], $onProgress));
            } elseif ($name === 'city_details' && isset($r['data'][0])) {
                array_push($results, ...$this->cityFollowUps($r['data'][0], $onProgress));
            }
        }

        return $results;
    }

    /** Calendar years the trip falls in, or null while it has no date (T-200). */
    private function tripYears(): ?array
    {
        $start = $this->startDate ?? $this->weatherStart;
        if ($start === null) {
            return null;
        }
        $end = (new \DateTimeImmutable($start))->modify('+'.(max(1, $this->days ?? 3) - 1).' days');

        return array_values(array_unique([(int) substr($start, 0, 4), (int) $end->format('Y')]));
    }

    /** T-238: sights, food, lodging and weather around a city, fetched by code like parkFollowUps. */
    private const CITY_PLACES = [['attraction', 6], ['museum', 8], ['viewpoint', 8], ['restaurant', 3], ['cafe', 3], ['hotel', 3]];

    private function cityFollowUps(array $city, ?callable $onProgress): array
    {
        $out = [];
        $name = trim(explode(',', (string) ($city['name'] ?? 'the city'))[0]);
        $onProgress && $onProgress("Finding sights, food and places to stay in $name");
        foreach (self::CITY_PLACES as [$kind, $km]) {
            $in = ['lat' => round($city['lat'], 4), 'lon' => round($city['lon'], 4), 'kind' => $kind, 'radius_km' => $km];
            $r = $this->tools->call('nearby_places', $in);
            if ($r['error'] === null && $r['data'] !== []) {
                $out[] = Digest::of($r['id'], 'nearby_places', $r['data'], $in) + ['near' => $name];
            }
        }
        $start = $this->startDate ?? $this->weatherStart;
        if ($start !== null) {
            $end = (new \DateTimeImmutable($start))->modify('+'.(min($this->days ?? 3, 16) - 1).' days')->format('Y-m-d');
            $in = ['lat' => round($city['lat'], 3), 'lon' => round($city['lon'], 3), 'start_date' => $start, 'end_date' => $end];
            $r = $this->tools->call('weather', $in);
            if ($r['error'] === null) {
                $out[] = Digest::of($r['id'], 'weather', $r['data'], $in) + ['near' => $name];
            }
        }

        return $out;
    }

    /** Food, fuel, lodging and weather around a park: fetched by code, so the model needn't spend a round on them. */
    private function parkFollowUps(array $park, ?callable $onProgress): array
    {
        $out = [];
        $onProgress && $onProgress('Finding things to do, food, gas and lodging near '.$park['name']);
        $kinds = self::AUTO_PLACES;
        foreach (self::WISH_PLACES as $word => $kind) {
            if (preg_match('/\\b'.$word.'/i', $this->request)) {
                $kinds[] = [$kind, 50];
            }
        }
        // T-235: the wide search finds same-named places far outside the park (another "Canyon Overlook" on a dirt
        // road); things to do are kept only when they are inside the park's NPS boundary (or within 3 km of it).
        $boundary = [];
        try {
            $boundary = $this->tools->sources()->parkBoundary($park['park_code']);
        } catch (\Throwable) {
            // no boundary: keep everything, the detour check still catches far-off picks
        }
        foreach (array_unique($kinds, SORT_REGULAR) as [$kind, $km]) {
            $in = ['lat' => round($park['lat'], 4), 'lon' => round($park['lon'], 4), 'kind' => $kind, 'radius_km' => $km];
            $r = $this->tools->call('nearby_places', $in);
            $data = $r['data'] ?? [];
            if ($boundary !== [] && in_array($kind, Sources::ACTIVITY_KINDS, true) && is_array($data)) {
                $data = array_values(array_filter($data, fn ($p) => isset($p['lat'], $p['lon']) && RoadTrip::inArea($p['lat'], $p['lon'], $boundary)));
            }
            if ($r['error'] === null && $data !== []) {
                $out[] = Digest::of($r['id'], 'nearby_places', $data, $in) + ['near' => $park['name']];
            }
        }
        // T-245: camping trips get the Recreation.gov campgrounds around the park (inside and outside it).
        if (RoadTrip::camping($this->request)) {
            $in = ['lat' => round($park['lat'], 4), 'lon' => round($park['lon'], 4), 'radius_miles' => 30];
            $r = $this->tools->call('campgrounds', $in);
            if ($r['error'] === null && $r['data'] !== []) {
                $out[] = Digest::of($r['id'], 'campgrounds', $r['data'], $in) + ['near' => $park['name']];
            }
        }
        $start = $this->startDate ?? $this->weatherStart;
        if ($start !== null) {
            $end = (new \DateTimeImmutable($start))->modify('+'.(min($this->days ?? 3, 16) - 1).' days')->format('Y-m-d');
            $in = ['lat' => round($park['lat'], 3), 'lon' => round($park['lon'], 3), 'start_date' => $start, 'end_date' => $end];
            $r = $this->tools->call('weather', $in);
            if ($r['error'] === null) {
                $out[] = Digest::of($r['id'], 'weather', $r['data'], $in) + ['near' => $park['name']];
            }
        }

        return $out;
    }

    // -------------------------------------------------------------- compose

    private function composeUntilAccepted(?callable $onProgress): array
    {
        $extraData = 0;
        $rejected = [];
        for ($round = 0; $round < (int) config('planner.max_compose_rounds', 4); $round++) {
            $msg = $this->ask(self::COMPOSE, $this->compose, 8192, keepIn: true);
            if ($msg === null) {
                $rejected[] = ['round' => $round + 1, 'problems' => ['reply was not one valid JSON object']];
                $this->compose[] = ['role' => 'user', 'content' => 'That was not one valid JSON object. Reply with exactly one JSON object {"plan": {...}}, keeping text fields short.'];

                continue;
            }
            if (! isset($msg['plan']) && is_array($msg['calls'] ?? null) && $extraData < 2) {
                $extraData++;
                $results = $this->runCalls(array_values($msg['calls']), $onProgress);
                $this->compose[] = ['role' => 'user', 'content' => "More DATA:\n".self::json($results)."\n\nNow reply with the full {\"plan\": ...}."];

                continue;
            }
            if (! is_array($msg['plan'] ?? null)) {
                $rejected[] = ['round' => $round + 1, 'problems' => [isset($msg['calls']) ? 'asked for more data again instead of writing the plan' : 'reply had no "plan"']];
                $this->compose[] = ['role' => 'user', 'content' => 'Reply with the full {"plan": {...}} now.'];

                continue;
            }

            $onProgress && $onProgress('Adding drive times, weather and sources');
            $msg['plan']['travel_mode'] = RoadTrip::bike($this->request) ? 'bike' : (RoadTrip::carFree($this->request) ? 'car-free' : 'car');
            if ($msg['plan']['travel_mode'] === 'bike') {
                $msg['plan']['bike_profile'] = RoadTrip::bikeProfile($this->request);
            } else {
                unset($msg['plan']['bike_profile']);
            }
            [$plan, $problems] = (new PlanEnricher($this->tools))->enrich($msg['plan'], $this->startDate);
            $problems = array_values(array_unique(array_merge($problems, PlanSchema::validate($plan, $this->tools->evidence))));
            if ($problems === []) {
                $this->tools->submittedPlan = $plan;

                return $plan;
            }
            $rejected[] = ['round' => $round + 1, 'problems' => array_slice($problems, 0, 25)];
            $this->compose[] = ['role' => 'user', 'content' => "The plan can't be used yet. Fix these and reply with the full corrected {\"plan\": ...}:\n- ".implode("\n- ", array_slice($problems, 0, 25))];
        }

        throw new PlanRejected($rejected);
    }

    // ------------------------------------------------------------- plumbing

    /** One model call. Appends the reply to $messages when $keepIn (compose keeps its history). */
    private function ask(string $system, array &$messages, int $maxTokens, bool $keepIn = true): ?array
    {
        $reply = $this->client->chat($system, $messages, $maxTokens, $this->tripId);
        $this->usage['requests']++;
        $this->usage['input'] += $reply['input'];
        $this->usage['output'] += $reply['output'];
        $this->usage['usd'] = round($this->usage['usd'] + $reply['usd'], 6);
        if ($keepIn) {
            $messages[] = ['role' => 'assistant', 'content' => $reply['content'] !== '' ? $reply['content'] : '{}'];
        }

        return self::parse($reply['content']);
    }

    /** Lenient JSON reader: tolerates code fences or a stray sentence around the object. */
    public static function parse(string $text): ?array
    {
        $text = trim((string) preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($text)));
        $decoded = json_decode($text, true);
        if (! is_array($decoded)) {
            $start = strpos($text, '{');
            $end = strrpos($text, '}');
            if ($start === false || $end === false || $end <= $start) {
                return null;
            }
            $decoded = json_decode(substr($text, $start, $end - $start + 1), true);
        }

        return is_array($decoded) ? $decoded : null;
    }

    /** T-244: the traveler's riding limits, with the defaults filled in. */
    public static function bikeLimitsFor(string $request): array
    {
        $b = RoadTrip::bikeLimits($request);

        return [
            'minutes' => $b['minutes'] ?? (int) config('planner.bike_max_minutes_per_day', 360),
            'km' => $b['km'],
            'climb_m' => $b['climb_m'] ?? (int) config('planner.bike_max_climb_m_per_day', 1500),
            'asked' => $b,
        ];
    }

    private static function hm(int $min): string
    {
        return intdiv($min, 60).' h'.($min % 60 ? ' '.($min % 60).' min' : '');
    }

    private static function json(mixed $v): string
    {
        return json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function describe(string $tool, array $in): string
    {
        return match ($tool) {
            'geocode' => 'Finding '.($in['query'] ?? 'a place'),
            'search_parks' => 'Searching parks '.trim(($in['query'] ?? '').' '.($in['state_code'] ?? '')),
            'park_details' => 'Reading park data and alerts for '.($in['park_code'] ?? ''),
            'city_details' => 'Finding '.($in['query'] ?? 'the city'),
            'drive_time' => 'Calculating drive times',
            'bike_route' => 'Calculating bike routes and climbing',
            'campgrounds' => 'Finding campgrounds',
            'weather' => 'Checking weather',
            'nearby_places' => 'Finding '.str_replace('_', ' ', $in['kind'] ?? 'places').' nearby',
            default => 'Working',
        };
    }
}
