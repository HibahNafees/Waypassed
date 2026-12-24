<?php

namespace Tests\Feature;

use App\Models\Trip;
use App\Planner\Digest;
use App\Planner\FactChecker;
use App\Planner\MapExport;
use App\Planner\PlanEnricher;
use App\Planner\RoadTrip;
use App\Planner\Sources;
use App\Planner\ToolBox;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/** Bike trips (T-244, OpenRouteService) and camping (T-245, Recreation.gov RIDB). No network. */
class BikeCampingTest extends TestCase
{
    /** @var list<array{0: float, 1: int, 2: int}> km, minutes, climb m per leg */
    private array $legs = [[20, 90, 200], [15, 60, 100]];

    private ?array $orsError = null;

    private array $facility = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['planner.env_keys.ORS_API_KEY' => 'ors-test', 'planner.env_keys.RIDB_API_KEY' => 'ridb-test']);
        Http::fake(function ($req) {
            if (str_contains($req->url(), 'openrouteservice')) {
                if ($this->orsError) {
                    return Http::response(['error' => $this->orsError], 404);
                }
                $seg = array_map(fn ($l) => ['distance' => $l[0] * 1000, 'duration' => $l[1] * 60, 'ascent' => $l[2], 'steps' => [['x' => 1]]], $this->legs);

                return Http::response(['features' => [[
                    'geometry' => ['coordinates' => [[-113.0, 37.19, 1190.04], [-112.95, 37.26, 1300.5]]],
                    'properties' => ['segments' => $seg, 'ascent' => array_sum(array_column($seg, 'ascent')), 'descent' => 50,
                        'summary' => ['distance' => array_sum(array_column($seg, 'distance')), 'duration' => array_sum(array_column($seg, 'duration'))]],
                ]]]);
            }
            if (str_contains($req->url(), 'ridb.recreation.gov') && str_contains($req->url(), '/facilities/')) {
                return Http::response($this->facility);
            }
            if (str_contains($req->url(), 'ridb.recreation.gov')) {
                $f = fn ($id, $name, $lat, $type = 'Campground', $on = true) => ['FacilityID' => $id, 'FacilityName' => $name, 'FacilityLatitude' => $lat,
                    'FacilityLongitude' => $lat ? -112.98 : 0, 'FacilityTypeDescription' => $type, 'Enabled' => $on, 'Reservable' => $id === '1'];

                return Http::response(['RECDATA' => [$f('2', 'Far Camp', 37.5), $f('1', 'SOUTH CAMPGROUND (UT)', 37.2), $f('3', 'Tour', 37.2, 'Ticket Facility'),
                    $f('4', 'Closed Camp', 37.2, 'Campground', false), $f('5', 'No Place', 0)]]);
            }

            return Http::response([], 404);
        });
    }

    public function test_bike_trips_are_recognised_and_car_trips_with_a_bike_outing_are_not(): void
    {
        foreach (['3-day bike trip around Zion with camping', 'Pittsburgh to DC by bike', 'bikepacking in Utah', '5-day bike ride from Pittsburgh to DC',
            'a weekend with bikes, no car', 'Drive to Pittsburgh, then a 5-day bike tour to DC'] as $r) {
            $this->assertTrue(RoadTrip::bike($r), $r);
        }
        foreach (["Zion by car, with an easy bike ride along the Pa'rus trail", 'Road trip through Utah; one afternoon on bikes in Moab',
            'Drive from Denver to Moab, mountain bike trip one day', 'Rent bikes for an afternoon in Acadia', 'Zion and Bryce from Las Vegas'] as $r) {
            $this->assertFalse(RoadTrip::bike($r), $r);
        }
    }

    public function test_riding_limits_profile_and_camping_are_read_from_the_request(): void
    {
        $this->assertSame(['minutes' => null, 'km' => 64.4, 'climb_m' => 610], RoadTrip::bikeLimits('Max 40 miles a day and 2,000 ft of climbing.'));
        $this->assertSame(['minutes' => 240, 'km' => null, 'climb_m' => 800], RoadTrip::bikeLimits('4 hours of riding a day, no more than 800 m of climbing'));
        $this->assertSame(['minutes' => null, 'km' => null, 'climb_m' => null], RoadTrip::bikeLimits('a bike trip in Utah'));
        $this->assertSame('cycling-electric', RoadTrip::bikeProfile('e-bike tour'));
        $this->assertSame('cycling-mountain', RoadTrip::bikeProfile('mountain bike trip'));
        $this->assertSame('cycling-regular', RoadTrip::bikeProfile('bike trip'));
        $this->assertTrue(RoadTrip::camping('Zion with a tent'));
        $this->assertFalse(RoadTrip::camping('Zion with motels'));
    }

    public function test_bike_route_totals_legs_and_line(): void
    {
        $d = (new Sources)->bike([['lat' => 37.19, 'lon' => -113.0], ['lat' => 37.26, 'lon' => -112.95]], geometry: true)['data'];
        $this->assertSame([35.0, 150, 300, 984], [$d['total_km'], $d['total_minutes'], $d['climb_m'], $d['climb_ft']]);
        $this->assertSame([90, 60], array_column($d['legs'], 'minutes'));
        $this->assertEquals([-113.0, 37.19, 1190.0], $d['line'][0]);
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'ors-test') && $r['coordinates'][0] == [-113, 37.19] && $r['elevation'] === true);
    }

    /** T-247: noise on a flat road is not climbing; a real climb is kept. */
    public function test_climbing_ignores_elevation_noise(): void
    {
        $line = fn (callable $ele) => array_map(fn ($i) => [-113 + $i * 0.0004, 37.0, $ele($i)], range(0, 300)); // ~10.7 km
        $flat = Sources::climb($line(fn ($i) => 1000 + ($i % 7 === 0 ? 20 : 0) + ($i % 2) * 3));
        $this->assertLessThan(10, $flat[0]);
        [$up, $down] = Sources::climb($line(fn ($i) => 1000 + ($i <= 200 ? $i * 3 : 600 - ($i - 200) * 2) + ($i % 7 === 0 ? 20 : 0)));
        $this->assertEqualsWithDelta(600, $up, 30);
        $this->assertEqualsWithDelta(200, $down, 30);
        $this->assertNull(Sources::climb([[-113, 37], [-112, 37]]));
    }

    public function test_bike_route_error_is_explained(): void
    {
        $this->orsError = ['code' => 2009, 'message' => 'Unable to find a route'];
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No bike route: Unable to find a route');
        (new Sources)->bike([['lat' => 37.19, 'lon' => -113.0], ['lat' => 21.3, 'lon' => -157.8]]);
    }

    public function test_campgrounds_are_filtered_sorted_and_named(): void
    {
        $list = (new Sources)->campgrounds(37.19, -112.98)['data'];
        $this->assertSame(['South Campground', 'Far Camp'], array_column($list, 'name'));
        $this->assertTrue($list[0]['reservable']);
        $this->assertSame('https://www.recreation.gov/camping/campgrounds/1', $list[0]['url']);
        $this->assertSame('rec:1', Digest::of('S1', 'campgrounds', $list, ['lat' => 37.19, 'lon' => -112.98])['data'][0]['ref']);
        Http::assertSent(fn ($r) => $r->hasHeader('apikey', 'ridb-test'));
    }

    public function test_bike_camping_plan_gets_rides_and_the_campground_link(): void
    {
        $tools = new ToolBox(new Sources, [
            'S1' => ['tool' => 'geocode', 'input' => ['query' => 'Springdale'], 'url' => 'x', 'fetched_at' => now()->toIso8601String(),
                'data' => [['name' => 'Springdale, Utah', 'lat' => 37.19, 'lon' => -113.0, 'kind' => 'boundary/administrative', 'osm_ref' => 'R1']]],
            'S2' => ['tool' => 'campgrounds', 'input' => ['lat' => 37.2, 'lon' => -112.98], 'url' => 'x', 'fetched_at' => now()->toIso8601String(),
                'data' => (new Sources)->campgrounds(37.2, -112.98)['data']],
        ]);
        $this->legs = [[20, 90, 200]];
        [$out, $problems] = (new PlanEnricher($tools))->enrich(['travel_mode' => 'bike', 'bike_profile' => 'cycling-regular', 'days' => [[
            'day' => 1, 'title' => 'Ride', 'stops' => [
                ['ref' => 'S1#0', 'name' => 'Springdale', 'kind' => 'start', 'arrive' => '09:00'],
                ['ref' => 'rec:1', 'name' => 'South Campground', 'kind' => 'campground'],
            ]]]], null);

        $this->assertSame([], $problems);
        $day = $out['days'][0];
        $this->assertArrayNotHasKey('drive', $day);
        $this->assertSame([90, 656], [$day['ride']['minutes'], $day['ride']['climb_ft']]);
        $this->assertSame('1', $day['stops'][1]['rec_id']);
        $this->assertSame('https://www.recreation.gov/camping/campgrounds/1', $day['stops'][1]['url']);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'osrm'));
    }

    private function check(string $request, array $last = []): array
    {
        $s = fn ($n, $k, $arr = null) => array_filter(['name' => $n, 'kind' => $k, 'lat' => 37.2, 'lon' => -112.98, 'arrive' => $arr, 'minutes' => 0, 'sources' => ['S1']], fn ($v) => $v !== null);

        return (new FactChecker(new Sources))->check(['travel_mode' => 'bike', 'days' => [['stops' => [
            $s('Springdale', 'start', '08:00'), $s('Canyon', 'viewpoint'), $last + $s('Camp', 'campground')]]]], $request);
    }

    public function test_riding_within_limits_passes_with_elevation_on_the_route(): void
    {
        $r = $this->check('1 day bike trip, max 40 km a day');
        $this->assertSame('pass', $r['items']['d0.ride']['status']);
        $this->assertNotSame('fail', $r['items']['d0.timing']['status'] ?? 'pass');
        $this->assertArrayNotHasKey('d0.drive', $r['items']);
        $this->assertCount(3, $r['routes'][0][0]);
    }

    public function test_too_far_too_long_or_too_steep_fails(): void
    {
        foreach (['max 20 km a day' => 'at most 20 km', 'max 2 hours of riding a day' => '2 h 30 min of riding', 'max 200 m of climbing' => '300 m (984 ft) of climbing'] as $limit => $expect) {
            $t = $this->check("1 day bike trip, $limit")['items']['d0.timing'];
            $this->assertSame('fail', $t['status'], $limit);
            $this->assertStringContainsString($expect, $t['reason']);
        }
        $this->legs = [[40, 200, 900], [40, 200, 900]]; // no limits given: 6 h and 1,500 m
        $t = $this->check('1 day bike trip')['items']['d0.timing']['reason'];
        $this->assertStringContainsString('limit 6 h', $t);
        $this->assertStringContainsString('1,800 m', $t);
    }

    public function test_recreation_gov_campground_is_rechecked(): void
    {
        $this->facility = ['FacilityID' => '1', 'FacilityName' => 'CAMP', 'Enabled' => true, 'Reservable' => true];
        $c = $this->check('1 day bike trip', ['rec_id' => '1'])['items']['d0.s2'];
        $this->assertSame('unverified', $c['status']);
        $this->assertStringContainsString('Takes reservations', $c['reason']);

        $this->facility = [];
        $this->assertSame('fail', $this->check('1 day bike trip', ['rec_id' => '1'])['items']['d0.s2']['status']);
    }

    public function test_map_downloads_carry_elevation_only_when_known(): void
    {
        $trip = new Trip(['plan' => ['title' => 'T', 'days' => [['day' => 1, 'title' => 'Bike', 'stops' => []], ['day' => 2, 'title' => 'Car', 'stops' => []]]],
            'routes' => [[[-113.0, 37.19, 1190.5]], [[-112.0, 38.0]]]]);
        $gpx = simplexml_load_string(MapExport::gpx($trip));
        $this->assertSame('1190.5', (string) $gpx->trk[0]->trkseg->trkpt->ele);
        $this->assertFalse(isset($gpx->trk[1]->trkseg->trkpt->ele));
        $this->assertStringContainsString('37.19,1190.5', MapExport::kml($trip));
    }
}
