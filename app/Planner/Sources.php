<?php

namespace App\Planner;

use App\Support\Vault;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Every live data source the planner may use. Each method returns
 * ['url' => public source URL (no keys), 'data' => normalized array].
 *
 * $fresh = true bypasses the cache: the fact checker uses it so a check
 * never passes on stale data.
 */
class Sources
{
    private const NPS = 'https://developer.nps.gov/api/v1';
    private const OSRM = 'https://router.project-osrm.org';
    private const NOMINATIM = 'https://nominatim.openstreetmap.org';

    // Public Overpass servers, tried in order: the main one is often "at capacity" (502/504) for a few seconds.
    private const OVERPASS = ['https://overpass-api.de/api/interpreter', 'https://overpass.private.coffee/api/interpreter', 'https://overpass.kumi.systems/api/interpreter'];

    /** Nominatim usage policy: at most 1 request per second. */
    private static float $lastNominatim = 0.0;

    public function __construct(private bool $fresh = false) {}

    public function fresh(): self
    {
        return new self(true);
    }

    // ---------------------------------------------------------------- places

    public function geocode(string $query): array
    {
        $params = ['q' => $query, 'format' => 'jsonv2', 'limit' => 3, 'addressdetails' => 0];
        $rows = $this->remember('geo:'.md5($query), 86400 * 30, fn () => $this->nominatim('/search', $params));

        return [
            'url' => self::NOMINATIM.'/search?'.http_build_query($params),
            'data' => array_map(fn ($r) => [
                'name' => $r['display_name'] ?? null,
                'lat' => (float) $r['lat'],
                'lon' => (float) $r['lon'],
                'kind' => ($r['category'] ?? '').'/'.($r['type'] ?? ''),
                'osm_ref' => self::osmRef($r),
            ], $rows),
        ];
    }

    /** Places near a point, from OpenStreetMap. $kind is an amenity/tourism value. */
    /** Kinds that are things to do: fetched 15 at a time, and unnamed ones dropped (T-195). */
    /** T-238: a city or town to spend time in: its best geocode match. Things to do around it are fetched by the planner. */
    public function city(string $query): array
    {
        $g = $this->geocode($query);
        if ($g['data'] === []) {
            throw new RuntimeException("No place found for '$query'.");
        }

        return ['url' => $g['url'], 'data' => [$g['data'][0]]];
    }

    public const ACTIVITY_KINDS = ['viewpoint', 'attraction', 'museum', 'trailhead', 'geyser', 'waterfall', 'hot_spring', 'peak', 'beach'];

    public function nearby(float $lat, float $lon, string $kind, float $radiusKm = 15, int $limit = 0): array
    {
        $limit = $limit > 0 ? $limit : (in_array($kind, self::ACTIVITY_KINDS, true) ? 15 : 8);
        $tag = self::PLACE_KINDS[$kind] ?? throw new RuntimeException("Unknown place kind '$kind'. Use one of: ".implode(', ', array_keys(self::PLACE_KINDS)));
        $dLat = $radiusKm / 111.0;
        $dLon = $radiusKm / (111.0 * max(cos(deg2rad($lat)), 0.1));
        // Nominatim takes only `amenity` as a structured filter; other categories need the
        // special-phrase form "[tourism=motel]" in q (a bare tourism=... param is rejected with 400).
        $params = [
            ...($tag[0] === 'amenity' ? ['amenity' => $tag[1]] : ['q' => "[{$tag[0]}={$tag[1]}]"]),
            'format' => 'jsonv2', 'limit' => min($limit, 20), 'bounded' => 1, 'extratags' => 1,
            'viewbox' => implode(',', array_map(fn ($v) => round($v, 4), [$lon - $dLon, $lat + $dLat, $lon + $dLon, $lat - $dLat])),
        ];
        $rows = $this->remember('near:'.md5(json_encode($params)), 86400 * 7, fn () => $this->nominatim('/search', $params));

        return [
            'url' => self::NOMINATIM.'/search?'.http_build_query($params),
            'data' => array_values(array_map(fn ($r) => self::place($r, $lat, $lon),
                array_filter($rows, fn ($r) => ($r['category'] ?? null) === $tag[0] && ($r['type'] ?? null) === $tag[1]
                    // An unnamed viewpoint or attraction comes back as its road address: useless as a stop.
                    && (($r['name'] ?? '') !== '' || ! in_array($kind, self::ACTIVITY_KINDS, true))))),
        ];
    }

