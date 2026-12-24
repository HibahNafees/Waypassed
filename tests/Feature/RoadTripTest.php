<?php

namespace Tests\Feature;

use App\Planner\FactChecker;
use App\Planner\RoadTrip;
use App\Planner\Sources;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Road-trip mode (T-234): driving limits from the request, gas gaps along the route, park order. No network. */
class RoadTripTest extends TestCase
{
    public function test_driving_limits_are_read_from_the_request(): void
    {
        $this->assertSame(240, RoadTrip::limits('Utah parks, max 4 hours of driving a day')['minutes']);
        $this->assertSame(300, RoadTrip::limits('no more than 5 hrs driving per day please')['minutes']);
        $this->assertSame(210, RoadTrip::limits('we want to drive at most 3.5 hours a day')['minutes']);
        $this->assertSame(180, RoadTrip::limits('under three hours of driving each day')['minutes']);
        $this->assertSame(250, RoadTrip::limits('Pacific coast, no more than 250 miles a day')['miles']);
        $this->assertSame(['minutes' => null, 'miles' => null], RoadTrip::limits('5 days in Zion, a 4 hour hike, 30 miles from Vegas'));
        $this->assertSame(['minutes' => null, 'miles' => null], RoadTrip::limits("4 days visiting Utah's Mighty 5 from Las Vegas"));
    }

    /** A straight road east along latitude 38 for $km, as [lon, lat] pairs every km. */
    private static function road(float $km): array
    {
        $perKm = 1 / (111.32 * cos(deg2rad(38)));

        return array_map(fn ($i) => [-112 + $i * $perKm, 38.0], range(0, (int) $km));
    }

    private static function station(string $name, float $kmEast, float $offKm = 0.3): array
    {
        return ['name' => $name, 'osm_ref' => 'N'.crc32($name), 'place' => 'Testville',
            'lat' => 38.0 + $offKm / 111.0, 'lon' => -112 + $kmEast / (111.32 * cos(deg2rad(38)))];
    }

    public function test_long_stretch_without_gas_is_found_with_the_last_station_before_it(): void
    {
        $g = RoadTrip::fuelGaps(self::road(300), [
            self::station('Start Gas', 5),
            self::station('Lonely Pump', 30),
            self::station('Far Away', 60, 20), // 20 km off the road: does not count
            self::station('End Gas', 240),
        ], 100);

        $this->assertSame(3, $g['stations']);
        $this->assertCount(1, $g['gaps']);
        $this->assertSame('Lonely Pump', $g['gaps'][0]['last_fuel']['name']);
        $this->assertEqualsWithDelta(130.5, $g['gaps'][0]['miles'], 1.5); // km 30 to 240
        $this->assertEqualsWithDelta(130.5, $g['max_gap_miles'], 1.5);
    }

    public function test_no_gap_when_stations_are_close_enough(): void
    {
        $g = RoadTrip::fuelGaps(self::road(200), [self::station('A', 10), self::station('B', 100), self::station('C', 190)], 100);
        $this->assertSame([], $g['gaps']);
    }

    public function test_best_order_keeps_both_ends_and_finds_the_shortest_middle(): void
    {
        // Points on a line at 0, 30, 10, 20, 40: start 0, end 40; best middle is 10, 20, 30.
        $x = [0, 30, 10, 20, 40];
        $cost = array_map(fn ($a) => array_map(fn ($b) => abs($a - $b), $x), $x);
        $best = RoadTrip::bestOrder($cost);
        $this->assertSame([0, 2, 3, 1, 4], $best['order']);
        $this->assertEquals(40.0, $best['cost']);
        $this->assertEquals(80.0, RoadTrip::pathCost($cost, [0, 1, 2, 3, 4]));
    }

    public function test_in_area_uses_the_boundary_with_a_little_slack(): void
    {
        $square = [[[[-113.1, 37.1], [-112.9, 37.1], [-112.9, 37.3], [-113.1, 37.3], [-113.1, 37.1]]]];
        $this->assertTrue(RoadTrip::inArea(37.2, -113.0, $square));         // inside
        $this->assertTrue(RoadTrip::inArea(37.31, -113.1, $square));        // 1 km past a corner
        $this->assertFalse(RoadTrip::inArea(37.174, -112.8135, $square));   // the far-off "Canyon Overlook"
    }

    public function test_detours_are_long_drives_for_short_crow_distances(): void
    {
        $this->assertTrue(RoadTrip::isDetour(17.0, 141));  // Springdale to the BLM "Canyon Overlook"
        $this->assertFalse(RoadTrip::isDetour(10.0, 19));  // up Zion Canyon
        $this->assertFalse(RoadTrip::isDetour(200.0, 180)); // a long highway day
        $this->assertFalse(RoadTrip::isDetour(5.0, 40));   // short, even if slow
    }

    // ------------------------------------------------------------ through the fact checker

    private array $legMinutes = [];

    private array $matrix = [];

