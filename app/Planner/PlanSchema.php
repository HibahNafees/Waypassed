<?php

namespace App\Planner;

/**
 * Shape of a submitted plan, and the checks it must pass before it is accepted.
 */
class PlanSchema
{
    public const STOP_KINDS = ['start', 'airport', 'park', 'hike', 'viewpoint', 'sight', 'restaurant', 'fuel', 'ev_charging', 'lodging', 'campground', 'other'];

    public static function schema(): array
    {
        $sources = ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'source_ids (e.g. ["S3","S7"]) of the tool results this item comes from'];

        return [
            'type' => 'object',
            'properties' => [
                'title' => ['type' => 'string'],
                'summary' => ['type' => 'string', 'description' => '2-4 sentences: the shape of the trip and the main trade-offs'],
                'scope_note' => ['type' => 'string', 'description' => 'Honest framing: if the request is too big for one trip, or parts could not be planned with the available data (e.g. flights, hotel prices, visas), say so here'],
                'days' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'day' => ['type' => 'integer'],
                        'date' => ['type' => 'string', 'description' => 'YYYY-MM-DD when dates are known'],
                        'title' => ['type' => 'string'],
                        'stops' => ['type' => 'array', 'description' => 'In visiting order, including the day\'s starting point and the overnight stop', 'items' => [
                            'type' => 'object',
                            'properties' => [
                                'name' => ['type' => 'string'],
                                'kind' => ['type' => 'string', 'enum' => self::STOP_KINDS],
                                'lat' => ['type' => 'number'],
                                'lon' => ['type' => 'number'],
                                'arrive' => ['type' => 'string', 'description' => 'Planned arrival, HH:MM local'],
                                'minutes' => ['type' => 'integer', 'description' => 'Time spent at the stop'],
                                'park_code' => ['type' => 'string', 'description' => 'NPS park code, for anything inside a national park'],
                                'nps_id' => ['type' => 'string', 'description' => 'NPS things-to-do id, for hikes and activities taken from park_details'],
                                'osm_ref' => ['type' => 'string', 'description' => 'osm_ref from nearby_places, for restaurants, gas, lodging'],
                                'details' => ['type' => 'string', 'description' => 'What to do there; for hikes: distance, difficulty, why it fits'],
                                'difficulty' => ['type' => 'string', 'enum' => ['easy', 'moderate', 'strenuous']],
                                'pick' => ['type' => 'string', 'enum' => ['cheapest', 'popular'], 'description' => 'For food and lodging: which version this is'],
                                'cost_usd' => ['type' => 'number'],
                                'url' => ['type' => 'string'],
                                'sources' => $sources,
                            ],
                            'required' => ['name', 'kind', 'lat', 'lon', 'sources'],
                        ]],
                        'drive' => ['type' => 'object', 'description' => 'Total driving this day, from drive_time over the stops in order', 'properties' => [
                            'miles' => ['type' => 'number'], 'minutes' => ['type' => 'integer'], 'sources' => $sources,
                        ], 'required' => ['miles', 'minutes', 'sources']],
                        'weather' => ['type' => 'object', 'properties' => [
                            'summary' => ['type' => 'string'], 'sunrise' => ['type' => 'string'], 'sunset' => ['type' => 'string'], 'sources' => $sources,
                        ], 'required' => ['summary', 'sources']],
                        'skip_if_short' => ['type' => 'array', 'items' => ['type' => 'string']],
                    ],
                    'required' => ['day', 'title', 'stops'],
                ]],
                'budget' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'item' => ['type' => 'string'],
                        'cheapest_usd' => ['type' => 'number'],
                        'popular_usd' => ['type' => 'number'],
                        'basis' => ['type' => 'string', 'enum' => ['sourced', 'estimate'], 'description' => 'sourced = the price is in a cited tool result; estimate = your rough guess, shown to the traveler as unverified'],
                        'sources' => $sources,
                    ],
                    'required' => ['item', 'basis'],
                ]],
                'tips' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => ['text' => ['type' => 'string'], 'sources' => $sources],
                    'required' => ['text'],
                ]],
                'unverified' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Things the traveler must confirm themselves because no tool could check them'],
            ],
            'required' => ['title', 'summary', 'days'],
        ];
    }

    /** @return list<string> problems; empty when the plan is acceptable */
    public static function validate(array $plan, array $evidence): array
    {
        $problems = [];
        $checkSources = function (?array $ids, string $where, bool $required) use (&$problems, $evidence) {
            $ids ??= [];
            if ($required && $ids === []) {
                $problems[] = "$where has no sources: cite the tool results it came from.";
            }
            foreach ($ids as $id) {
                if (! isset($evidence[$id])) {
                    $problems[] = "$where cites $id, which is not a source_id returned by any tool.";
                }
            }
        };

        if (empty($plan['days']) || ! is_array($plan['days'])) {
            return ['The plan has no days.'];
        }
        foreach ($plan['days'] as $di => $day) {
            $label = 'Day '.($day['day'] ?? $di + 1);
            if (empty($day['stops'])) {
                $problems[] = "$label has no stops.";

                continue;
            }
            foreach ($day['stops'] as $si => $stop) {
                $where = "$label stop ".($si + 1).' ('.($stop['name'] ?? '?').')';
                if (! is_numeric($stop['lat'] ?? null) || ! is_numeric($stop['lon'] ?? null)) {
                    $problems[] = "$where needs lat and lon.";
                }
                $checkSources($stop['sources'] ?? null, $where, true);
                if (in_array($stop['kind'] ?? '', ['restaurant', 'fuel', 'ev_charging', 'lodging'], true) && empty($stop['osm_ref'])) {
                    $problems[] = "$where is a {$stop['kind']}: take it from nearby_places and include its osm_ref.";
                }
                if (($stop['kind'] ?? '') === 'hike' && empty($stop['park_code']) && empty($stop['osm_ref'])) {
                    $problems[] = "$where is a hike: include the park_code (and nps_id) it came from.";
                }
            }
            if (isset($day['drive'])) {
                $checkSources($day['drive']['sources'] ?? null, "$label drive", true);
            }
            if (isset($day['weather'])) {
                $checkSources($day['weather']['sources'] ?? null, "$label weather", true);
            }
        }
        foreach ($plan['budget'] ?? [] as $i => $b) {
            $checkSources($b['sources'] ?? null, 'Budget line "'.($b['item'] ?? $i).'"', ($b['basis'] ?? '') === 'sourced');
        }
        foreach ($plan['tips'] ?? [] as $i => $t) {
            $checkSources($t['sources'] ?? null, 'Tip '.($i + 1), false);
        }

        return array_values(array_unique($problems));
    }
}