    /** Re-read specific OSM objects (e.g. "N6482728685"); missing ones are absent from the result. */
    public function lookupOsm(array $refs): array
    {
        $refs = array_values(array_unique(array_filter($refs)));
        if ($refs === []) {
            return ['url' => null, 'data' => []];
        }
        $params = ['osm_ids' => implode(',', $refs), 'format' => 'jsonv2', 'extratags' => 1];
        $rows = $this->remember('osm:'.md5($params['osm_ids']), 86400, fn () => $this->nominatim('/lookup', $params));
        $out = [];
        foreach ($rows as $r) {
            $out[self::osmRef($r)] = self::place($r);
        }

        return ['url' => self::NOMINATIM.'/lookup?'.http_build_query($params), 'data' => $out];
    }

    public const PLACE_KINDS = [
        'restaurant' => ['amenity', 'restaurant'],
        'fast_food' => ['amenity', 'fast_food'],
        'cafe' => ['amenity', 'cafe'],
        'fuel' => ['amenity', 'fuel'],
        'ev_charging' => ['amenity', 'charging_station'],
        'hotel' => ['tourism', 'hotel'],
        'motel' => ['tourism', 'motel'],
        'campground' => ['tourism', 'camp_site'],
        'viewpoint' => ['tourism', 'viewpoint'],
        'attraction' => ['tourism', 'attraction'],
        'museum' => ['tourism', 'museum'],
        'supermarket' => ['shop', 'supermarket'],
        // Natural features and trail starts (T-195): fetched around parks so days have real things to do.
        'trailhead' => ['highway', 'trailhead'],
        'geyser' => ['natural', 'geyser'],
        'waterfall' => ['waterway', 'waterfall'],
        'hot_spring' => ['natural', 'hot_spring'],
        'peak' => ['natural', 'peak'],
        'beach' => ['natural', 'beach'],
    ];

    // ------------------------------------------------------------- NPS parks

    public function searchParks(?string $query = null, ?string $stateCode = null): array
    {
        $params = array_filter(['q' => $query, 'stateCode' => $stateCode, 'limit' => 20,
            'fields' => '', 'sort' => '-relevanceScore']);
        $json = $this->remember('nps:search:'.md5(json_encode($params)), 86400 * 7, fn () => $this->nps('/parks', $params));

        return [
            'url' => self::NPS.'/parks?'.http_build_query($params),
            'data' => array_map(fn ($p) => [
                'park_code' => $p['parkCode'],
                'name' => $p['fullName'],
                'designation' => $p['designation'],
                'states' => $p['states'],
                'lat' => (float) $p['latitude'],
                'lon' => (float) $p['longitude'],
                'url' => $p['url'],
            ], $json['data'] ?? []),
        ];
    }

    /** Park facts, fees, hours, hikes and other things to do, campgrounds, and CURRENT alerts. */
    public function parkDetails(string $parkCode): array
    {
        $parkCode = strtolower($parkCode);
        $park = $this->remember("nps:park:$parkCode", 86400 * 7, fn () => $this->nps('/parks', ['parkCode' => $parkCode]))['data'][0]
            ?? throw new RuntimeException("No NPS park with code '$parkCode'.");
        $todo = $this->remember("nps:todo:$parkCode", 86400 * 7, fn () => $this->nps('/thingstodo', ['parkCode' => $parkCode, 'limit' => 60]));
        $camps = $this->remember("nps:camp:$parkCode", 86400 * 7, fn () => $this->nps('/campgrounds', ['parkCode' => $parkCode, 'limit' => 30]));

        return [
            'url' => $park['url'],
            'data' => [
                'park_code' => $parkCode,
                'name' => $park['fullName'],
                'lat' => (float) $park['latitude'],
                'lon' => (float) $park['longitude'],
                'states' => $park['states'],
                'entrance_fees' => array_map(fn ($f) => ['title' => $f['title'], 'cost_usd' => (float) $f['cost']], $park['entranceFees'] ?? []),
                'hours' => array_map(fn ($h) => ['name' => $h['name'], 'description' => self::clip($h['description'], 300)], $park['operatingHours'] ?? []),
                'weather_info' => self::clip($park['weatherInfo'] ?? '', 400),
                'things_to_do' => array_map(fn ($t) => [
                    'id' => $t['id'],
                    'title' => $t['title'],
                    'activities' => array_column($t['activities'] ?? [], 'name'),
                    'duration' => $t['duration'] ?: null,
                    'season' => $t['season'] ?? [],
                    'reservation_required' => ($t['isReservationRequired'] ?? 'false') === 'true',
                    'lat' => $t['latitude'] !== '' ? (float) $t['latitude'] : null,
                    'lon' => $t['longitude'] !== '' ? (float) $t['longitude'] : null,
                    'summary' => self::clip($t['shortDescription'] ?? '', 280),
                    'url' => $t['url'],
                ], $todo['data'] ?? []),
                'campgrounds' => array_map(fn ($c) => [
                    'name' => $c['name'],
                    'lat' => $c['latitude'] !== '' ? (float) $c['latitude'] : null,
                    'lon' => $c['longitude'] !== '' ? (float) $c['longitude'] : null,
                    'reservation_url' => $c['reservationUrl'] ?: null,
                    'reservation_info' => self::clip($c['reservationInfo'] ?? '', 200),
                    'fees' => array_map(fn ($f) => ['title' => $f['title'], 'cost_usd' => (float) $f['cost']], $c['fees'] ?? []),
                ], $camps['data'] ?? []),
                'alerts' => $this->parkAlerts($parkCode)['data'],
            ],
        ];
    }

