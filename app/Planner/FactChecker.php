<?php

namespace App\Planner;

use Throwable;

/**
 * Re-checks every item of a submitted plan against live sources, bypassing
 * the cache. This is plain code, not a model: an item passes only if the
 * fresh data supports it.
 *
 * Result: ['items' => [key => check], 'routes' => [day index => line], 'weather' => [day index => fresh weather]]
 * where check = ['label', 'status' => pass|fail|unverified, 'reason', 'source_url', 'checked_at'].
 */
class FactChecker
{
    private const OUTDOOR = ['park', 'hike', 'viewpoint'];

    private array $items = [];

    /** Keys ("d1.s2") of stops whose kind OSM contradicts: they don't count as things to do (T-195). */
    private array $wrongKind = [];

    /** Daily driving limits the traveler wrote (T-234). */
    private array $limits = ['minutes' => null, 'miles' => null];

    /** T-238: the plan is car-free: walking/transit estimates, no driving checks. */
    private bool $carFree = false;

    /** T-244: car, car-free or bike; and the riding limits for bike trips. */
    private string $mode = 'car';

    private array $bike = [];

    public function __construct(private Sources $sources) {}

    private const ACTIVITY = ['park', 'hike', 'viewpoint', 'sight'];

    /** @param  string|null  $request  the traveler's words, to check the trip length against (T-195) */
    public function check(array $plan, ?string $request = null): array
    {
        $this->items = [];
        $this->wrongKind = [];
        $routes = [];
        $weather = [];
        $fuel = [];
        $this->limits = $request !== null ? RoadTrip::limits($request) : ['minutes' => null, 'miles' => null];
        $this->mode = in_array($plan['travel_mode'] ?? 'car', ['car', 'car-free', 'bike'], true) ? $plan['travel_mode'] ?? 'car' : 'car';
        $this->carFree = $this->mode === 'car-free';
        $this->bike = $this->mode === 'bike' ? PlanBuilder::bikeLimitsFor($request ?? '') : [];

        $this->checkPlaces($plan);
        if ($request !== null) {
            $this->checkLength($plan, $request);
            $this->checkWishes($plan, $request);
        }
        $this->checkParkOrder($plan);

        foreach ($plan['days'] as $di => $day) {
            $label = 'Day '.($day['day'] ?? $di + 1);
            $stops = $day['stops'] ?? [];
            $date = $day['date'] ?? null;

            $legs = null;
            if ($this->mode === 'bike' && count($stops) >= 2) {
                try {
                    $route = $this->sources->fresh()->bike(array_slice($stops, 0, 50), $plan['bike_profile'] ?? 'cycling-regular', geometry: true);
                    $routes[$di] = $route['data']['line'];
                    $legs = $route['data']['legs'];
                    $d = $route['data'];
                    $this->add("d$di.ride", "$label ride", 'pass', sprintf('Recalculated by bike: %s mi (%s km), %s of riding, %s ft (%s m) of climbing. Riding time only: add breaks.',
                        $d['total_miles'], $d['total_km'], self::hm($d['total_minutes']), number_format($d['climb_ft']), number_format($d['climb_m'])), $route['url']);
                } catch (Throwable $e) {
                    $this->add("d$di.ride", "$label ride", 'fail', 'Bike route could not be recalculated: '.$e->getMessage());
                }
            } elseif ($this->carFree && count($stops) >= 2) {
                $legs = RoadTrip::cityLegs($stops);
                $routes[$di] = array_map(fn ($s) => [(float) $s['lon'], (float) $s['lat']], $stops);
                $t = RoadTrip::cityTotals($legs);
                $this->add("d$di.transit", "$label getting around", 'unverified', sprintf(
                    'Estimates, not timetables: about %s walking%s. Walks are up to 2 km at an easy pace; transit assumes a ride plus 10 minutes of waiting. Check the local transit app on the day.',
                    self::hm($t['walk_minutes']), $t['transit_rides'] ? sprintf(' and %d transit ride%s (about %s)', $t['transit_rides'], $t['transit_rides'] > 1 ? 's' : '', self::hm($t['transit_minutes'])) : ''));
            } elseif (count($stops) >= 2) {
                try {
                    $route = $this->sources->fresh()->drive(array_slice($stops, 0, 25), geometry: true);
                    $routes[$di] = $route['data']['line'];
                    $legs = $route['data']['legs'];
                    $this->checkDrive("d$di.drive", "$label driving", $day['drive'] ?? null, $route);
                    if ($route['data']['total_miles'] >= (float) config('planner.fuel_check_min_miles', 60)) {
                        $fuel[$di] = $this->checkFuel($di, $label, $route['data']['line']);
                    }
                } catch (Throwable $e) {
                    $this->add("d$di.drive", "$label driving", 'fail', 'Route could not be recalculated: '.$e->getMessage());
                }
            }

            $sun = null;
            if ($date) {
                try {
                    $anchor = $this->anchor($stops);
                    $wx = $this->sources->fresh()->weather($anchor['lat'], $anchor['lon'], $date, $date);
                    $weather[$di] = $wx['data'] + ['source_url' => $wx['url'], 'checked_at' => now()->toIso8601String()];
                    $sun = $wx['data']['days'][0] ?? null;
                    $this->add("d$di.weather", "$label weather", 'pass', 'Re-fetched: '.$wx['data']['kind'].'.', $wx['url']);
                } catch (Throwable $e) {
                    $this->add("d$di.weather", "$label weather", 'unverified', 'Weather could not be re-fetched: '.$e->getMessage());
                }
            } else {
                $this->add("d$di.weather", "$label weather", 'unverified', 'No date set, so no forecast; weather shown is typical only.');
            }

            $this->checkTiming($di, $label, $stops, $legs, $sun);
            $this->checkContent($di, $label, $day, count($plan['days']), $legs);

            foreach ($stops as $si => $stop) {
                if (in_array($stop['kind'], self::OUTDOOR, true) && ! empty($stop['park_code'])) {
                    $this->checkParkStop("d$di.s$si", $stop, $date);
                }
                if ($stop['kind'] === 'campground' && ! empty($stop['rec_id'])) {
                    $this->checkRecCampground("d$di.s$si", $stop);
                } elseif ($stop['kind'] === 'campground' && ! empty($stop['park_code']) && empty($stop['osm_ref'])) {
                    $this->checkCampground("d$di.s$si", $stop);
                }
                if (! empty($stop['url'])) {
                    $ok = $this->sources->linkWorks($stop['url']);
                    $this->add("d$di.s$si.link", $stop['name'].' link', $ok ? 'pass' : 'fail', $ok ? 'Link opens.' : 'Link does not open: '.$stop['url'], $stop['url']);
                }
            }
        }

        foreach ($plan['budget'] ?? [] as $bi => $b) {
            if (($b['basis'] ?? '') === 'estimate') {
                $this->add("b$bi", 'Budget: '.$b['item'], 'unverified', 'Estimate, not a checked price.');
            }
        }

        return ['items' => $this->items, 'routes' => $routes, 'weather' => $weather, 'fuel' => array_filter($fuel)];
    }

