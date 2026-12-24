<?php

namespace Tests\Feature;

use App\Planner\Digest;
use App\Planner\FactChecker;
use App\Planner\PlanEnricher;
use App\Planner\RoadTrip;
use App\Planner\Sources;
use App\Planner\ToolBox;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** City trips (T-238): city_details places, geocoded hotels accepted, car-free walk/transit estimates. No network. */
class CityTripTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Http::fake(['*' => Http::response([], 404)]);
    }

    public function test_car_free_requests_are_recognised(): void
    {
        foreach (['3 days in Chicago, staying downtown, no car', 'Paris by metro', 'a car-free weekend in Boston',
            "We won't be driving, public transport only", 'Rome on foot'] as $r) {
            $this->assertTrue(RoadTrip::carFree($r), $r);
        }
        foreach (['Zion and Bryce from Las Vegas', 'a scenic drive along the coast', 'rent a car in Denver'] as $r) {
            $this->assertFalse(RoadTrip::carFree($r), $r);
        }
    }

    public function test_short_hops_are_walks_and_long_ones_transit(): void
    {
        $artInstitute = ['lat' => 41.8796, 'lon' => -87.6237];
        $millennium = ['lat' => 41.8826, 'lon' => -87.6226];   // ~0.35 km
        $scienceMuseum = ['lat' => 41.7906, 'lon' => -87.5830]; // ~10 km
        $legs = RoadTrip::cityLegs([$artInstitute, $millennium, $scienceMuseum]);

        $this->assertSame('walk', $legs[0]['mode']);
        $this->assertLessThan(10, $legs[0]['minutes']);
        $this->assertSame('transit', $legs[1]['mode']);
        $this->assertGreaterThan(50, $legs[1]['minutes']);
        $this->assertSame(['walk_minutes' => $legs[0]['minutes'], 'walk_km' => round($legs[0]['km'], 1), 'transit_minutes' => $legs[1]['minutes'], 'transit_rides' => 1],
            RoadTrip::cityTotals($legs));
    }

    private function tools(): ToolBox
    {
        return new ToolBox(new Sources, [
            'S1' => ['tool' => 'city_details', 'input' => ['query' => 'Chicago'], 'url' => 'x', 'fetched_at' => now()->toIso8601String(),
                'data' => [['name' => 'Chicago, Illinois', 'lat' => 41.8781, 'lon' => -87.6298, 'kind' => 'boundary/administrative', 'osm_ref' => 'R122604']]],
            'S2' => ['tool' => 'geocode', 'input' => ['query' => 'Residence Inn Chicago Downtown'], 'url' => 'x', 'fetched_at' => now()->toIso8601String(),
                'data' => [['name' => 'Residence Inn Chicago Downtown/Loop', 'lat' => 41.8817, 'lon' => -87.6321, 'kind' => 'tourism/hotel', 'osm_ref' => 'W123']]],
            'S3' => ['tool' => 'nearby_places', 'input' => ['kind' => 'museum'], 'url' => 'x', 'fetched_at' => now()->toIso8601String(),
                'data' => [['osm_ref' => 'W1', 'name' => 'Art Institute of Chicago', 'lat' => 41.8796, 'lon' => -87.6237],
                    ['osm_ref' => 'W2', 'name' => 'Museum of Science and Industry', 'lat' => 41.7906, 'lon' => -87.5830]]],
        ]);
    }

    public function test_city_details_digest_lists_the_city_as_a_ref(): void
    {
        $d = Digest::of('S1', 'city_details', [['name' => 'Chicago, Illinois', 'lat' => 41.8781, 'lon' => -87.6298]]);
        $this->assertSame('S1#0', $d['data'][0]['ref']);
    }

    public function test_car_free_plan_gets_walk_and_transit_legs_and_a_geocoded_hotel_is_accepted(): void
    {
        $plan = ['travel_mode' => 'car-free', 'days' => [['day' => 1, 'title' => 'Museums', 'stops' => [
            ['ref' => 'S1#0', 'name' => 'Chicago', 'kind' => 'start', 'arrive' => '09:00'],
            ['ref' => 'W1', 'name' => 'Art Institute of Chicago', 'kind' => 'sight', 'minutes' => 180],
            ['ref' => 'W2', 'name' => 'Museum of Science and Industry', 'kind' => 'sight', 'minutes' => 150],
            ['ref' => 'S2#0', 'name' => 'Residence Inn Chicago Downtown/Loop', 'kind' => 'lodging'],
        ], 'skip_if_short' => ['W2', 'N999', 'the river walk']]]];
        [$out, $problems] = (new PlanEnricher($this->tools()))->enrich($plan, null);

        $this->assertSame([], $problems);
        $day = $out['days'][0];
        $this->assertArrayNotHasKey('drive', $day);
        $this->assertSame(2, $day['transit']['transit_rides']); // out to the science museum and back to the hotel
        $this->assertSame('W123', $day['stops'][3]['osm_ref']);
        $this->assertArrayNotHasKey('osm_ref', $day['stops'][0]); // the city itself: no opening-hours check
        $this->assertSame(['Museum of Science and Industry', 'the river walk'], $day['skip_if_short']); // names, not refs
        Http::assertNotSent(fn ($req) => str_contains($req->url(), 'osrm'));
    }

    public function test_car_free_check_skips_driving_and_labels_estimates(): void
    {
        $s = fn ($n, $k, $lat, $lon, $arr = null) => array_filter(['name' => $n, 'kind' => $k, 'lat' => $lat, 'lon' => $lon, 'arrive' => $arr, 'minutes' => 60, 'sources' => ['S1']], fn ($v) => $v !== null);
        $r = (new FactChecker(new Sources))->check(['travel_mode' => 'car-free', 'days' => [['stops' => [
            $s('Hotel', 'start', 41.8817, -87.6321, '09:00'), $s('Art Institute', 'sight', 41.8796, -87.6237), $s('Science Museum', 'sight', 41.7906, -87.5830),
        ]]]], '3 days in Chicago, no car');

        $this->assertArrayNotHasKey('d0.drive', $r['items']);
        $this->assertArrayNotHasKey('d0.fuel', $r['items']);
        $this->assertSame('unverified', $r['items']['d0.transit']['status']);
        $this->assertStringContainsString('1 transit ride', $r['items']['d0.transit']['reason']);
        $this->assertCount(3, $r['routes'][0]);
        Http::assertNotSent(fn ($req) => str_contains($req->url(), 'osrm') || str_contains($req->url(), 'overpass'));
    }
}
