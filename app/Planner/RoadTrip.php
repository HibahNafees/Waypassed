<?php

namespace App\Planner;

/**
 * Road-trip rules (T-234), as pure functions so they are easy to test:
 * - the traveler's own daily driving limit, read from the request ("max 4 hours of driving a day");
 * - long stretches of a day's route with no gas station near the road;
 * - the shortest order to visit several parks between a fixed start and end.
 */
class RoadTrip
{
    /**
     * Daily driving limits written in the request, or nulls.
     *
     * @return array{minutes: ?int, miles: ?int}
     */
    public static function limits(string $request): array
    {
        $t = strtolower(str_replace(['½', '-'], ['.5', ' '], $request));
        $perDay = '(?:a|per|each|every|\/)\s*day|daily|a\s+day|\/\s*day';
        $num = '(\d+(?:\.\d+)?|one|two|three|four|five|six|seven|eight|nine|ten)';
        $words = ['one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10];
        $n = fn ($v) => is_numeric($v) ? (float) $v : (float) $words[$v];

        $minutes = $miles = null;
        // "max 4 hours of driving a day", "no more than 5 hrs driving per day", "4h/day of driving", "drive under 3 hours a day"
        $cap = '(?:max(?:imum)?|at\s+most|no\s+more\s+than|not\s+more\s+than|under|less\s+than|up\s+to|limit(?:ed)?\s+(?:to|of)?|only)';
        if (preg_match('/'.$cap.'\s*'.$num.'\s*(?:h|hr|hrs|hours?)\b(?:\s+(?:of\s+)?(?:driving|drive|in\s+the\s+car|behind\s+the\s+wheel))?\s*(?:'.$perDay.')/', $t, $m)
            || preg_match('/(?:driv\w*|drive)\s+'.$cap.'\s*'.$num.'\s*(?:h|hr|hrs|hours?)\b\s*(?:'.$perDay.')/', $t, $m)
            || preg_match('/'.$num.'\s*(?:h|hr|hrs|hours?)\s+(?:of\s+)?(?:driving|drive)\s+(?:max|at\s+most)\s*(?:'.$perDay.')?/', $t, $m)) {
            $minutes = (int) round($n($m[1]) * 60);
        }
        if (preg_match('/'.$cap.'\s*'.$num.'\s*(?:mi|miles?)\b(?:\s+(?:of\s+)?(?:driving|drive))?\s*(?:'.$perDay.')/', $t, $m)
            || preg_match('/(?:driv\w*|drive)\s+'.$cap.'\s*'.$num.'\s*(?:mi|miles?)\b\s*(?:'.$perDay.')/', $t, $m)) {
            $miles = (int) round($n($m[1]));
        }

        return [
            'minutes' => $minutes !== null && $minutes >= 30 && $minutes <= 16 * 60 ? $minutes : null,
            'miles' => $miles !== null && $miles >= 20 && $miles <= 1200 ? $miles : null,
        ];
    }

    /** T-238: the traveler won't drive ("no car", "public transport", "on foot"...). */
    public static function carFree(string $request): bool
    {
        return (bool) preg_match('/\b(no car|without (?:a )?car|car[- ]?free|car[- ]?less|public (?:transport|transit|transportation)|by (?:subway|metro|train|tram|bus)|on foot|walk(?:ing)? only|(?:we|i)(?:\'ll| will) walk|(?:don\'t|do not|won\'t|will not|not) (?:be )?driv(?:e|ing)|no driving|no rental car)\b/i', $request);
    }

    /**
     * T-244: the traveler rides a bike between stops ("bike tour", "by bike", "bikepacking"...). A car trip that only
     * mentions renting bikes for an afternoon is not a bike trip.
     */
    public static function bike(string $request): bool
    {
        $strong = '/\b(bike ?packing|bike[- ]?touring|cycle[- ]?touring|bicycle touring|(?:bike|bicycle|cycling|cycle|e-?bike|gravel) (?:trip|tour|holiday|vacation|getaway|weekend|route|ride)s?'
            .'|by (?:bike|bicycle|e-?bike)|on (?:a |our |my )?(?:bikes?|bicycles?|e-?bikes?)|(?:ride|riding|bike|cycle|cycling|pedal) (?:from|between)'
            .'|ride (?:our|my) (?:bikes?|bicycles?)|(?:km|kilometers?|kilometres?|mi|miles?) (?:a|per) day (?:on the bike|cycling|biking|riding))\b/i';

        // A car trip with one bike outing ("by car, with an easy bike ride") stays a car trip, unless the tour itself is by bike.
        $car = '/\b(by car|rental car|rent(?:ing)? a car|road[- ]?trip|driv(?:e|ing)|camper ?van|rv)\b/i';
        $tour = '/\b(bike ?packing|(?:bike|bicycle|cycle)[- ]?touring|(?:[2-9]|\d{2,}|two|three|four|five|six|seven|multi)[- ]days? (?:\w+ )?(?:bike|bicycle|cycling|cycle|e-?bike) (?:trip|tour|ride|holiday|vacation)s?)\b/i';
        if (! self::carFree($request) && preg_match($car, $request) && ! preg_match($tour, $request)) {
            return false;
        }

        return (bool) preg_match($strong, $request)
            || (self::carFree($request) && preg_match('/\b(bikes?|bicycles?|cycling|biking|e-?bikes?)\b/i', $request));
    }

    /** OpenRouteService profile for the kind of bike the request names. */
    public static function bikeProfile(string $request): string
    {
        return match (true) {
            (bool) preg_match('/\b(e-?bikes?|electric bikes?|pedelecs?)\b/i', $request) => 'cycling-electric',
            (bool) preg_match('/\b(mountain bik\w*|mtb)\b/i', $request) => 'cycling-mountain',
            (bool) preg_match('/\b(road bikes?|road cycling|racing bikes?)\b/i', $request) => 'cycling-road',
            default => 'cycling-regular',
        };
    }

    /**
     * T-244: daily riding limits written in the request ("max 60 km a day", "40 miles a day", "4 hours of riding a day",
     * "no more than 800 m of climbing a day"), or nulls. Distance is in km, climb in meters.
     *
     * @return array{minutes: ?int, km: ?float, climb_m: ?int}
     */
    public static function bikeLimits(string $request): array
    {
        $t = strtolower(str_replace(['½', ','], ['.5', ''], $request));
        $perDay = '(?:a|per|each|every)\s*day|daily|\/\s*day';
        $num = '(\d+(?:\.\d+)?)';
        $cap = '(?:(?:max(?:imum)?|at\s+most|no\s+more\s+than|not\s+more\s+than|under|less\s+than|up\s+to|about|around|only|roughly)\s*)?';
        $riding = '(?:\s+(?:of\s+)?(?:riding|cycling|biking|pedal+ing|on\s+the\s+bike|in\s+the\s+saddle))?';

        $km = $minutes = $climb = null;
        if (preg_match('/'.$cap.$num.'\s*(km|kms|kilomet(?:er|re)s?|mi|miles?)\b'.$riding.'\s*(?:'.$perDay.')/', $t, $m)) {
            $km = str_starts_with($m[2], 'k') ? (float) $m[1] : round((float) $m[1] * 1.609344, 1);
        }
        if (preg_match('/'.$cap.$num.'\s*(?:h|hr|hrs|hours?)\b'.$riding.'\s*(?:'.$perDay.')/', $t, $m)) {
            $minutes = (int) round((float) $m[1] * 60);
        }
        if (preg_match('/'.$cap.$num.'\s*(m|meters?|metres?|ft|feet)\b\s+(?:of\s+)?(?:climbing|climb|elevation(?:\s+gain)?|ascent|vertical|gain)/', $t, $m)) {
            $climb = in_array($m[2], ['ft', 'feet'], true) ? (int) round((float) $m[1] / 3.28084) : (int) $m[1];
        }

        return [
            'minutes' => $minutes !== null && $minutes >= 30 && $minutes <= 14 * 60 ? $minutes : null,
            'km' => $km !== null && $km >= 5 && $km <= 400 ? $km : null,
            'climb_m' => $climb !== null && $climb >= 50 && $climb <= 5000 ? $climb : null,
        ];
    }

    /** T-245: the traveler wants to camp, so Recreation.gov campgrounds are fetched around each park. */
    public static function camping(string $request): bool
    {
        return (bool) preg_match('/\b(camp|camping|campsites?|campgrounds?|tents?|rv|camper ?van|bike ?packing|backpacking)\b/i', $request);
    }

    /**
     * Car-free legs between consecutive stops, estimated from straight-line distance: a walk up to 2 km
     * (1.3x detour at 4.5 km/h), otherwise transit (1.35x at 18 km/h plus 10 minutes of waiting).
     * Labeled as estimates wherever they are shown.
     *
     * @return list<array{mode: string, km: float, miles: float, minutes: int}>
     */
    public static function cityLegs(array $stops): array
    {
        $legs = [];
        for ($i = 1; $i < count($stops); $i++) {
            $a = $stops[$i - 1];
            $b = $stops[$i];
            $km = (isset($a['lat'], $b['lat'])) ? Sources::km((float) $a['lat'], (float) $a['lon'], (float) $b['lat'], (float) $b['lon']) : 0.0;
            $walk = $km <= 2.0;
            $minutes = $walk ? (int) ceil($km * 1.3 / 4.5 * 60) : (int) ceil($km * 1.35 / 18 * 60) + 10;
            $legs[] = ['mode' => $walk ? 'walk' : 'transit', 'km' => round($km, 2), 'miles' => round($km / 1.609344, 1), 'minutes' => $minutes];
        }

        return $legs;
    }

    /** Totals of car-free legs, for the page and the checker. */
    public static function cityTotals(array $legs): array
    {
        $walk = array_filter($legs, fn ($l) => $l['mode'] === 'walk');
        $ride = array_filter($legs, fn ($l) => $l['mode'] === 'transit');

        return [
            'walk_minutes' => array_sum(array_column($walk, 'minutes')), 'walk_km' => round(array_sum(array_column($walk, 'km')), 1),
            'transit_minutes' => array_sum(array_column($ride, 'minutes')), 'transit_rides' => count($ride),
        ];
    }

    /**
     * Every `$stepKm` along a route line ([lon, lat] pairs), with the distance from the start, for a corridor query.
     *
     * @return list<array{0: float, 1: float, 2: float}> [lon, lat, km from start]
     */
    public static function sample(array $line, float $stepKm = 3.0): array
    {
        if ($line === []) {
            return [];
        }
        $out = [[(float) $line[0][0], (float) $line[0][1], 0.0]];
        $along = 0.0;
        $sinceLast = 0.0;
        for ($i = 1, $n = count($line); $i < $n; $i++) {
            $d = Sources::km($line[$i - 1][1], $line[$i - 1][0], $line[$i][1], $line[$i][0]);
            $along += $d;
            $sinceLast += $d;
            if ($sinceLast >= $stepKm || $i === $n - 1) {
                $out[] = [(float) $line[$i][0], (float) $line[$i][1], $along];
                $sinceLast = 0.0;
            }
        }

        return $out;
    }

    /**
     * Stretches of the route longer than $maxMiles with no gas station within $nearKm of the road.
     * Stations: [['name' =>, 'lat' =>, 'lon' =>, 'osm_ref' =>], ...].
     *
     * @return array{total_miles: float, stations: int, max_gap_miles: float, gaps: list<array{from_mile: float, to_mile: float, miles: float, last_fuel: ?array}>}
     */
    public static function fuelGaps(array $line, array $stations, float $maxMiles, float $nearKm = 2.5): array
    {
        $pts = self::sample($line, 1.0);
        $totalKm = $pts === [] ? 0.0 : end($pts)[2];
        // Place each station at the route point it is closest to; ignore ones too far from the road.
        $placed = [];
        foreach ($stations as $s) {
            $best = null;
            foreach ($pts as $p) {
                $d = Sources::km($s['lat'], $s['lon'], $p[1], $p[0]);
                if ($best === null || $d < $best[0]) {
                    $best = [$d, $p[2]];
                }
            }
            if ($best !== null && $best[0] <= $nearKm) {
                $placed[] = ['km' => $best[1], 'station' => $s];
            }
        }
        usort($placed, fn ($a, $b) => $a['km'] <=> $b['km']);

        $mi = fn ($km) => round($km / 1.609344, 1);
        $gaps = [];
        $maxGap = 0.0;
        $prevKm = 0.0;
        $prev = null;
        foreach ([...$placed, ['km' => $totalKm, 'station' => null]] as $p) {
            $gap = $mi($p['km'] - $prevKm);
            $maxGap = max($maxGap, $gap);
            if ($gap > $maxMiles) {
                $gaps[] = ['from_mile' => $mi($prevKm), 'to_mile' => $mi($p['km']), 'miles' => $gap, 'last_fuel' => $prev];
            }
            $prevKm = $p['km'];
            $prev = $p['station'] ?? $prev;
        }

        return ['total_miles' => $mi($totalKm), 'stations' => count($placed), 'max_gap_miles' => $maxGap, 'gaps' => $gaps];
    }

    /**
     * Shortest order through the middle points, with the first and last fixed (both may be the same point).
     * $cost[i][j] is the driving cost from point i to j; points 1..n-2 are the parks.
     *
     * @return array{order: list<int>, cost: float}
     */
    public static function bestOrder(array $cost): array
    {
        $n = count($cost);
        $middle = range(1, max(0, $n - 2));
        if ($n < 3) {
            return ['order' => range(0, $n - 1), 'cost' => self::pathCost($cost, range(0, $n - 1))];
        }
        $best = null;
        foreach (self::permutations($middle) as $perm) {
            $order = [0, ...$perm, $n - 1];
            $c = self::pathCost($cost, $order);
            if ($best === null || $c < $best['cost']) {
                $best = ['order' => $order, 'cost' => $c];
            }
        }

        return $best;
    }

    public static function pathCost(array $cost, array $order): float
    {
        $sum = 0.0;
        for ($i = 1; $i < count($order); $i++) {
            $sum += (float) ($cost[$order[$i - 1]][$order[$i]] ?? INF);
        }

        return $sum;
    }

    /**
     * Inside any of the polygons ([[ring of [lon, lat]], ...]), or within $slackKm of a boundary vertex.
     * Holes are ignored: a point in a park's inholding still counts as in the park.
     */
    public static function inArea(float $lat, float $lon, array $polygons, float $slackKm = 3.0): bool
    {
        foreach ($polygons as $rings) {
            $ring = $rings[0] ?? [];
            $inside = false;
            for ($i = 0, $j = count($ring) - 1; $i < count($ring); $j = $i++) {
                [$xi, $yi] = $ring[$i];
                [$xj, $yj] = $ring[$j];
                if (($yi > $lat) !== ($yj > $lat) && $lon < ($xj - $xi) * ($lat - $yi) / (($yj - $yi) ?: 1e-12) + $xi) {
                    $inside = ! $inside;
                }
            }
            if ($inside) {
                return true;
            }
            foreach ($ring as [$x, $y]) {
                if (Sources::km($lat, $lon, $y, $x) <= $slackKm) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A drive far longer than the straight-line distance suggests: the stop is probably a same-named place off
     * on back roads, not the one meant (T-235: a "Canyon Overlook" on a BLM dirt road, 2 h 21 min from Springdale).
     */
    public static function isDetour(float $crowKm, int $minutes): bool
    {
        return $minutes >= 45 && $minutes > $crowKm * 2.5 + 30;
    }

    /** @return \Generator<list<int>> */
    private static function permutations(array $items): \Generator
    {
        if (count($items) <= 1) {
            yield $items;

            return;
        }
        foreach ($items as $i => $item) {
            $rest = $items;
            unset($rest[$i]);
            foreach (self::permutations(array_values($rest)) as $p) {
                yield [$item, ...$p];
            }
        }
    }
}