    /** Human-readable failures to send back to the builder. */
    public static function failures(array $result): array
    {
        $out = [];
        foreach ($result['items'] as $c) {
            if ($c['status'] === 'fail') {
                $out[] = "{$c['label']}: {$c['reason']}";
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ checks

    private function checkPlaces(array $plan): void
    {
        $refs = [];
        foreach ($plan['days'] as $day) {
            foreach ($day['stops'] ?? [] as $stop) {
                if (! empty($stop['osm_ref'])) {
                    $refs[] = $stop['osm_ref'];
                }
            }
        }
        try {
            $fresh = $this->sources->fresh();
            $found = [];
            $url = null;
            foreach (array_chunk(array_values(array_unique($refs)), 40) as $chunk) {
                $r = $fresh->lookupOsm($chunk);
                $found += $r['data'];
                $url ??= $r['url'];
            }
        } catch (Throwable $e) {
            foreach ($plan['days'] as $di => $day) {
                foreach ($day['stops'] ?? [] as $si => $stop) {
                    if (! empty($stop['osm_ref'])) {
                        $this->add("d$di.s$si", $stop['name'], 'unverified', 'Place lookup failed: '.$e->getMessage());
                    }
                }
            }

            return;
        }

        foreach ($plan['days'] as $di => $day) {
            foreach ($day['stops'] ?? [] as $si => $stop) {
                $ref = $stop['osm_ref'] ?? null;
                if (! $ref) {
                    continue;
                }
                $key = "d$di.s$si";
                $osmUrl = $this->osmUrl($ref);
                $p = $found[$ref] ?? null;
                if ($p === null) {
                    $this->add($key, $stop['name'], 'fail', 'No longer found in OpenStreetMap; it may have closed.', $osmUrl);

                    continue;
                }
                if (! empty($p['disused'])) {
                    $this->add($key, $stop['name'], 'fail', 'Marked closed or disused in OpenStreetMap.', $osmUrl);

                    continue;
                }
                if (($why = self::kindMismatch((string) $stop['kind'], (string) ($p['kind'] ?? ''))) !== null) {
                    $this->wrongKind[$key] = true;
                    $this->add($key, $stop['name'], 'fail', $why, $osmUrl);

                    continue;
                }
                $km = Sources::km((float) $stop['lat'], (float) $stop['lon'], $p['lat'], $p['lon']);
                if ($km > 1.0) {
                    $this->add($key, $stop['name'], 'fail', sprintf('Plan puts it %.1f km away from where OpenStreetMap has it.', $km), $osmUrl);

                    continue;
                }
                $hours = $p['opening_hours'] ?? null;
                if ($hours === null && in_array($stop['kind'], self::ACTIVITY, true) && self::outdoor((string) ($p['kind'] ?? ''))) {
                    // Geysers, overlooks, trailheads: open land, no hours to check.
                    $this->add($key, $stop['name'], 'pass', 'Exists in OpenStreetMap; outdoor place with no opening hours.', $osmUrl);

                    continue;
                }
                if ($hours === null) {
                    $this->add($key, $stop['name'], 'unverified', 'Exists, but opening hours are not listed. Confirm before you go.', $osmUrl);

                    continue;
                }
                if (empty($day['date']) || empty($stop['arrive'])) {
                    $this->add($key, $stop['name'], 'unverified', "Exists. Hours: $hours (no date/time in plan to check against).", $osmUrl);

                    continue;
                }
                $open = OpeningHours::isOpen($hours, $day['date'], $stop['arrive'], (int) ($stop['minutes'] ?? 30));
                match ($open) {
                    true => $this->add($key, $stop['name'], 'pass', "Exists and open at {$stop['arrive']} (hours: $hours).", $osmUrl),
                    false => $this->add($key, $stop['name'], 'fail', "Closed at {$stop['arrive']} on {$day['date']} (hours: $hours).", $osmUrl),
                    null => $this->add($key, $stop['name'], 'unverified', "Exists. Hours could not be checked automatically: $hours.", $osmUrl),
                };
            }
        }
    }

    private function checkParkStop(string $key, array $stop, ?string $date): void
    {
        try {
            $alerts = $this->sources->fresh()->parkAlerts($stop['park_code']);
            $details = $this->sources->parkDetails($stop['park_code']); // things to do change rarely: cached copy is fine
        } catch (Throwable $e) {
            $this->add($key, $stop['name'], 'unverified', 'Park data could not be re-fetched: '.$e->getMessage());

            return;
        }

        // 1. Closures that name this stop.
        foreach ($alerts['data'] as $a) {
            if (in_array($a['category'], ['Park Closure', 'Danger'], true) && self::mentions($a['title'].' '.$a['description'], $stop['name'])) {
                $this->add($key, $stop['name'], 'fail', "Current NPS alert: {$a['title']}", $alerts['url']);

                return;
            }
        }

        // 2. Hikes and activities must match an official NPS entry, at the same place, in season.
        if (! empty($stop['nps_id'])) {
            $thing = collect($details['data']['things_to_do'])->firstWhere('id', $stop['nps_id']);
            if ($thing === null) {
                $this->add($key, $stop['name'], 'fail', 'Not found in the park\'s official things-to-do list.', $details['url']);

                return;
            }
            if ($thing['lat'] !== null && Sources::km((float) $stop['lat'], (float) $stop['lon'], $thing['lat'], $thing['lon']) > 3) {
                $this->add($key, $stop['name'], 'fail', 'Location in the plan does not match the NPS location.', $thing['url']);

                return;
            }
            if ($why = self::wrongYear($thing['title'], $date)) {
                $this->add($key, $stop['name'], 'fail', $why, $thing['url']);

                return;
            }
            if ($date && $thing['season'] !== [] && ! in_array(self::season($date), $thing['season'], true)) {
                $this->add($key, $stop['name'], 'fail', 'NPS lists it for '.implode(', ', $thing['season']).' only, not '.self::season($date).'.', $thing['url']);

                return;
            }
            $this->add($key, $stop['name'], 'pass', 'Matches the official NPS listing'.($thing['duration'] ? " ({$thing['duration']})" : '').'; no closure alert for it.', $thing['url']);

            return;
        }

        $this->add($key, $stop['name'], 'pass', 'No closure alert names it.', $alerts['url']);
    }

    private function checkDrive(string $key, string $label, ?array $planned, array $route): void
    {
        $fresh = $route['data'];
        if ($planned === null) {
            $this->add($key, $label, 'pass', sprintf('Recalculated: %s mi, %s.', $fresh['total_miles'], self::hm($fresh['total_minutes'])), $route['url']);

            return;
        }
        $diff = abs($fresh['total_minutes'] - (int) $planned['minutes']);
        $ok = $diff <= max(15, 0.2 * $fresh['total_minutes']);
        $this->add($key, $label, $ok ? 'pass' : 'fail', sprintf(
            '%s Plan says %s; recalculated %s (%s mi).',
            $ok ? 'Matches.' : 'Drive time is wrong.',
            self::hm((int) $planned['minutes']), self::hm($fresh['total_minutes']), $fresh['total_miles']
        ), $route['url']);
    }

    /** T-248: stargazing and night-sky stops, by name. A "Dark Sky Park" is a whole park, not a night activity. */
    public static function isNight(array $stop): bool
    {
        return in_array($stop['kind'] ?? '', ['park', 'hike', 'viewpoint', 'sight', 'other'], true)
            && preg_match('/\b(star[- ]?gaz\w*|star part(?:y|ies)|night[- ]sk(?:y|ies)|milky way|dark[- ]sk(?:y|ies)(?! (?:park|reserve|sanctuary|place|community)))\b/i', (string) ($stop['name'] ?? '')) === 1;
    }

    private function checkTiming(int $di, string $label, array $stops, ?array $legs, ?array $sun): void
    {
        $problems = [];
        $sunset = isset($sun['sunset']) ? self::minutes($sun['sunset']) : null;
        $sunrise = isset($sun['sunrise']) ? self::minutes($sun['sunrise']) : null;
        // T-248: an evening of stargazing may end later than other days: stop by 23:30, in bed by 00:30.
        $starNight = collect($stops)->contains(fn ($s) => self::isNight($s) && isset($s['arrive']) && self::minutes($s['arrive']) >= 17 * 60);

        foreach ($stops as $i => $s) {
            // T-235: an OSM thing to do reached by a huge detour is most likely a same-named place on back roads.
            if ($this->mode === 'car' && $i > 0 && isset($legs[$i - 1]) && ! empty($s['osm_ref']) && in_array($s['kind'], self::ACTIVITY, true)) {
                $prev = $stops[$i - 1];
                $crow = Sources::km((float) $prev['lat'], (float) $prev['lon'], (float) $s['lat'], (float) $s['lon']);
                if (RoadTrip::isDetour($crow, (int) $legs[$i - 1]['minutes'])) {
                    $problems[] = sprintf('%s is %s mi from %s as the crow flies but %s by road: it is probably a different place with the same name, on back roads. Use a stop on the park\'s main roads (a things_to_do ref) instead',
                        $s['name'], round($crow / 1.609), $prev['name'], self::hm((int) $legs[$i - 1]['minutes']));
                }
            }
            $arrive = isset($s['arrive']) ? self::minutes($s['arrive']) : null;
            if ($arrive === null) {
                continue;
            }
            $leave = $arrive + (int) ($s['minutes'] ?? 0);
            $next = $stops[$i + 1] ?? null;
            if ($next && isset($next['arrive'], $legs[$i])) {
                $needed = $leave + $legs[$i]['minutes'];
                $nextAt = self::minutes($next['arrive']);
                $nextAt += $nextAt < 4 * 60 && $arrive >= 12 * 60 ? 24 * 60 : 0; // past midnight
                if ($needed > $nextAt + 10) {
                    $problems[] = sprintf('can\'t reach %s by %s (leaving %s at %s plus %s %s = %s)',
                        $next['name'], $next['arrive'], $s['name'], self::clock($leave), self::hm($legs[$i]['minutes']),
                        ['bike' => 'ride', 'car-free' => 'walk or ride'][$this->mode] ?? 'drive', self::clock($needed));
                }
            }
            $night = self::isNight($s);
            if ($night) {
                // T-248: 30 minutes after sunset at the earliest, or before sunrise.
                $dark = $sunset !== null ? $sunset + 30 : 17 * 60;
                if ($arrive >= 4 * 60 && $arrive < $dark && $leave > ($sunrise ?? 6 * 60)) {
                    $problems[] = sprintf('%s at %s is in daylight: it needs the dark, so make it the last stop of the day%s',
                        $s['name'], $s['arrive'], $sunset !== null ? ', after '.self::clock($dark) : '');
                }
            } elseif ($sunset !== null && in_array($s['kind'], self::OUTDOOR, true) && $leave > $sunset) {
                $problems[] = sprintf('%s ends at %s, after sunset (%s)', $s['name'], self::clock($leave), $sun['sunset']);
            }
            // T-194: no 23:00 dinners or after-midnight check-ins. Times past midnight count as late too.
            $late = $i > 0 && $arrive < 4 * 60 ? $arrive + 24 * 60 : $arrive;
            if (in_array($s['kind'], ['lodging', 'campground'], true)) {
                if ($late > ($starNight ? 24 * 60 + 30 : 22 * 60 + 30)) {
                    $problems[] = sprintf('arrives at %s at %s: the day is too long, drop or move a stop', $s['name'], $s['arrive']);
                }
            } elseif ($i > 0 && ($s['kind'] !== 'other' || $night) && $late > ($night ? 23 * 60 + 30 : 21 * 60 + 30)) {
                $problems[] = sprintf('%s at %s is too late in the day', $s['name'], $s['arrive']);
            }
        }
        if ($this->mode === 'bike') {
            $this->checkRiding($legs ?? [], $problems);
        }
        $driving = $this->mode !== 'car' ? 0 : array_sum(array_map(fn ($l) => (int) $l['minutes'], $legs ?? []));
        $miles = $this->mode !== 'car' ? 0 : array_sum(array_map(fn ($l) => (float) $l['miles'], $legs ?? []));
        $maxDrive = (int) config('planner.max_drive_minutes_per_day', 480);
        $asked = $this->limits['minutes'] !== null && $this->limits['minutes'] < $maxDrive;
        $maxDrive = $asked ? $this->limits['minutes'] : $maxDrive;
        if ($driving > $maxDrive) {
            $problems[] = sprintf('%s of driving in one day (%s %s): drop a stop or split the day', self::hm($driving),
                $asked ? 'you asked for at most' : 'limit', self::hm($maxDrive));
        }
        if ($this->limits['miles'] !== null && $miles > $this->limits['miles']) {
            $problems[] = sprintf('%s mi of driving in one day (you asked for at most %s mi): drop a stop or split the day', round($miles), $this->limits['miles']);
        }

        if ($problems !== []) {
            $this->add("d$di.timing", "$label timing", 'fail', ucfirst(implode('; ', $problems)).'.');
        } elseif (collect($stops)->contains(fn ($s) => isset($s['arrive']))) {
            $this->add("d$di.timing", "$label timing", 'pass', 'Times, drives and daylight fit.');
        } else {
            $this->add("d$di.timing", "$label timing", 'unverified', 'No arrival times in the plan to check.');
        }
    }

    /**
     * T-195: a stop's kind must fit what OpenStreetMap says the place is. Models labeled gas stations,
     * stores, cafeterias and lodges as "sight" to fill days. Returns why not, or null when it fits.
     */
    public static function kindMismatch(string $stopKind, string $osmKind): ?string
    {
        if ($osmKind === '' || ! str_contains($osmKind, '/')) {
            return null;
        }
        [$cat, $type] = explode('/', $osmKind, 2);
        $is = match (true) {
            $cat === 'amenity' && in_array($type, ['restaurant', 'fast_food', 'cafe', 'bar', 'pub', 'food_court', 'ice_cream', 'biergarten'], true) => 'restaurant',
            $cat === 'amenity' && $type === 'fuel' => 'gas station',
            $cat === 'amenity' && $type === 'charging_station' => 'EV charger',
            $cat === 'amenity' && in_array($type, ['parking', 'parking_space', 'toilets', 'post_office', 'bank', 'atm'], true) => str_replace('_', ' ', $type),
            $cat === 'shop' => 'shop',
            $cat === 'tourism' && in_array($type, ['hotel', 'motel', 'guest_house', 'hostel', 'chalet', 'apartment', 'alpine_hut', 'wilderness_hut'], true) => 'lodging',
            $cat === 'tourism' && in_array($type, ['camp_site', 'caravan_site'], true) => 'campground',
            $cat === 'place' => 'town or village',
            $cat === 'building' || $cat === 'office' || $cat === 'landuse' => 'building or area',
            $cat === 'highway' && ! in_array($type, ['trailhead', 'path', 'footway', 'track', 'bridleway', 'steps'], true) => 'road',
            default => null,
        };
        $fits = match ($stopKind) {
            'park', 'hike', 'viewpoint', 'sight' => $is === null,
            'restaurant' => $is === 'restaurant',
            'fuel' => $is === 'gas station' || $is === 'shop',
            'ev_charging' => $is === 'EV charger',
            'lodging' => $is === 'lodging',
            'campground' => $is === 'campground',
            default => true,
        };

        $what = $is ?? str_replace('_', ' ', $type);

        return $fits ? null : "OpenStreetMap lists it as a $what ($osmKind), not a {$stopKind}. Pick a real {$stopKind} from the DATA.";
    }

    /** OSM kinds that are open land (no opening hours expected). */
    private static function outdoor(string $osmKind): bool
    {
        return (bool) preg_match('#^(natural|waterway|tourism/viewpoint|highway/(trailhead|path|footway|track)|leisure/(park|nature_reserve)|boundary)#', $osmKind);
    }

    /** T-195: the plan's number of days must match what was asked ("weekend", "3 days", "a five-day trip"). */
    private function checkLength(array $plan, string $request): void
    {
        $want = self::requestedDays($request);
        if ($want === null) {
            return;
        }
        $have = count($plan['days']);
        $this->add('trip.length', 'Trip length', $have === $want ? 'pass' : 'fail',
            $have === $want ? "$have days, as asked." : "You asked for $want days; the plan has $have. Make it $want days.");
    }

    public static function requestedDays(string $request): ?int
    {
        $t = strtolower($request);
        if (preg_match('/\blong weekend\b/', $t)) {
            return 3;
        }
        if (preg_match('/\bweekend\b/', $t)) {
            return 2;
        }
        $words = ['one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7,
            'eight' => 8, 'nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'fourteen' => 14];
        if (preg_match('/\b(\d{1,2}|'.implode('|', array_keys($words)).')[\s-]*days?\b/', $t, $m)) {
            $n = is_numeric($m[1]) ? (int) $m[1] : $words[$m[1]];

            return $n >= 1 && $n <= 30 ? $n : null;
        }

        return null;
    }

    /**
     * T-195: what the traveler asked for must be in the plan. "walks" needs a hike, "views" a viewpoint, and
     * named things (geysers, waterfalls, wildlife...) must appear in a thing-to-do's name or description.
     */
    private function checkWishes(array $plan, string $request): void
    {
        $wishes = self::wishes($request);
        if ($wishes === []) {
            return;
        }
        $stops = collect();
        foreach ($plan['days'] as $di => $d) {
            foreach ($d['stops'] ?? [] as $si => $st) {
                if (! isset($this->wrongKind["d$di.s$si"])) {
                    $stops->push($st);
                }
            }
        }
        $activities = $stops->filter(fn ($s) => in_array($s['kind'] ?? '', self::ACTIVITY, true));
        $text = strtolower($activities->map(fn ($s) => ($s['name'] ?? '').' '.($s['details'] ?? ''))->implode(' '));
        $missing = [];
        foreach ($wishes as $wish => $need) {
            $ok = match ($need) {
                'hike', 'viewpoint' => $stops->contains(fn ($s) => ($s['kind'] ?? '') === $need),
                default => (bool) preg_match('/'.$need.'/', $text),
            };
            if (! $ok) {
                $missing[] = $wish;
            }
        }
        $this->add('trip.wishes', 'What you asked for', $missing === [] ? 'pass' : 'fail', $missing === []
            ? 'Every wish in the request has a stop.'
            : 'You asked for '.implode(', ', $missing).', but no stop in the plan offers it. Add stops from the DATA for it and say so in details.');
    }

    /** @return array<string, string> wish => 'hike' | 'viewpoint' | regex over things-to-do text */
    public static function wishes(string $request): array
    {
        $t = strtolower($request);
        $out = [];
        if (preg_match('/\b(walks?|walking|hikes?|hiking|trails?)\b/', $t)) {
            $out['walks or hikes'] = 'hike';
        }
        if (preg_match('/\b(views?|viewpoints?|overlooks?|scenic|vistas?|panoram\w*)\b/', $t)) {
            $out['views'] = 'viewpoint';
        }
        $named = [
            'geysers' => 'geyser|old faithful|thermal|basin|hot spring|mud pot|fumarole',
            'waterfalls' => 'waterfall|falls\b',
            'wildlife' => 'wildlife|bison|elk|moose|bear|wolves|wolf|bird',
            'beaches' => 'beach',
            'museums' => 'museum',
            'lakes' => 'lake',
            'hot springs' => 'hot spring',
            'stargazing' => 'stargaz|night sky|dark sky',
        ];
        foreach ($named as $wish => $re) {
            $key = rtrim($wish, 's');
            if (preg_match('/\b'.preg_quote($key, '/').'/', $t)) {
                $out[$wish] = $re;
            }
        }

        return $out;
    }

    /** T-195: a full day (not a long travel day at either end) needs at least 2 real things to do. */
    private function checkContent(int $di, string $label, array $day, int $days, ?array $legs): void
    {
        $driving = array_sum(array_map(fn ($l) => (int) $l['minutes'], $legs ?? []));
        $travelDay = ($di === 0 || $di === $days - 1) && $driving >= 4 * 60;
        // T-244: on a bike trip, two hours or more in the saddle is the day's activity.
        if ($travelDay || $days === 1 && $driving >= 4 * 60 || $this->mode === 'bike' && $driving >= 2 * 60) {
            return;
        }
        $n = collect($day['stops'] ?? [])->filter(fn ($s, $si) => in_array($s['kind'] ?? '', self::ACTIVITY, true) && ! isset($this->wrongKind["d$di.s$si"]))->count();
        if ($n < 2) {
            $title = isset($day['title']) ? " (\"{$day['title']}\")" : '';
            $this->add("d$di.content", "$label things to do", 'fail',
                "$label$title has only $n thing(s) to do. Add hikes, viewpoints or sights from the DATA that match the day.");
        }
    }

    /** T-244: a bike day must stay within the riding time, distance and climbing limits (10% slack on distance and climb). */
    private function checkRiding(array $legs, array &$problems): void
    {
        $asked = $this->bike['asked'];
        $minutes = array_sum(array_map(fn ($l) => (int) $l['minutes'], $legs));
        $km = array_sum(array_map(fn ($l) => (float) $l['km'], $legs));
        $climb = array_sum(array_map(fn ($l) => (int) ($l['climb_m'] ?? 0), $legs));
        if ($minutes > $this->bike['minutes']) {
            $problems[] = sprintf('%s of riding in one day (%s %s): drop a stop or split the day', self::hm($minutes),
                $asked['minutes'] !== null ? 'you asked for at most' : 'limit', self::hm($this->bike['minutes']));
        }
        if ($this->bike['km'] !== null && $km > $this->bike['km'] * 1.1) {
            $problems[] = sprintf('%s km (%s mi) of riding in one day (you asked for at most %s km / %s mi): drop a stop or split the day',
                round($km), round($km / 1.609344), round($this->bike['km']), round($this->bike['km'] / 1.609344));
        }
        if ($climb > $this->bike['climb_m'] * 1.1) {
            $problems[] = sprintf('%s m (%s ft) of climbing in one day (%s %s m / %s ft): pick a flatter route or split the day',
                number_format($climb), number_format(round($climb * 3.28084)), $asked['climb_m'] !== null ? 'you asked for at most' : 'limit',
                number_format($this->bike['climb_m']), number_format(round($this->bike['climb_m'] * 3.28084)));
        }
    }

    /** T-245: a Recreation.gov campground must still be listed; how to book is shown, free sites are not checked. */
    private function checkRecCampground(string $key, array $stop): void
    {
        try {
            $r = $this->sources->fresh()->campground((string) $stop['rec_id']);
        } catch (Throwable $e) {
            $this->add($key, $stop['name'], 'unverified', 'Recreation.gov could not be reached: '.$e->getMessage());

            return;
        }
        if ($r['data'] === null) {
            $this->add($key, $stop['name'], 'fail', 'No longer listed on Recreation.gov.', $r['url']);

            return;
        }
        $this->add($key, $stop['name'], 'unverified', 'Listed on Recreation.gov. '.($r['data']['reservable']
            ? 'Takes reservations: book on Recreation.gov before you go.'
            : 'First-come, first-served: arrive early.').' Open dates and free sites are not checked.', $r['url']);
    }

    /** T-195: NPS campgrounds: closure alerts, and the reservation need shown to the traveler. */
    private function checkCampground(string $key, array $stop): void
    {
        try {
            $alerts = $this->sources->fresh()->parkAlerts($stop['park_code']);
            $details = $this->sources->parkDetails($stop['park_code']);
        } catch (Throwable $e) {
            $this->add($key, $stop['name'], 'unverified', 'Park data could not be re-fetched: '.$e->getMessage());

            return;
        }
        foreach ($alerts['data'] as $a) {
            if (in_array($a['category'], ['Park Closure', 'Danger'], true) && self::mentions($a['title'].' '.$a['description'], $stop['name'])) {
                $this->add($key, $stop['name'], 'fail', "Current NPS alert: {$a['title']}", $alerts['url']);

                return;
            }
        }
        $camp = collect($details['data']['campgrounds'] ?? [])->first(fn ($c) => self::mentions($c['name'], $stop['name']) || self::mentions($stop['name'], $c['name']));
        if ($camp === null) {
            $this->add($key, $stop['name'], 'fail', 'Not in the park\'s official campground list.', $details['url']);

            return;
        }
        $how = $camp['reservation_url'] ? 'Reserve ahead' : 'Check how sites are given out';
        $this->add($key, $stop['name'], 'unverified',
            "Official NPS campground; no closure alert. Open dates and free sites are not checked: $how.".($camp['reservation_info'] !== '' ? ' '.$camp['reservation_info'] : ''),
            $camp['reservation_url'] ?? $details['url']);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * T-234: a long stretch of road with no gas station near it. Not a plan error the model can fix, so the
     * traveler sees it as "unverified" with where to fill up; nothing here fails the plan.
     */
    private function checkFuel(int $di, string $label, array $line): ?array
    {
        $max = (float) config('planner.fuel_gap_miles', 100);
        try {
            $r = $this->sources->fuelAlong($line);
        } catch (Throwable $e) {
            $this->add("d$di.fuel", "$label gas", 'unverified', 'Gas stations along the route could not be looked up: '.$e->getMessage());

            return null;
        }
        $g = RoadTrip::fuelGaps($line, $r['data'], $max);
        if ($g['gaps'] === []) {
            $this->add("d$di.fuel", "$label gas", 'pass', sprintf('Gas within %s mi all day (%d stations near the route).', round($g['max_gap_miles']), $g['stations']), $r['url']);
        } else {
            $parts = array_map(function ($gap) {
                $f = $gap['last_fuel'];
                if ($f !== null && $f['name'] === 'Gas station' && ! $f['place']) {
                    $f['place'] = $this->sources->townNear($f['lat'], $f['lon']) ? 'near '.$this->sources->townNear($f['lat'], $f['lon']) : null;
                }
                $at = $f === null ? null : ($f['name'] !== 'Gas station' ? $f['name'] : 'the last gas station').($f['place'] ? ', '.$f['place'] : '')
                    .($f['name'] === 'Gas station' && ! $f['place'] ? ' before mile '.round($gap['from_mile']) : '');

                return sprintf('no gas for %s mi (mile %s to %s)%s', round($gap['miles']), round($gap['from_mile']), round($gap['to_mile']),
                    $at ? ": fill up at $at" : ': fill up before you set off');
            }, $g['gaps']);
            $this->add("d$di.fuel", "$label gas", 'unverified', ucfirst(implode('; ', $parts)).'. Station data is from OpenStreetMap; confirm hours.', $r['url']);
        }

        return ['max_gap_miles' => $g['max_gap_miles'], 'stations' => $g['stations'], 'gaps' => $g['gaps'], 'source_url' => $r['url']];
    }

    /**
     * T-234: with two or more parks, compare the plan's park order with the shortest one between the same
     * start and end. A clearly longer order fails, so the builder reorders the days.
     */
    private function checkParkOrder(array $plan): void
    {
        $first = $plan['days'][0]['stops'][0] ?? null;
        $lastDay = end($plan['days']);
        $last = $lastDay ? end($lastDay['stops']) : null;
        $parks = [];
        foreach ($plan['days'] as $day) {
            foreach ($day['stops'] ?? [] as $s) {
                $code = $s['park_code'] ?? null;
                if (! $code || ! isset($s['lat'], $s['lon'])) {
                    continue;
                }
                // A park is placed at its first stop, or at its "park" stop (the park itself) when it has one.
                if (! isset($parks[$code])) {
                    $parks[$code] = ['name' => $s['name'], 'lat' => $s['lat'], 'lon' => $s['lon'], 'is_park' => ($s['kind'] ?? '') === 'park'];
                } elseif (($s['kind'] ?? '') === 'park' && ! $parks[$code]['is_park']) {
                    $parks[$code] = ['name' => $s['name'], 'lat' => $s['lat'], 'lon' => $s['lon'], 'is_park' => true];
                }
            }
        }
        if (count($parks) < 2 || ! $first || ! $last || ! isset($first['lat'], $last['lat']) || count($parks) > 8) {
            return;
        }
        foreach ($parks as $code => $p) {
            $parks[$code]['name'] = $this->sources->parkName($code) ?? $p['name'];
        }
        $parks = array_values($parks);
        $points = [$first, ...$parks, $last];
        try {
            $r = $this->sources->driveMatrix(array_map(fn ($p) => ['lat' => $p['lat'], 'lon' => $p['lon']], $points));
        } catch (Throwable $e) {
            $this->add('trip.order', 'Park order', 'unverified', 'Could not compare park orders: '.$e->getMessage());

            return;
        }
        $planned = range(0, count($points) - 1);
        $plannedCost = RoadTrip::pathCost($r['data'], $planned);
        $best = RoadTrip::bestOrder($r['data']);
        $names = fn ($order) => implode(' → ', array_map(fn ($i) => $points[$i]['name'], array_slice($order, 1, -1)));
        $extra = $plannedCost - $best['cost'];
        if (is_finite($plannedCost) && $extra > (int) config('planner.park_order_slack_minutes', 45)
            && $extra > $best['cost'] * (float) config('planner.park_order_slack_pct', 8) / 100) {
            $this->add('trip.order', 'Park order', 'fail', sprintf(
                'The parks are visited in a roundabout order: %s is about %s of driving; %s is about %s, saving %s. Reorder the days to visit them in that order.',
                $names($planned), self::hm((int) $plannedCost), $names($best['order']), self::hm((int) $best['cost']), self::hm((int) $extra)), $r['url']);
        } else {
            $this->add('trip.order', 'Park order', 'pass', 'Parks are visited in an efficient order ('.$names($planned).').', $r['url']);
        }
    }

    private function add(string $key, string $label, string $status, string $reason, ?string $url = null): void
    {
        $this->items[$key] = ['label' => $label, 'status' => $status, 'reason' => $reason, 'source_url' => $url, 'checked_at' => now()->toIso8601String()];
    }

    private function anchor(array $stops): array
    {
        foreach ($stops as $s) {
            if (in_array($s['kind'], self::OUTDOOR, true)) {
                return ['lat' => (float) $s['lat'], 'lon' => (float) $s['lon']];
            }
        }

        return ['lat' => (float) $stops[0]['lat'], 'lon' => (float) $stops[0]['lon']];
    }

    private function osmUrl(string $ref): string
    {
        $type = ['N' => 'node', 'W' => 'way', 'R' => 'relation'][$ref[0]] ?? 'node';

        return "https://www.openstreetmap.org/$type/".substr($ref, 1);
    }

    /** Does the alert text name the stop? Matches the stop's distinctive words, e.g. "Watchman" in "Watchman Trail". */
    private static function mentions(string $text, string $name): bool
    {
        $stop = ['trail', 'trailhead', 'the', 'and', 'to', 'of', 'loop', 'hike', 'overlook', 'viewpoint', 'point', 'national', 'park', 'canyon', 'road', 'area'];
        $words = array_filter(preg_split('/[^a-z0-9]+/', strtolower($name)), fn ($w) => strlen($w) > 2 && ! in_array($w, $stop, true));
        if ($words === []) {
            return false;
        }
        $text = strtolower($text);

        return collect($words)->every(fn ($w) => preg_match('/\b'.preg_quote($w, '/').'\b/', $text));
    }

    /**
     * Why a dated NPS entry ("Celebration of Art Exhibition 2026") doesn't fit the trip, or null (T-200).
     * Fits when a year in the title is one of $years; with no trip date, when a year is not in the past.
     *
     * @param  string|int[]|null  $years  the trip day's date, the trip's years, or null when undated
     */
    public static function wrongYear(string $title, string|array|null $years): ?string
    {
        if (! preg_match_all('/(?<!\d)(20\d{2})(?!\d)/', $title, $m)) {
            return null;
        }
        $named = array_map('intval', $m[1]);
        if (is_string($years)) {
            $years = [(int) substr($years, 0, 4)];
        }
        if ($years === null) {
            return max($named) < (int) now()->format('Y') ? 'Dated '.max($named).' event: it is in the past.' : null;
        }

        return array_intersect($named, $years) === []
            ? 'Dated '.implode('/', array_unique($named)).' event, but the trip is in '.implode('/', $years).'.'
            : null;
    }

    private static function season(string $date): string
    {
        $m = (int) substr($date, 5, 2);

        return match (true) {
            $m >= 3 && $m <= 5 => 'Spring',
            $m >= 6 && $m <= 8 => 'Summer',
            $m >= 9 && $m <= 11 => 'Fall',
            default => 'Winter',
        };
    }

    private static function minutes(string $hhmm): ?int
    {
        return preg_match('/^(\d{1,2}):(\d{2})/', $hhmm, $m) ? (int) $m[1] * 60 + (int) $m[2] : null;
    }

    private static function clock(int $min): string
    {
        return sprintf('%02d:%02d', intdiv($min, 60) % 24, $min % 60);
    }

    private static function hm(int $min): string
    {
        return $min >= 60 ? intdiv($min, 60).' h '.($min % 60).' min' : "$min min";
    }
}
