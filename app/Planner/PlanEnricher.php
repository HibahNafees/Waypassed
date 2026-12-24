<?php

namespace App\Planner;

/**
 * Turns the model's draft plan into a full plan using code, not the model (T-188):
 * - each stop's `ref` (an id the model saw in the data) becomes coordinates, ids, url and source;
 * - each day's driving is calculated (OSRM) over its stops in order;
 * - each day's weather, sunrise and sunset are fetched for its date;
 * - arrival times are pushed later where the drive makes them impossible.
 * Facts a small model tends to get wrong are therefore never written by it.
 */
class PlanEnricher
{
    private const DEFAULT_MINUTES = [
        'start' => 0, 'airport' => 0, 'park' => 120, 'hike' => 150, 'viewpoint' => 30, 'sight' => 60,
        'restaurant' => 60, 'fuel' => 15, 'ev_charging' => 40, 'lodging' => 0, 'campground' => 0, 'other' => 30,
    ];

    /** @var list<string> */
    private array $problems = [];

    public function __construct(private ToolBox $tools) {}

    /** @return array{0: array, 1: list<string>} [enriched plan, problems the model must fix] */
    public function enrich(array $plan, ?string $startDate): array
    {
        $this->problems = [];
        $days = is_array($plan['days'] ?? null) ? array_values($plan['days']) : [];
        foreach ($days as $di => &$day) {
            $label = 'Day '.($day['day'] ?? $di + 1);
            $day['day'] = $di + 1;
            $day['stops'] = array_values(array_filter(is_array($day['stops'] ?? null) ? $day['stops'] : [], 'is_array'));
            foreach ($day['stops'] as $si => &$stop) {
                $this->resolveStop($stop, "$label stop ".($si + 1).' ('.($stop['name'] ?? '?').')');
            }
            unset($stop);
            $day['stops'] = self::nightLast($day['stops']);

            if ($startDate !== null) {
                $day['date'] = (new \DateTimeImmutable($startDate))->modify('+'.$di.' days')->format('Y-m-d');
            } elseif (! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($day['date'] ?? ''))) {
                unset($day['date']);
            }

            $located = array_values(array_filter($day['stops'], fn ($s) => isset($s['lat'], $s['lon'])));
            $legs = null;
            unset($day['drive'], $day['transit'], $day['ride']);
            if (($plan['travel_mode'] ?? 'car') === 'bike' && count($located) === count($day['stops']) && count($located) >= 2) {
                // T-244: bike trip: real bike routes with climbing (OpenRouteService) instead of driving.
                $r = $this->tools->call('bike_route', ['points' => array_map(fn ($s) => ['lat' => $s['lat'], 'lon' => $s['lon']], array_slice($located, 0, 50)),
                    'profile' => $plan['bike_profile'] ?? 'cycling-regular']);
                if ($r['error'] === null) {
                    $legs = $r['data']['legs'];
                    $day['ride'] = ['miles' => $r['data']['total_miles'], 'km' => $r['data']['total_km'], 'minutes' => $r['data']['total_minutes'],
                        'climb_ft' => $r['data']['climb_ft'], 'climb_m' => $r['data']['climb_m'], 'sources' => [$r['id']]];
                } else {
                    $this->problems[] = "$label: no bike route between its stops ({$r['error']}). Choose stops reachable by bike.";
                }
            } elseif (($plan['travel_mode'] ?? 'car') === 'car-free' && count($located) === count($day['stops']) && count($located) >= 2) {
                // T-238: no car: walking and transit estimates instead of driving.
                $legs = RoadTrip::cityLegs($day['stops']);
                $day['transit'] = RoadTrip::cityTotals($legs) + ['estimate' => true];
            } elseif (count($located) === count($day['stops']) && count($located) >= 2) {
                $r = $this->tools->call('drive_time', ['points' => array_map(fn ($s) => ['lat' => $s['lat'], 'lon' => $s['lon']], array_slice($located, 0, 25))]);
                if ($r['error'] === null) {
                    $legs = $r['data']['legs'];
                    $day['drive'] = ['miles' => $r['data']['total_miles'], 'minutes' => $r['data']['total_minutes'], 'sources' => [$r['id']]];
                } else {
                    $this->problems[] = "$label: no drivable route between its stops ({$r['error']}). Choose stops reachable by road.";
                }
            }

            unset($day['weather']);
            if (isset($day['date']) && $located !== []) {
                $anchor = collect($located)->first(fn ($s) => in_array($s['kind'] ?? '', ['park', 'hike', 'viewpoint'], true)) ?? $located[0];
                $r = $this->tools->call('weather', ['lat' => round($anchor['lat'], 3), 'lon' => round($anchor['lon'], 3), 'start_date' => $day['date'], 'end_date' => $day['date']]);
                if ($r['error'] === null && ($w = $r['data']['days'][0] ?? null)) {
                    $day['weather'] = array_filter([
                        'summary' => trim(sprintf('%s, high %s°F / low %s°F%s%s',
                            ucfirst($w['conditions'] ?? 'weather'), $w['high_f'] ?? '?', $w['low_f'] ?? '?',
                            isset($w['rain_chance_pct']) ? ", {$w['rain_chance_pct']}% chance of rain" : '',
                            str_starts_with($r['data']['kind'], 'typical') ? ' (typical for the date, not a forecast)' : '')),
                        'sunrise' => $w['sunrise'] ?? null,
                        'sunset' => $w['sunset'] ?? null,
                        'sources' => [$r['id']],
                    ], fn ($v) => $v !== null);
                }
            }

            $this->schedule($day['stops'], $legs, self::toMinutes($day['weather']['sunset'] ?? null));

            // T-238: "skip if short" sometimes lists refs (N13656590196): show the place's name instead.
            if (is_array($day['skip_if_short'] ?? null)) {
                $day['skip_if_short'] = array_values(array_filter(array_map(fn ($x) => is_string($x) ? $this->nameOf($x, $day['stops']) : null, $day['skip_if_short'])));
            }
        }
        unset($day);
        $plan['days'] = $days;

