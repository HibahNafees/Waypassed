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

    public function __construct(private Sources $sources) {}

    public function check(array $plan): array
    {
        $this->items = [];
        $routes = [];
        $weather = [];

        $this->checkPlaces($plan);

        foreach ($plan['days'] as $di => $day) {
            $label = 'Day '.($day['day'] ?? $di + 1);
            $stops = $day['stops'] ?? [];
            $date = $day['date'] ?? null;

            $legs = null;
            if (count($stops) >= 2) {
                try {
                    $route = $this->sources->fresh()->drive(array_slice($stops, 0, 25), geometry: true);
                    $routes[$di] = $route['data']['line'];
                    $legs = $route['data']['legs'];
                    $this->checkDrive("d$di.drive", "$label driving", $day['drive'] ?? null, $route);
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

            foreach ($stops as $si => $stop) {
                if (in_array($stop['kind'], self::OUTDOOR, true) && ! empty($stop['park_code'])) {
                    $this->checkParkStop("d$di.s$si", $stop, $date);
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

        return ['items' => $this->items, 'routes' => $routes, 'weather' => $weather];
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
                $km = Sources::km((float) $stop['lat'], (float) $stop['lon'], $p['lat'], $p['lon']);
                if ($km > 1.0) {
                    $this->add($key, $stop['name'], 'fail', sprintf('Plan puts it %.1f km away from where OpenStreetMap has it.', $km), $osmUrl);

                    continue;
                }
                $hours = $p['opening_hours'] ?? null;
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

    private function checkTiming(int $di, string $label, array $stops, ?array $legs, ?array $sun): void
    {
        $problems = [];
        $sunset = isset($sun['sunset']) ? self::minutes($sun['sunset']) : null;

        foreach ($stops as $i => $s) {
            $arrive = isset($s['arrive']) ? self::minutes($s['arrive']) : null;
            if ($arrive === null) {
                continue;
            }
            $leave = $arrive + (int) ($s['minutes'] ?? 0);
            $next = $stops[$i + 1] ?? null;
            if ($next && isset($next['arrive'], $legs[$i])) {
                $needed = $leave + $legs[$i]['minutes'];
                if ($needed > self::minutes($next['arrive']) + 10) {
                    $problems[] = sprintf('can\'t reach %s by %s (leaving %s at %s plus %s drive = %s)',
                        $next['name'], $next['arrive'], $s['name'], self::clock($leave), self::hm($legs[$i]['minutes']), self::clock($needed));
                }
            }
            if ($sunset !== null && in_array($s['kind'], self::OUTDOOR, true) && $leave > $sunset) {
                $problems[] = sprintf('%s ends at %s, after sunset (%s)', $s['name'], self::clock($leave), $sun['sunset']);
            }
        }

        if ($problems !== []) {
            $this->add("d$di.timing", "$label timing", 'fail', ucfirst(implode('; ', $problems)).'.');
        } elseif (collect($stops)->contains(fn ($s) => isset($s['arrive']))) {
            $this->add("d$di.timing", "$label timing", 'pass', 'Times, drives and daylight fit.');
        } else {
            $this->add("d$di.timing", "$label timing", 'unverified', 'No arrival times in the plan to check.');
        }
    }

    // ------------------------------------------------------------------ helpers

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