    public function parkAlerts(string $parkCode): array
    {
        $parkCode = strtolower($parkCode);
        // Alerts change daily: short cache, and none at all when checking.
        $json = $this->remember("nps:alerts:$parkCode", 3600, fn () => $this->nps('/alerts', ['parkCode' => $parkCode, 'limit' => 50]));

        return [
            'url' => "https://www.nps.gov/$parkCode/planyourvisit/conditions.htm",
            'data' => array_map(fn ($a) => [
                'category' => $a['category'],
                'title' => $a['title'],
                'description' => self::clip($a['description'], 400),
                'url' => $a['url'] ?: null,
            ], $json['data'] ?? []),
        ];
    }

    // ---------------------------------------------------------------- routing

    /**
     * Driving legs between consecutive points. Each point: ['lat' => , 'lon' => ].
     * With $geometry, also returns the route line (lon,lat pairs) for maps and GPX.
     */
    public function drive(array $points, bool $geometry = false): array
    {
        if (count($points) < 2 || count($points) > 25) {
            throw new RuntimeException('drive needs between 2 and 25 points.');
        }
        $coords = implode(';', array_map(fn ($p) => round((float) $p['lon'], 5).','.round((float) $p['lat'], 5), $points));
        $query = $geometry ? 'overview=full&geometries=geojson' : 'overview=false';
        $url = self::OSRM."/route/v1/driving/$coords?$query";
        $json = $this->remember('osrm:'.md5($url), 86400 * 7, fn () => $this->http()->get($url)->throw()->json());
        if (($json['code'] ?? '') !== 'Ok') {
            throw new RuntimeException('No drivable route: '.($json['message'] ?? $json['code'] ?? 'unknown'));
        }
        $route = $json['routes'][0];
        $data = [
            'total_miles' => round($route['distance'] / 1609.344, 1),
            'total_minutes' => (int) round($route['duration'] / 60),
            'legs' => array_map(fn ($l) => [
                'miles' => round($l['distance'] / 1609.344, 1),
                'minutes' => (int) round($l['duration'] / 60),
            ], $route['legs']),
            'note' => 'Drive times are free-flow estimates (OSRM, OpenStreetMap roads); real trips run 10-20% longer with stops and traffic.',
        ];
        if ($geometry) {
            $data['line'] = $route['geometry']['coordinates'];
        }

        return ['url' => $url, 'data' => $data];
    }

    public const BIKE_PROFILES = ['cycling-regular', 'cycling-road', 'cycling-mountain', 'cycling-electric'];