        $valid = fn ($ids) => array_values(array_filter((array) ($ids ?? []), fn ($id) => is_string($id) && isset($this->tools->evidence[$id])));
        foreach ($plan['budget'] ?? [] as $i => $b) {
            $plan['budget'][$i]['sources'] = $valid($b['sources'] ?? []);
            if (($b['basis'] ?? '') !== 'sourced' || $plan['budget'][$i]['sources'] === []) {
                $plan['budget'][$i]['basis'] = 'estimate';
            }
        }
        foreach ($plan['tips'] ?? [] as $i => $t) {
            $plan['tips'][$i] = is_array($t) ? ['text' => (string) ($t['text'] ?? ''), 'sources' => $valid($t['sources'] ?? [])] : ['text' => (string) $t, 'sources' => []];
        }

        return [$plan, $this->problems];
    }

    private function resolveStop(array &$stop, string $where): void
    {
        $stop['kind'] = in_array($stop['kind'] ?? '', PlanSchema::STOP_KINDS, true) ? $stop['kind'] : 'other';
        $ref = trim((string) ($stop['ref'] ?? ''));
        // Coordinates, ids, links and sources only ever come from the data, never from the model.
        unset($stop['lat'], $stop['lon'], $stop['sources'], $stop['url'], $stop['nps_id'], $stop['osm_ref'], $stop['park_code'], $stop['rec_id']);
        if ($ref === '') {
            $this->problems[] = "$where has no ref: every stop must use a ref from the DATA.";

            return;
        }
        $hit = $this->find($ref);
        if ($hit === null) {
            $this->problems[] = "$where: ref \"$ref\" is not in the DATA (or has no location). Use a ref exactly as listed.";

            return;
        }
        $stop = array_merge($stop, $hit);
        if (in_array($stop['kind'], ['restaurant', 'fuel', 'ev_charging', 'lodging'], true) && empty($stop['osm_ref'])) {
            $this->problems[] = "$where is a {$stop['kind']}: use a place ref (like N123 or W456) from nearby_places.";
        }
        if ($stop['kind'] === 'hike' && empty($stop['nps_id']) && empty($stop['osm_ref'])) {
            $this->problems[] = "$where is a hike: use a things_to_do ref from park_details.";
        }
    }

    /** A display name for a ref (or the text itself when it is not a ref). */
    private function nameOf(string $text, array $stops): string
    {
        $t = trim($text);
        foreach ($stops as $s) {
            if (($s['ref'] ?? null) === $t || ($s['osm_ref'] ?? null) === $t || ($s['nps_id'] ?? null) === $t) {
                return (string) $s['name'];
            }
        }
        foreach ($this->tools->evidence as $e) {
            if ($e['tool'] === 'campgrounds') {
                foreach ($e['data'] as $c) {
                    if ('rec:'.$c['rec_id'] === $t) {
                        return (string) $c['name'];
                    }
                }
            } elseif ($e['tool'] === 'nearby_places') {
                foreach ($e['data'] as $p) {
                    if (($p['osm_ref'] ?? null) === $t) {
                        return (string) ($p['name'] ?? $t);
                    }
                }
            } elseif ($e['tool'] === 'park_details') {
                foreach ($e['data']['things_to_do'] ?? [] as $x) {
                    if ($x['id'] === $t) {
                        return (string) $x['title'];
                    }
                }
            }
        }

        // An unresolved bare ref is meaningless to the traveler: drop it.
        return preg_match('/^([NWR]\d+|rec:\d+|camp:[a-z]+:\d+|[0-9A-F]{8}-[0-9A-F-]{27})$/i', $t) ? '' : $t;
    }

    /** @return array<string, mixed>|null fields to merge into the stop */
    private function find(string $ref): ?array
    {
        foreach ($this->tools->evidence as $id => $e) {
            $data = $e['data'];
            switch ($e['tool']) {
                case 'geocode':
                case 'city_details':
                    if ($ref === $id || preg_match('/^'.preg_quote($id, '/').'#(\d+)$/', $ref, $m)) {
                        $r = $data[(int) ($m[1] ?? 0)] ?? null;

                        // T-238: a geocoded place is a real OSM object too: keep its ref, so a hotel or restaurant
                        // found by name is accepted and gets the same existence and opening-hours checks.
                        // Not for cities and regions (boundary/..., place/...): they have no opening hours to check.
                        $area = preg_match('#^(boundary|place)/#', (string) ($r['kind'] ?? ''));

                        return $r ? array_filter(['lat' => $r['lat'], 'lon' => $r['lon'], 'osm_ref' => $area ? null : ($r['osm_ref'] ?? null), 'sources' => [$id]]) : null;
                    }
                    break;
                case 'campgrounds':
                    // T-245: Recreation.gov campground ("rec:272266").
                    foreach ($data as $c) {
                        if ('rec:'.$c['rec_id'] === $ref) {
                            return ['lat' => $c['lat'], 'lon' => $c['lon'], 'rec_id' => $c['rec_id'], 'kind' => 'campground', 'url' => $c['url'], 'sources' => [$id]];
                        }
                    }
                    break;
                case 'nearby_places':
                    foreach ($data as $p) {
                        if (($p['osm_ref'] ?? null) === $ref) {
                            return array_filter(['lat' => $p['lat'], 'lon' => $p['lon'], 'osm_ref' => $ref, 'url' => $p['website'] ?? null, 'sources' => [$id]]);
                        }
                    }
                    break;
                case 'park_details':
                    $code = $data['park_code'];
                    if ($ref === $code) {
                        return ['lat' => $data['lat'], 'lon' => $data['lon'], 'park_code' => $code, 'sources' => [$id]];
                    }
                    if (preg_match('/^camp:'.preg_quote($code, '/').':(\d+)$/', $ref, $m)) {
                        $c = $data['campgrounds'][(int) $m[1]] ?? null;

                        return $c && $c['lat'] !== null ? array_filter(['lat' => $c['lat'], 'lon' => $c['lon'], 'park_code' => $code, 'url' => $c['reservation_url'] ?? null, 'sources' => [$id]]) : null;
                    }
                    foreach ($data['things_to_do'] ?? [] as $t) {
                        if ($t['id'] === $ref) {
                            return $t['lat'] === null ? null
                                : ['lat' => $t['lat'], 'lon' => $t['lon'], 'park_code' => $code, 'nps_id' => $t['id'], 'url' => $t['url'] ?? null, 'sources' => [$id]];
                        }
                    }
                    break;
            }
        }

        return null;
    }

    /**
     * T-248: stargazing needs the dark: the last thing of the day, right before the overnight stop (or the way home).
     * One planned before 6:00 is a pre-dawn stop and stays where it is.
     */
    private static function nightLast(array $stops): array
    {
        $isNight = fn ($s) => FactChecker::isNight($s) && (self::toMinutes($s['arrive'] ?? null) ?? 720) >= 6 * 60;
        $night = array_values(array_filter($stops, $isNight));
        if ($night === []) {
            return $stops;
        }
        $rest = array_values(array_filter($stops, fn ($s) => ! $isNight($s)));
        $end = count($rest) > 1 && in_array($rest[count($rest) - 1]['kind'], ['lodging', 'campground', 'start', 'airport'], true) ? [array_pop($rest)] : [];

        return array_merge($rest, $night, $end);
    }

    /** Fill missing durations and arrival times; never let a stop start before the drive allows (OSRM + 10%, 5-min steps). */
    private function schedule(array &$stops, ?array $legs, ?int $sunset = null): void
    {
        $prevLeave = null;
        foreach ($stops as $i => &$s) {
            $s['minutes'] = isset($s['minutes']) && is_numeric($s['minutes']) ? max(0, (int) $s['minutes']) : self::DEFAULT_MINUTES[$s['kind']];
            $wanted = self::toMinutes($s['arrive'] ?? null);
            if ($i > 0 && FactChecker::isNight($s) && ($wanted ?? 720) >= 6 * 60) {
                // T-248: dark enough about 45 minutes after sunset; 20:30 when the date, so the sunset, is unknown.
                $wanted = max($wanted ?? 0, $sunset !== null ? (int) (ceil(($sunset + 45) / 5) * 5) : 20 * 60 + 30);
            }
            if ($prevLeave === null) {
                $arrive = $wanted ?? 8 * 60;
            } else {
                $leg = $legs[$i - 1]['minutes'] ?? null;
                $earliest = $leg === null ? $prevLeave : $prevLeave + (int) (ceil($leg * 1.1 / 5) * 5);
                $arrive = max($wanted ?? $earliest, $earliest);
            }
            $s['arrive'] = sprintf('%02d:%02d', intdiv($arrive, 60) % 24, $arrive % 60);
            $prevLeave = $arrive + $s['minutes'];
        }
    }

    private static function toMinutes(mixed $hhmm): ?int
    {
        return is_string($hhmm) && preg_match('/^(\d{1,2}):(\d{2})$/', trim($hhmm), $m) ? (int) $m[1] * 60 + (int) $m[2] : null;
    }
}
