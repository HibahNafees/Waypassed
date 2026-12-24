<?php

namespace App\Planner;

/**
 * Short versions of tool results for the model. The full data stays in the
 * evidence log (for the fact checker and the page); the model sees only what
 * it needs to choose stops, plus the ids it must use to refer to them.
 * This is the main lever on tokens per plan (T-188).
 */
class Digest
{
    /** @param  int[]|null  $tripYears  calendar years the trip falls in (null: no date yet), to hide dated entries for other years (T-200) */
    public static function of(string $id, string $tool, mixed $data, array $input = [], ?array $tripYears = null): array
    {
        $body = match ($tool) {
            'geocode', 'city_details' => array_map(fn ($r, $i) => [
                'ref' => "$id#$i", 'name' => self::clip($r['name'] ?? '', 90), 'lat' => round($r['lat'], 4), 'lon' => round($r['lon'], 4),
            ], array_slice($data, 0, 3), array_keys(array_slice($data, 0, 3))),
            'search_parks' => array_map(fn ($p) => [
                'park_code' => $p['park_code'], 'name' => $p['name'], 'designation' => $p['designation'] ?: null, 'states' => $p['states'],
            ], array_slice($data, 0, 15)),
            'park_details' => self::park($data, $tripYears),
            'nearby_places' => array_values(array_map(fn ($p) => array_filter([
                'ref' => $p['osm_ref'] ?? null, 'name' => self::clip($p['name'] ?? '', 60), 'km' => $p['km_away'] ?? null,
                'hours' => isset($p['opening_hours']) ? self::clip($p['opening_hours'], 80) : null,
                'cuisine' => $p['cuisine'] ?? null,
            ], fn ($v) => $v !== null && $v !== ''), array_filter($data, fn ($p) => empty($p['disused']) && ! empty($p['osm_ref'])))),
            'weather' => ['kind' => $data['kind'], 'days' => array_map(fn ($d) => array_filter([
                'date' => $d['date'], 'hi' => $d['high_f'] ?? null, 'lo' => $d['low_f'] ?? null, 'sky' => $d['conditions'] ?? null,
                'rain%' => $d['rain_chance_pct'] ?? null, 'sunrise' => $d['sunrise'] ?? null, 'sunset' => $d['sunset'] ?? null,
            ], fn ($v) => $v !== null), $data['days'] ?? [])],
            'drive_time' => ['miles' => $data['total_miles'], 'minutes' => $data['total_minutes'], 'legs' => $data['legs']],
            'bike_route' => ['miles' => $data['total_miles'], 'km' => $data['total_km'], 'minutes' => $data['total_minutes'], 'climb_ft' => $data['climb_ft'],
                'legs' => array_map(fn ($l) => ['miles' => $l['miles'], 'minutes' => $l['minutes'], 'climb_ft' => (int) round($l['climb_m'] * 3.28084)], $data['legs'])],
            'campgrounds' => array_map(fn ($c) => [
                'ref' => 'rec:'.$c['rec_id'], 'name' => self::clip($c['name'], 60), 'km' => $c['km_away'], 'booking' => $c['reservable'] ? 'reservable' : 'first-come',
            ], $data),
            default => $data,
        };

        $head = ['source_id' => $id, 'tool' => $tool];
        if ($tool === 'campgrounds') {
            $head['around'] = isset($input['lat'], $input['lon']) ? round($input['lat'], 3).','.round($input['lon'], 3) : null;
        } elseif ($tool === 'nearby_places') {
            $head['kind'] = $input['kind'] ?? null;
            $head['around'] = isset($input['lat'], $input['lon']) ? round($input['lat'], 3).','.round($input['lon'], 3) : null;
        } elseif ($tool === 'weather') {
            $head['at'] = isset($input['lat'], $input['lon']) ? round($input['lat'], 3).','.round($input['lon'], 3) : null;
        }

        return $head + ['data' => $body];
    }

    private static function park(array $p, ?array $tripYears = null): array
    {
        $code = $p['park_code'];

        return [
            'ref' => $code,
            'name' => $p['name'],
            'fees' => array_values(array_map(fn ($f) => $f['title'].': $'.$f['cost_usd'],
                array_filter($p['entrance_fees'] ?? [], fn ($f) => ! str_starts_with($f['title'], 'Commercial')))),
            'hours' => self::clip($p['hours'][0]['description'] ?? '', 120),
            'alerts' => array_map(fn ($a) => $a['category'].': '.$a['title'].' — '.self::clip($a['description'] ?? '', 160), $p['alerts'] ?? []),
            'things_to_do' => array_map(fn ($t) => array_filter([
                'ref' => $t['id'],
                'title' => $t['title'],
                'type' => implode('/', array_slice($t['activities'] ?? [], 0, 2)) ?: null,
                'duration' => $t['duration'] ?? null,
                'season' => count($t['season'] ?? []) < 4 && ! empty($t['season']) ? implode(',', $t['season']) : null,
                'reservation' => ! empty($t['reservation_required']) ? true : null,
                'about' => self::clip($t['summary'] ?? '', 110),
            ], fn ($v) => $v !== null && $v !== ''),
                // Only entries with a location: a stop needs coordinates, and generic park-wide entries
                // ("Hiking in Yosemite") have none, so the plan was rejected when the model picked them (T-195).
                array_slice(array_values(array_filter($p['things_to_do'] ?? [], fn ($t) => ($t['lat'] ?? null) !== null
                    && FactChecker::wrongYear($t['title'], $tripYears) === null)), 0, 40)),
            'campgrounds' => array_map(fn ($c, $i) => array_filter([
                'ref' => "camp:$code:$i", 'name' => $c['name'], 'fee' => isset($c['fees'][0]) ? '$'.$c['fees'][0]['cost_usd'] : null,
            ]), $p['campgrounds'] ?? [], array_keys($p['campgrounds'] ?? [])),
        ];
    }

    private static function clip(string $s, int $n): string
    {
        $s = trim(preg_replace('/\s+/', ' ', $s));

        return mb_strlen($s) > $n ? mb_substr($s, 0, $n - 1).'…' : $s;
    }
}