    /**
     * T-244: bike legs between consecutive points, from OpenRouteService (HeiGIT), with climbing.
     * With $geometry, also returns the route line as [lon, lat, elevation m] for maps and GPX.
     */
    public function bike(array $points, string $profile = 'cycling-regular', bool $geometry = false): array
    {
        if (count($points) < 2 || count($points) > 50) {
            throw new RuntimeException('bike_route needs between 2 and 50 points.');
        }
        $profile = in_array($profile, self::BIKE_PROFILES, true) ? $profile : 'cycling-regular';
        $key = Vault::get('ors', 'api_key', 'ORS_API_KEY');
        if (! $key) {
            throw new RuntimeException('Bike routing is not set up (no OpenRouteService key).');
        }
        $coords = array_map(fn ($p) => [round((float) $p['lon'], 5), round((float) $p['lat'], 5)], array_values($points));
        $api = rtrim((string) config('planner.ors_url'), '/')."/v2/directions/$profile/geojson";
        $json = $this->remember('ors:'.md5($api.json_encode($coords)), 86400 * 7, function () use ($api, $coords, $key) {
            $r = Http::withUserAgent(config('planner.user_agent'))->accept('application/geo+json, application/json')->timeout(40)
                ->retry(2, 1500, fn ($e) => $e instanceof ConnectionException || ($e instanceof RequestException && $e->response->serverError()), throw: false)
                ->withHeaders(['Authorization' => $key])
                ->post($api, ['coordinates' => $coords, 'elevation' => true]); // instructions stay on: per-leg segments only come with them
            if ($r->status() === 429) {
                throw new RuntimeException('Bike routing is busy (daily limit reached); try again later.');
            }
            $j = $r->json();
            if (isset($j['error'])) {
                throw new RuntimeException('No bike route: '.(is_array($j['error']) ? ($j['error']['message'] ?? 'unknown') : $j['error']));
            }
            $r->throw();
            foreach ($j['features'][0]['properties']['segments'] ?? [] as $i => $seg) {
                unset($j['features'][0]['properties']['segments'][$i]['steps']); // turn-by-turn text: not used, keeps the cache small
            }

            return $j;
        });
        $f = $json['features'][0] ?? null;
        if ($f === null) {
            throw new RuntimeException('No bike route found.');
        }
        $p = $f['properties'];
        $m = (float) ($p['summary']['distance'] ?? 0);
        // T-247: OpenRouteService's own ascent adds up elevation noise; measure climbing on the smoothed profile, leg by leg.
        $line = $f['geometry']['coordinates'] ?? [];
        $way = $p['way_points'] ?? [];
        $climbs = [];
        foreach ($p['segments'] ?? [] as $i => $l) {
            $part = isset($way[$i], $way[$i + 1]) ? array_slice($line, $way[$i], $way[$i + 1] - $way[$i] + 1) : [];
            $climbs[] = self::climb($part) ?? [(float) ($l['ascent'] ?? 0), (float) ($l['descent'] ?? 0)];
        }
        $climb = array_sum(array_column($climbs, 0));
        $data = [
            'profile' => $profile,
            'total_km' => round($m / 1000, 1),
            'total_miles' => round($m / 1609.344, 1),
            'total_minutes' => (int) round(($p['summary']['duration'] ?? 0) / 60),
            'climb_m' => (int) round($climb),
            'climb_ft' => (int) round($climb * 3.28084),
            'descent_m' => (int) round(array_sum(array_column($climbs, 1))),
            'legs' => array_map(fn ($l, $c) => [
                'km' => round(($l['distance'] ?? 0) / 1000, 1),
                'miles' => round(($l['distance'] ?? 0) / 1609.344, 1),
                'minutes' => (int) round(($l['duration'] ?? 0) / 60),
                'climb_m' => (int) round($c[0]),
            ], $p['segments'] ?? [], $climbs),
            'note' => 'Riding time at a steady pace on OpenStreetMap roads and paths, with elevation (OpenRouteService); add time for breaks, wind and a loaded bike.',
        ];
        if ($geometry) {
            $data['line'] = array_map(fn ($c) => isset($c[2]) ? [$c[0], $c[1], round((float) $c[2], 1)] : [$c[0], $c[1]], $line);
        }
        $a = $coords[0];
        $b = $coords[count($coords) - 1];

        // A page the traveler can open: the same start and end on openstreetmap.org (bicycle). Times come from OpenRouteService.
        return ['url' => "https://www.openstreetmap.org/directions?engine=fossgis_valhalla_bicycle&route={$a[1]},{$a[0]};{$b[1]},{$b[0]}", 'data' => $data];
    }

    /**
     * T-247: climb and descent in meters along [lon, lat, elevation] points: resampled every 50 m, median over 500 m,
     * and only rises or falls of 5 m or more count. Null when the line has no elevation.
     *
     * @return array{0: float, 1: float}|null
     */
    public static function climb(array $line): ?array
    {
        $pts = [];
        $d = 0.0;
        $prev = null;
        foreach ($line as $p) {
            if (! isset($p[2])) {
                return null;
            }
            $d += $prev === null ? 0 : 1000 * self::km((float) $prev[1], (float) $prev[0], (float) $p[1], (float) $p[0]);
            $pts[] = [$d, (float) $p[2]];
            $prev = $p;
        }
        if (count($pts) < 2) {
            return null;
        }
        $ele = [];
        for ($x = 0.0, $j = 0; $x < $d + 50; $x += 50) {
            $at = min($x, $d); // the end point always counts
            while ($j < count($pts) - 2 && $pts[$j + 1][0] < $at) {
                $j++;
            }
            [[$x0, $y0], [$x1, $y1]] = [$pts[$j], $pts[$j + 1]];
            $ele[] = $x1 > $x0 ? $y0 + ($y1 - $y0) * ($at - $x0) / ($x1 - $x0) : $y1;
        }
        $up = $down = 0.0;
        $ref = null;
        foreach (array_keys($ele) as $i) {
            $half = min(5, $i, count($ele) - 1 - $i); // narrower window near the ends, so they are not cut off
            $w = array_slice($ele, $i - $half, 2 * $half + 1);
            sort($w);
            $y = $w[$half];
            $ref ??= $y;
            if (abs($y - $ref) >= 5) {
                $y > $ref ? $up += $y - $ref : $down += $ref - $y;
                $ref = $y;
            }
        }

        return [$up, $down];
    }

