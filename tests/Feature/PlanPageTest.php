<?php

namespace Tests\Feature;

use App\Models\Trip;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A finished plan page renders, for a driving trip and a car-free city trip (T-238: a Blade typo broke every plan page). */
class PlanPageTest extends TestCase
{
    use RefreshDatabase;

    private static function stop(string $name, string $kind, float $lat, float $lon, string $arrive): array
    {
        return ['name' => $name, 'kind' => $kind, 'lat' => $lat, 'lon' => $lon, 'arrive' => $arrive, 'minutes' => 60, 'sources' => ['S1']];
    }

    private function trip(array $day, array $items, array $fuel = []): Trip
    {
        return Trip::create([
            'request' => 'test', 'travelers' => 2, 'status' => 'done', 'checked_at' => now(),
            'plan' => ['title' => 'Test trip', 'summary' => 'A test.', 'days' => [$day + ['day' => 1, 'title' => 'Day one']]],
            'evidence' => [], 'routes' => [], 'checks' => ['items' => $items, 'weather' => [], 'fuel' => $fuel],
        ]);
    }

    private static function item(string $status, string $reason): array
    {
        return ['label' => 'x', 'status' => $status, 'reason' => $reason, 'source_url' => null, 'checked_at' => now()->toIso8601String()];
    }

    public function test_driving_trip_page_shows_drive_gas_warning_and_park_order(): void
    {
        $trip = $this->trip(
            ['stops' => [self::stop('Moab', 'start', 38.57, -109.55, '08:00'), self::stop('Zion', 'park', 37.30, -113.03, '14:00')],
                'drive' => ['miles' => 340, 'minutes' => 330, 'sources' => ['S1']]],
            ['d0.drive' => self::item('pass', 'Matches.'), 'd0.fuel' => self::item('unverified', 'No gas for 104 mi (mile 53 to 157): fill up at Maverik, Green River.'),
                'trip.order' => self::item('pass', 'Parks are visited in an efficient order (Arches → Zion).')],
            [0 => ['gaps' => [['miles' => 104]]]],
        );

        $this->get(route('trips.show', $trip))->assertOk()
            ->assertSee('340 mi')
            ->assertSee('fill up at Maverik, Green River')
            ->assertSee('Parks are visited in an efficient order');
    }

    public function test_car_free_city_page_shows_walking_and_transit(): void
    {
        $trip = $this->trip(
            ['stops' => [self::stop('Hotel', 'lodging', 41.88, -87.63, '09:00'), self::stop('Art Institute', 'sight', 41.88, -87.62, '09:30')],
                'transit' => ['walk_minutes' => 25, 'walk_km' => 1.6, 'transit_minutes' => 50, 'transit_rides' => 2, 'estimate' => true]],
            ['d0.transit' => self::item('unverified', 'Estimates, not timetables.')],
        );

        $this->get(route('trips.show', $trip))->assertOk()
            ->assertSee('25 min walking')
            ->assertSee('2 transit rides');
    }

    /** T-246: a day with no drive check whose timing failed used to throw an undefined-key error. */
    public function test_car_free_day_with_failed_timing_still_renders(): void
    {
        $trip = $this->trip(
            ['stops' => [self::stop('Hotel', 'lodging', 41.88, -87.63, '09:00'), self::stop('Art Institute', 'sight', 41.88, -87.62, '09:30')]],
            ['d0.timing' => self::item('fail', 'Too late in the day.')],
        );

        $this->get(route('trips.show', $trip))->assertOk()->assertSee('Too late in the day.');
    }

    public function test_bike_trip_page_shows_ride_and_failed_ride_reason(): void
    {
        $trip = $this->trip(
            ['stops' => [self::stop('Springdale', 'start', 37.19, -113.0, '09:00'), self::stop('South Campground', 'campground', 37.2, -112.99, '15:00')],
                'ride' => ['miles' => 38.2, 'km' => 61.5, 'minutes' => 250, 'climb_ft' => 1850, 'climb_m' => 564, 'sources' => ['S1']]],
            ['d0.ride' => self::item('fail', 'Bike route could not be recalculated.')],
        );

        $this->get(route('trips.show', $trip))->assertOk()
            ->assertSee('38.2 mi (61.5 km)')
            ->assertSee('1,850 ft climbing')
            ->assertSee('Bike route could not be recalculated.')
            ->assertDontSee('🚗');
    }

    /** T-252: the planning page used to reload itself every 4 s, which looked like flickering. */
    public function test_planning_page_polls_a_status_instead_of_reloading(): void
    {
        $trip = Trip::create(['request' => 'test', 'travelers' => 2, 'status' => 'planning', 'progress' => 'Checking weather']);
        $html = $this->get(route('trips.show', $trip))->assertOk()->assertSee('Checking weather')->getContent();
        $this->assertStringNotContainsString('http-equiv="refresh"', preg_replace('#<noscript>.*?</noscript>#s', '', $html));
        $this->assertStringContainsString('/status', $html);

        $this->get(route('trips.status', $trip))->assertOk()->assertExactJson(['finished' => false, 'progress' => 'Checking weather']);
        $trip->setProgress('failed');
        $this->get(route('trips.status', $trip))->assertJson(['finished' => true]);
    }
}
