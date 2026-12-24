<?php

namespace App\Planner;

use Throwable;

/**
 * The data tools Claude may call while building a plan. Every successful
 * result is logged under a source id (S1, S2, ...) that the plan must cite,
 * so each fact on the page traces back to a real lookup.
 */
class ToolBox
{
    /** @var array<string, array{tool: string, input: array, url: ?string, fetched_at: string, data: mixed}> */
    public array $evidence = [];

    public ?array $submittedPlan = null;

    public function __construct(private Sources $sources, array $evidence = [])
    {
        $this->evidence = $evidence;
    }

    public function sources(): Sources
    {
        return $this->sources;
    }

    public static function definitions(): array
    {
        $point = ['type' => 'object', 'properties' => ['lat' => ['type' => 'number'], 'lon' => ['type' => 'number']], 'required' => ['lat', 'lon']];

        return [
            [
                'name' => 'geocode',
                'description' => 'Find coordinates for a place name (city, airport, landmark, address) anywhere in the world, from OpenStreetMap. Use it for the trip start, airports and any stop you need coordinates for.',
                'inputSchema' => ['type' => 'object', 'properties' => ['query' => ['type' => 'string', 'description' => 'e.g. "Las Vegas Harry Reid International Airport"']], 'required' => ['query']],
            ],
            [
                'name' => 'search_parks',
                'description' => 'Search US National Park Service sites (national parks, monuments, seashores...) by keyword and/or two-letter state code. Returns park codes for park_details.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'query' => ['type' => 'string', 'description' => 'Keyword, e.g. "Arches" or "national park"'],
                    'state_code' => ['type' => 'string', 'description' => 'Two-letter US state, e.g. "UT"'],
                ]],
            ],
            [
                'name' => 'park_details',
                'description' => 'Official NPS data for one park: entrance fees, operating hours, hikes and other things to do (with durations, seasons, reservation needs and coordinates), campgrounds, and CURRENT alerts and closures. Call it for every park in the plan, and never include a hike or viewpoint that is closed in its alerts.',
                'inputSchema' => ['type' => 'object', 'properties' => ['park_code' => ['type' => 'string', 'description' => 'e.g. "zion"']], 'required' => ['park_code']],
            ],
            [
                'name' => 'city_details',
                'description' => 'A city or town the traveler spends time in: its location plus nearby sights, museums, viewpoints, restaurants, cafes and hotels from OpenStreetMap, and the weather for the trip dates.',
                'inputSchema' => ['type' => 'object', 'properties' => ['query' => ['type' => 'string', 'description' => 'e.g. "Chicago, Illinois"']], 'required' => ['query']],
            ],
            [
                'name' => 'drive_time',
                'description' => 'Driving distance and time between consecutive points (2-25 points, in order). Use it for every driving leg in the plan; never estimate drive times yourself.',
                'inputSchema' => ['type' => 'object', 'properties' => ['points' => ['type' => 'array', 'items' => $point, 'minItems' => 2, 'maxItems' => 25]], 'required' => ['points']],
            ],
            [
                'name' => 'bike_route',
                'description' => 'Bike distance, riding time and climbing between consecutive points (2-50 points, in order), from OpenRouteService. Use it for every leg of a bike trip instead of drive_time.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'points' => ['type' => 'array', 'items' => $point, 'minItems' => 2, 'maxItems' => 50],
                    'profile' => ['type' => 'string', 'enum' => Sources::BIKE_PROFILES],
                ], 'required' => ['points']],
            ],
            [
                'name' => 'campgrounds',
                'description' => 'Recreation.gov campgrounds (national parks, forests, lakes, BLM) near a point, nearest first, with whether they take reservations.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'lat' => ['type' => 'number'], 'lon' => ['type' => 'number'],
                    'radius_miles' => ['type' => 'number', 'description' => 'Search radius, default 25, max 50'],
                ], 'required' => ['lat', 'lon']],
            ],
            [
                'name' => 'weather',
                'description' => 'Daily weather plus sunrise and sunset for one location and date range (max 16 days). Within the next 15 days this is a forecast; further out it returns last year\'s weather on the same dates, labeled as typical, not a forecast.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'lat' => ['type' => 'number'], 'lon' => ['type' => 'number'],
                    'start_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                    'end_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                ], 'required' => ['lat', 'lon', 'start_date', 'end_date']],
            ],
            [
                'name' => 'nearby_places',
                'description' => 'Real places near a point from OpenStreetMap: restaurants, cafes, gas, EV charging, hotels, motels, campgrounds, viewpoints, attractions, museums, supermarkets. Returns names, coordinates, opening hours and cuisine when known. Use it for every restaurant, gas stop and lodging in the plan.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'lat' => ['type' => 'number'], 'lon' => ['type' => 'number'],
                    'kind' => ['type' => 'string', 'enum' => array_keys(Sources::PLACE_KINDS)],
                    'radius_km' => ['type' => 'number', 'description' => 'Search radius, default 15, max 60'],
                ], 'required' => ['lat', 'lon', 'kind']],
            ],
            [
                'name' => 'submit_plan',
                'description' => 'Deliver the finished trip plan. Call this exactly once at the end (and again only if asked to fix items). Every factual item must cite the source_id(s) of the tool results it came from.',
                'inputSchema' => PlanSchema::schema(),
            ],
        ];
    }

    /** Run one tool call. Returns [string $content, bool $isError]. */
    public function run(string $name, array $input): array
    {
        if ($name === 'submit_plan') {
            $problems = PlanSchema::validate($input, $this->evidence);
            if ($problems !== []) {
                return ["The plan was not accepted. Fix these and send it again:\n- ".implode("\n- ", $problems), true];
            }
            $this->submittedPlan = $input;

            return ['Plan received. It will now be fact-checked.', false];
        }
        $r = $this->call($name, $input);
        if ($r['error'] !== null) {
            return ["Tool failed: {$r['error']}", true];
        }

        return [json_encode(['source_id' => $r['id'], 'source_url' => $r['url'], 'data' => $r['data']], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), false];
    }

    /**
     * Run one data tool and log its result as evidence. An identical earlier call is reused
     * (same source id), so repeated requests cost nothing and cite the same source.
     *
     * @return array{id: ?string, url: ?string, data: mixed, error: ?string}
     */
    public function call(string $name, array $input): array
    {
        foreach ($this->evidence as $id => $e) {
            if ($e['tool'] === $name && $e['input'] == $input) {
                return ['id' => $id, 'url' => $e['url'], 'data' => $e['data'], 'error' => null];
            }
        }
        try {
            $result = match ($name) {
                'geocode' => $this->sources->geocode((string) $input['query']),
                'search_parks' => $this->sources->searchParks(isset($input['query']) ? (string) $input['query'] : null, isset($input['state_code']) ? strtoupper((string) $input['state_code']) : null),
                'park_details' => $this->sources->parkDetails((string) $input['park_code']),
                'city_details' => $this->sources->city((string) $input['query']),
                'drive_time' => $this->sources->drive($input['points']),
                'bike_route' => $this->sources->bike($input['points'], (string) ($input['profile'] ?? 'cycling-regular')),
                'campgrounds' => $this->sources->campgrounds((float) $input['lat'], (float) $input['lon'], (float) ($input['radius_miles'] ?? 25)),
                'weather' => $this->sources->weather((float) $input['lat'], (float) $input['lon'], (string) $input['start_date'], (string) $input['end_date']),
                'nearby_places' => $this->sources->nearby((float) $input['lat'], (float) $input['lon'], (string) $input['kind'], min((float) ($input['radius_km'] ?? 15), 60)),
                default => throw new \RuntimeException("Unknown tool '$name'."),
            };
        } catch (Throwable $e) {
            return ['id' => null, 'url' => null, 'data' => null, 'error' => $e->getMessage()];
        }

        $id = 'S'.(count($this->evidence) + 1);
        $this->evidence[$id] = [
            'tool' => $name,
            'input' => $input,
            'url' => $result['url'],
            'fetched_at' => now()->toIso8601String(),
            'data' => $result['data'],
        ];

        return ['id' => $id, 'url' => $result['url'], 'data' => $result['data'], 'error' => null];
    }
}