    /** T-245: Recreation.gov campgrounds (national parks, forests, lakes...) near a point, nearest first. */
    public function campgrounds(float $lat, float $lon, float $radiusMiles = 25): array
    {
        $radiusMiles = max(1, min($radiusMiles, 50));
        $params = ['latitude' => round($lat, 4), 'longitude' => round($lon, 4), 'radius' => $radiusMiles, 'limit' => 50];
        $json = $this->remember('ridb:'.md5(json_encode($params)), 86400, fn () => $this->ridb('/facilities', $params));
        $list = [];
        foreach ($json['RECDATA'] ?? [] as $f) {
            $flat = (float) ($f['FacilityLatitude'] ?? 0);
            $flon = (float) ($f['FacilityLongitude'] ?? 0);
            if (($f['FacilityTypeDescription'] ?? '') !== 'Campground' || ($f['Enabled'] ?? true) === false || ($flat == 0.0 && $flon == 0.0)) {
                continue;
            }
            $list[] = [
                'rec_id' => (string) $f['FacilityID'],
                'name' => self::recName((string) $f['FacilityName']),
                'lat' => $flat,
                'lon' => $flon,
                'km_away' => round(self::km($lat, $lon, $flat, $flon), 1),
                'reservable' => (bool) ($f['Reservable'] ?? false),
                'url' => self::recUrl((string) $f['FacilityID']),
            ];
        }
        usort($list, fn ($a, $b) => $a['km_away'] <=> $b['km_away']);

        return ['url' => 'https://www.recreation.gov/search?inventory_type=camping&lat='.round($lat, 4).'&lng='.round($lon, 4), 'data' => array_slice($list, 0, 15)];
    }

    /** T-245: one Recreation.gov campground, or data null when it is no longer listed. */
    public function campground(string $recId): array
    {
        $f = $this->remember('ridb:f:'.$recId, 86400, fn () => $this->ridb('/facilities/'.rawurlencode($recId), []));
        $ok = ($f['FacilityID'] ?? '') !== '' && ($f['Enabled'] ?? false) !== false;

        return ['url' => self::recUrl($recId), 'data' => $ok ? [
            'rec_id' => (string) $f['FacilityID'],
            'name' => self::recName((string) ($f['FacilityName'] ?? '')),
            'type' => $f['FacilityTypeDescription'] ?? null,
            'reservable' => (bool) ($f['Reservable'] ?? false),
        ] : null];
    }

    public static function recUrl(string $recId): string
    {
        return 'https://www.recreation.gov/camping/campgrounds/'.rawurlencode($recId);
    }

    /** "SOUTH CAMPGROUND (UT)" -> "South Campground". */
    public static function recName(string $name): string
    {
        $n = trim(preg_replace('/\s*\([A-Z]{2}\)\s*$/', '', $name));

        return $n === strtoupper($n) ? ucwords(strtolower($n), " -/(") : $n;
    }