    private array $fuelElements = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Http::fake(function ($req) {
            $url = $req->url();
            if (str_contains($url, '/route/v1/')) {
                $legs = array_map(fn ($m) => ['distance' => $m * 1609.344, 'duration' => $m * 60], $this->legMinutes);

                return Http::response(['code' => 'Ok', 'routes' => [[
                    'distance' => array_sum(array_column($legs, 'distance')), 'duration' => array_sum(array_column($legs, 'duration')),
                    'legs' => $legs, 'geometry' => ['coordinates' => self::road(array_sum($this->legMinutes) * 1.609)],
                ]]]);
            }
            if (str_contains($url, '/table/v1/')) {
                return Http::response(['code' => 'Ok', 'durations' => array_map(fn ($r) => array_map(fn ($m) => $m * 60, $r), $this->matrix)]);
            }
            if (str_contains($url, 'overpass')) {
                return Http::response(['elements' => $this->fuelElements]);
            }

            return Http::response([], 404);
        });
    }

    private static function stop(string $name, string $kind, ?string $park = null, ?string $arrive = null): array
    {
        return array_filter(['name' => $name, 'kind' => $kind, 'lat' => 38.0, 'lon' => -112.0, 'arrive' => $arrive, 'minutes' => 0,
            'park_code' => $park, 'sources' => ['S1']], fn ($v) => $v !== null);
    }

    public function test_day_over_the_travelers_own_limit_fails_timing(): void
    {
        $this->legMinutes = [150, 140]; // 4 h 50 min, under the default 8 h but over the 4 h asked for
        $items = (new FactChecker(new Sources))->check(['days' => [['stops' => [
            self::stop('Las Vegas', 'start', null, '08:00'), self::stop('Zion', 'park', 'zion'), self::stop('Bryce motel', 'lodging'),
        ]]]], 'Zion and Bryce, max 4 hours of driving a day')['items'];

        $this->assertSame('fail', $items['d0.timing']['status']);
        $this->assertStringContainsString('4 h 50 min of driving in one day (you asked for at most 4 h 0 min)', $items['d0.timing']['reason']);
    }

    public function test_gas_gap_is_shown_as_unverified_with_where_to_fill_up(): void
    {
        $this->legMinutes = [200]; // about 200 mi of road
        $this->fuelElements = [
            ['type' => 'node', 'id' => 1, 'lat' => 38.0, 'lon' => -112 + 5 / 87.7, 'tags' => ['name' => 'Sinclair', 'addr:city' => 'Hanksville']],
            ['type' => 'way', 'id' => 2, 'center' => ['lat' => 38.0, 'lon' => -112 + 300 / 87.7], 'tags' => ['brand' => "Love's"]],
        ];
        $result = (new FactChecker(new Sources))->check(['days' => [['stops' => [
            self::stop('Hanksville', 'start', null, '08:00'), self::stop('Green River motel', 'lodging'),
        ]]]], 'a road trip through Utah');

        $item = $result['items']['d0.fuel'];
        $this->assertSame('unverified', $item['status']);
        $this->assertStringContainsString('fill up at Sinclair, Hanksville', $item['reason']);
        $this->assertNotEmpty($result['fuel'][0]['gaps']);
    }

    public function test_short_days_skip_the_gas_lookup(): void
    {
        $this->legMinutes = [30];
        $result = (new FactChecker(new Sources))->check(['days' => [['stops' => [
            self::stop('Springdale', 'start', null, '08:00'), self::stop('Zion', 'park', 'zion'),
        ]]]]);

        $this->assertArrayNotHasKey('d0.fuel', $result['items']);
        Http::assertNotSent(fn ($req) => str_contains($req->url(), 'overpass'));
    }

    public function test_roundabout_park_order_fails_and_names_the_shorter_order(): void
    {
        $this->legMinutes = [60];
        // Las Vegas, Arches (far east), Zion (near Vegas), Bryce (middle), ending in Grand Junction past Arches. Minutes:
        $x = [0, 300, 60, 150, 320];
        $this->matrix = array_map(fn ($a) => array_map(fn ($b) => abs($a - $b), $x), $x);
        $day = fn (array $stops) => ['stops' => $stops];
        $items = (new FactChecker(new Sources))->check(['days' => [
            $day([self::stop('Las Vegas', 'start', null, '08:00'), self::stop('Arches National Park', 'park', 'arch')]),
            $day([self::stop('Zion National Park', 'park', 'zion'), self::stop('Bryce Canyon National Park', 'park', 'brca')]),
            $day([self::stop('Bryce motel', 'start', null, '08:00'), self::stop('Grand Junction airport', 'airport')]),
        ]])['items'];

        $this->assertSame('fail', $items['trip.order']['status']);
        $this->assertStringContainsString('Zion National Park → Bryce Canyon National Park → Arches National Park', $items['trip.order']['reason']);
        $this->assertContains('Park order: '.$items['trip.order']['reason'], FactChecker::failures(['items' => $items]));
    }

    public function test_far_off_same_named_place_fails_timing_as_a_detour(): void
    {
        $this->legMinutes = [141];
        $cafe = self::stop('Oscars Cafe', 'restaurant', null, '12:00');
        $cafe['lat'] = 37.1891; $cafe['lon'] = -113.0003;
        $overlook = self::stop('Canyon Overlook', 'viewpoint');
        $overlook['lat'] = 37.1740; $overlook['lon'] = -112.8135; $overlook['osm_ref'] = 'N9213075384';
        $items = (new FactChecker(new Sources))->check(['days' => [['stops' => [$cafe, $overlook]]]])['items'];

        $this->assertSame('fail', $items['d0.timing']['status']);
        $this->assertStringContainsString('Canyon Overlook is 10 mi from Oscars Cafe as the crow flies but 2 h 21 min by road', $items['d0.timing']['reason']);
    }

    public function test_efficient_park_order_passes(): void
    {
        $this->legMinutes = [60];
        $x = [0, 60, 150, 300, 0];
        $this->matrix = array_map(fn ($a) => array_map(fn ($b) => abs($a - $b), $x), $x);
        $items = (new FactChecker(new Sources))->check(['days' => [['stops' => [
            self::stop('Las Vegas', 'start', null, '08:00'), self::stop('Zion', 'park', 'zion'),
            self::stop('Bryce', 'park', 'brca'), self::stop('Arches', 'park', 'arch'), self::stop('Las Vegas', 'airport'),
        ]]]])['items'];

        $this->assertSame('pass', $items['trip.order']['status']);
    }
}
