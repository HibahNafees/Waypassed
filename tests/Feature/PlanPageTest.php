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
}