    /**
     * Gas stations near a route line ([lon, lat] pairs), from OpenStreetMap via Overpass (T-234).
     */
    public function fuelAlong(array $line, int $radiusM = 2500): array
    {
        $pts = RoadTrip::sample($line, 3.0);
        if (count($pts) < 2) {
            return ['url' => null, 'data' => []];
        }
        // A chain of small boxes along the route (about 40 km of road each, padded by the radius). Box queries come
        // straight from the server's index; a corridor ("around" a line) query is far slower and often times out.
        // Stations in a box but too far from the road are dropped later (RoadTrip::fuelGaps).
        $pad = $radiusM / 111000;
        $boxes = [];
        foreach (array_chunk($pts, 14) as $chunk) {
            $lats = array_column($chunk, 1);
            $lons = array_column($chunk, 0);
            $padLon = $pad / max(cos(deg2rad($lats[0])), 0.2);
            $boxes[] = sprintf('nwr["amenity"="fuel"](%.4f,%.4f,%.4f,%.4f);', min($lats) - $pad, min($lons) - $padLon, max($lats) + $pad, max($lons) + $padLon);
        }
        $query = '[out:json][timeout:25];('.implode('', $boxes).');out center tags;';
        $json = $this->remember('fuel:'.md5($query), 86400 * 7, function () use ($query) {
            // Busy servers usually free up within seconds: two more passes, 3 s then 6 s apart.
            foreach ([0, 3, 6] as $pause) {
                sleep($pause);
                foreach (self::OVERPASS as $server) {
                    try {
                        $r = Http::withUserAgent(config('planner.user_agent'))->acceptJson()->timeout(20)->asForm()->post($server, ['data' => $query]);
                        if ($r->successful() && is_array($r->json('elements'))) {
                            return $r->json();
                        }
                    } catch (\Illuminate\Http\Client\ConnectionException) {
                        // timed out or unreachable: try the next server
                    }
                }
            }
            throw new RuntimeException('the free gas-station map service (Overpass) is busy right now');
        });
        $data = [];
        foreach ($json['elements'] ?? [] as $e) {
            $c = isset($e['center']) ? $e['center'] : $e;
            if (! isset($c['lat'], $c['lon'])) {
                continue;
            }
            $t = $e['tags'] ?? [];
            $data[] = [
                'osm_ref' => strtoupper($e['type'][0]).$e['id'],
                'name' => $t['name'] ?? $t['brand'] ?? 'Gas station',
                'lat' => (float) $c['lat'], 'lon' => (float) $c['lon'],
                'place' => $t['addr:city'] ?? null,
            ];
        }

        return ['url' => 'https://www.openstreetmap.org/#map=8/'.round($pts[intdiv(count($pts), 2)][1], 3).'/'.round($pts[intdiv(count($pts), 2)][0], 3), 'data' => $data];
    }

    /**
     * A park's outline from the NPS boundary data: a list of polygons, each a list of rings of [lon, lat] (T-235).
     * Empty when the NPS has no boundary for the code.
     */
    public function parkBoundary(string $parkCode): array
    {
        $parkCode = strtolower($parkCode);
        $json = $this->remember("nps:boundary:$parkCode", 86400 * 30, fn () => $this->nps('/mapdata/parkboundaries/'.$parkCode, []));
        $polys = [];
        foreach ($json['features'] ?? [] as $f) {
            $g = $f['geometry'] ?? null;
            if (($g['type'] ?? '') === 'Polygon') {
                $polys[] = $g['coordinates'];
            } elseif (($g['type'] ?? '') === 'MultiPolygon') {
                array_push($polys, ...$g['coordinates']);
            }
        }

        return $polys;
    }

    /** The town or county around a point, for naming an unnamed place ("near Salina"); null if unknown. */
    public function townNear(float $lat, float $lon): ?string
    {
        $params = ['lat' => round($lat, 3), 'lon' => round($lon, 3), 'format' => 'jsonv2', 'zoom' => 10];
        try {
            $r = $this->remember('rev:'.md5(json_encode($params)), 86400 * 30, fn () => $this->nominatim('/reverse', $params));
        } catch (\Throwable) {
            return null;
        }
        $a = $r['address'] ?? [];

        return $a['city'] ?? $a['town'] ?? $a['village'] ?? $a['hamlet'] ?? $a['county'] ?? null;
    }

    /** A park's full name ("Zion National Park"), from the same NPS record park_details uses; null if unknown. */
    public function parkName(string $parkCode): ?string
    {
        $parkCode = strtolower($parkCode);
        try {
            return $this->remember("nps:park:$parkCode", 86400 * 7, fn () => $this->nps('/parks', ['parkCode' => $parkCode]))['data'][0]['fullName'] ?? null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Driving minutes between every pair of points (OSRM table). Each point: ['lat' => , 'lon' => ].
     *
     * @return array{url: string, data: list<list<?float>>}
     */
    public function driveMatrix(array $points): array
    {
        if (count($points) < 2 || count($points) > 12) {
            throw new RuntimeException('driveMatrix needs between 2 and 12 points.');
        }
        $coords = implode(';', array_map(fn ($p) => round((float) $p['lon'], 5).','.round((float) $p['lat'], 5), $points));
        $url = self::OSRM."/table/v1/driving/$coords?annotations=duration";
        $json = $this->remember('osrm:'.md5($url), 86400 * 7, fn () => $this->http()->get($url)->throw()->json());
        if (($json['code'] ?? '') !== 'Ok') {
            throw new RuntimeException('No drive matrix: '.($json['message'] ?? $json['code'] ?? 'unknown'));
        }

        return ['url' => $url, 'data' => array_map(fn ($row) => array_map(fn ($s) => $s === null ? null : $s / 60, $row), $json['durations'])];
    }

    // ---------------------------------------------------------------- weather

    /** Forecast when the dates are within 15 days; otherwise the same dates last year, labeled as typical. */
    public function weather(float $lat, float $lon, string $startDate, string $endDate): array
    {
        $start = new \DateTimeImmutable($startDate);
        $end = new \DateTimeImmutable($endDate);
        $tripStart = $start;
        $today = new \DateTimeImmutable('today');
        $forecast = $end <= $today->modify('+15 days') && $start >= $today;
        if (! $forecast) {
            $start = $start->modify('-1 year');
            $end = $end->modify('-1 year');
            while ($end >= $today) {
                $start = $start->modify('-1 year');
                $end = $end->modify('-1 year');
            }
        }
        $base = $forecast ? 'https://api.open-meteo.com/v1/forecast' : 'https://archive-api.open-meteo.com/v1/archive';
        $daily = $forecast
            ? 'temperature_2m_max,temperature_2m_min,precipitation_probability_max,weather_code,wind_speed_10m_max,sunrise,sunset'
            : 'temperature_2m_max,temperature_2m_min,precipitation_sum,weather_code,wind_speed_10m_max,sunrise,sunset';
        $url = $base.'?'.http_build_query([
            'latitude' => round($lat, 3), 'longitude' => round($lon, 3), 'daily' => $daily,
            'temperature_unit' => 'fahrenheit', 'wind_speed_unit' => 'mph', 'precipitation_unit' => 'inch',
            'timezone' => 'auto', 'start_date' => $start->format('Y-m-d'), 'end_date' => $end->format('Y-m-d'),
        ]);
        $json = $this->remember('wx:'.md5($url), $forecast ? 3 * 3600 : 86400 * 30, fn () => $this->http()->get($url)->throw()->json());
        $d = $json['daily'];
        $days = [];
        foreach ($d['time'] as $i => $date) {
            // T-250: Open-Meteo writes every date in today's UTC offset, so summer times asked for in winter are an hour early.
            // Shift them to the clock in force on the trip's own date.
            $shift = 0;
            if (isset($json['timezone'], $json['utc_offset_seconds'])) {
                $noon = new \DateTimeImmutable($tripStart->modify("+$i days")->format('Y-m-d').' 12:00', new \DateTimeZone($json['timezone']));
                $shift = $noon->getOffset() - (int) $json['utc_offset_seconds'];
            }
            $days[] = array_filter([
                'date' => $date,
                'high_f' => $d['temperature_2m_max'][$i] ?? null,
                'low_f' => $d['temperature_2m_min'][$i] ?? null,
                'rain_chance_pct' => $d['precipitation_probability_max'][$i] ?? null,
                'precip_in' => $d['precipitation_sum'][$i] ?? null,
                'max_wind_mph' => $d['wind_speed_10m_max'][$i] ?? null,
                'conditions' => self::WMO[$d['weather_code'][$i] ?? -1] ?? null,
                'sunrise' => self::shiftClock($d['sunrise'][$i] ?? null, $shift),
                'sunset' => self::shiftClock($d['sunset'][$i] ?? null, $shift),
            ], fn ($v) => $v !== null && $v !== '');
        }

        return ['url' => $url, 'data' => [
            'kind' => $forecast ? 'forecast' : 'typical (same dates in '.$start->format('Y').', not a forecast)',
            'timezone' => $json['timezone'] ?? null,
            'days' => $days,
        ]];
    }

    /** "2026-05-12T19:31" moved by some seconds, as "20:31"; null when there is no time (polar day or night). */
    private static function shiftClock(?string $iso, int $seconds): ?string
    {
        return $iso !== null && strlen($iso) >= 16 ? (new \DateTimeImmutable($iso, new \DateTimeZone('UTC')))->modify("$seconds seconds")->format('H:i') : null;
    }

    private const WMO = [0 => 'clear', 1 => 'mostly clear', 2 => 'partly cloudy', 3 => 'overcast', 45 => 'fog', 48 => 'fog',
        51 => 'light drizzle', 53 => 'drizzle', 55 => 'heavy drizzle', 61 => 'light rain', 63 => 'rain', 65 => 'heavy rain',
        66 => 'freezing rain', 67 => 'freezing rain', 71 => 'light snow', 73 => 'snow', 75 => 'heavy snow', 77 => 'snow grains',
        80 => 'showers', 81 => 'showers', 82 => 'violent showers', 85 => 'snow showers', 86 => 'snow showers',
        95 => 'thunderstorm', 96 => 'thunderstorm with hail', 99 => 'thunderstorm with hail'];

    // ---------------------------------------------------------------- links

    /** True when the URL answers with a non-error status. */
    public function linkWorks(string $url): bool
    {
        try {
            $r = $this->http()->withOptions(['allow_redirects' => ['max' => 5]])->head($url);
            if ($r->status() === 405 || $r->status() === 403) {
                $r = $this->http()->withOptions(['allow_redirects' => ['max' => 5]])->get($url);
            }

            return $r->status() < 400;
        } catch (\Throwable) {
            return false;
        }
    }

    // ---------------------------------------------------------------- plumbing

    private function http(): PendingRequest
    {
        return Http::withUserAgent(config('planner.user_agent'))->acceptJson()->timeout(30)->retry(2, 1500, throw: false);
    }

    private function nps(string $path, array $params): array
    {
        $key = Vault::get('nps', 'api_key', 'NPS_API_KEY') ?? 'DEMO_KEY';
        $r = $this->http()->get(self::NPS.$path, $params + ['api_key' => $key]);
        if ($r->status() === 429) {
            throw new RuntimeException('NPS API rate limit reached'.($key === 'DEMO_KEY' ? ' (using DEMO_KEY: add a free NPS key to the vault)' : '').'.');
        }

        return $r->throw()->json();
    }

    private function ridb(string $path, array $params): array
    {
        $key = Vault::get('ridb', 'api_key', 'RIDB_API_KEY');
        if (! $key) {
            throw new RuntimeException('Campground data is not set up (no Recreation.gov key).');
        }
        $r = $this->http()->withHeaders(['apikey' => $key])->get(rtrim((string) config('planner.ridb_url'), '/').$path, $params);
        if ($r->status() === 429) {
            throw new RuntimeException('Recreation.gov is busy; try again in a minute.');
        }

        return $r->throw()->json() ?? [];
    }

    private function nominatim(string $path, array $params): array
    {
        $wait = 1.05 - (microtime(true) - self::$lastNominatim);
        if ($wait > 0) {
            usleep((int) ($wait * 1e6));
        }
        try {
            return $this->http()->get(self::NOMINATIM.$path, $params)->throw()->json() ?? [];
        } finally {
            self::$lastNominatim = microtime(true);
        }
    }

    private function remember(string $key, int $ttl, \Closure $fetch): mixed
    {
        if ($this->fresh) {
            $value = $fetch();
            Cache::put($key, $value, $ttl);

            return $value;
        }

        return Cache::remember($key, $ttl, $fetch);
    }

    private static function place(array $r, ?float $fromLat = null, ?float $fromLon = null): array
    {
        $x = $r['extratags'] ?? [];
        $p = [
            'osm_ref' => self::osmRef($r),
            'name' => $r['name'] ?: ($r['display_name'] ?? null),
            'kind' => ($r['category'] ?? '').'/'.($r['type'] ?? ''),
            'lat' => (float) $r['lat'],
            'lon' => (float) $r['lon'],
            'address' => self::clip($r['display_name'] ?? '', 140),
            'opening_hours' => $x['opening_hours'] ?? null,
            'cuisine' => $x['cuisine'] ?? null,
            'website' => $x['website'] ?? $x['contact:website'] ?? null,
            'disused' => isset($x['disused']) || isset($x['abandoned']) || ($x['opening_hours'] ?? '') === 'closed',
        ];
        if ($fromLat !== null) {
            $p['km_away'] = round(self::km($fromLat, $fromLon, $p['lat'], $p['lon']), 1);
        }

        return array_filter($p, fn ($v) => $v !== null);
    }

    private static function osmRef(array $r): ?string
    {
        $t = strtoupper(substr($r['osm_type'] ?? '', 0, 1));

        return $t !== '' && isset($r['osm_id']) ? $t.$r['osm_id'] : null;
    }

    public static function km(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;

        return 6371 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    private static function clip(string $s, int $n): string
    {
        $s = trim(preg_replace('/\s+/', ' ', strip_tags($s)));

        return mb_strlen($s) > $n ? mb_substr($s, 0, $n - 1).'…' : $s;
    }
}
