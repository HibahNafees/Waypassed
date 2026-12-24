<?php

namespace Tests\Feature;

use App\Planner\FactChecker;
use App\Planner\PlanEnricher;
use App\Planner\Sources;
use App\Planner\ToolBox;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** T-248: "Stargazing in Zion" was planned for 14:00 and passed. No network. Sunrise 06:20, sunset 20:25, legs of 10 min. */
class StargazingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Http::fake(function ($req) {
            if (preg_match('#/route/v1/[^/]+/([^?]+)#', $req->url(), $m)) {
                $n = count(explode(';', urldecode($m[1]))) - 1;

                return Http::response(['code' => 'Ok', 'routes' => [['distance' => 5000 * $n, 'duration' => 600 * $n,
                    'legs' => array_fill(0, $n, ['distance' => 5000, 'duration' => 600]), 'geometry' => ['coordinates' => [[-113, 37.2], [-112.9, 37.2]]]]]]);
            }
            if (str_contains($req->url(), 'open-meteo')) {
                return Http::response(['daily' => ['time' => ['2027-05-12'], 'temperature_2m_max' => [80], 'temperature_2m_min' => [50], 'weather_code' => [0],
                    'wind_speed_10m_max' => [5], 'precipitation_sum' => [0], 'sunrise' => ['2027-05-12T06:20'], 'sunset' => ['2027-05-12T20:25']]]);
            }

            return Http::response([], 404);
        });
    }

    private static function stop(string $name, string $kind, ?string $arrive, int $minutes = 60): array
    {
        return ['name' => $name, 'kind' => $kind, 'lat' => 37.2, 'lon' => -112.98, 'arrive' => $arrive, 'minutes' => $minutes, 'sources' => ['S1']];
    }

    private function timing(string $starsAt, string $campAt, int $minutes = 60, string $name = 'Stargazing in Zion'): array
    {
        return (new FactChecker(new Sources))->check(['days' => [['date' => '2027-05-12', 'stops' => [
            self::stop('Springdale', 'start', '04:00', 0), self::stop($name, 'viewpoint', $starsAt, $minutes), self::stop('Camp', 'campground', $campAt, 0),
        ]]]])['items']['d0.timing'];
    }

    /** T-250: the service answers in today's UTC offset; the trip's own date decides the clock. */
    public function test_sunset_uses_the_clock_of_the_trip_date(): void
    {
        $answer = fn (int $offset) => Http::response(['timezone' => 'America/Denver', 'utc_offset_seconds' => $offset, 'daily' => ['time' => ['x'],
            'sunrise' => ['2026-05-12T05:25'], 'sunset' => ['2026-05-12T19:31']]]);
        foreach ([[-25200, '2027-05-12', '20:31'], [-21600, '2027-05-12', '19:31'], [-21600, '2027-01-12', '18:31'], [-25200, '2027-01-12', '19:31']] as [$offset, $date, $expect]) {
            Cache::flush();
            Http::swap(new \Illuminate\Http\Client\Factory);
            Http::fake(fn () => $answer($offset));
            $this->assertSame($expect, (new Sources)->weather(37.2, -112.98, $date, $date)['data']['days'][0]['sunset'], "$date $offset");
        }
    }

    public function test_night_stops_are_recognised_by_name(): void
    {
        foreach (['Stargazing in Zion', 'Night Sky Program', 'Star Party', 'Star-gazing at Mather Point', 'Explore the Dark Skies'] as $n) {
            $this->assertTrue(FactChecker::isNight(['name' => $n, 'kind' => 'viewpoint']), $n);
        }
        $this->assertFalse(FactChecker::isNight(['name' => 'Cherry Springs Dark Sky Park', 'kind' => 'park']));
        $this->assertFalse(FactChecker::isNight(['name' => 'Canyon Overlook', 'kind' => 'viewpoint']));
        $this->assertFalse(FactChecker::isNight(['name' => 'Stargazing Inn', 'kind' => 'lodging']));
    }

    public function test_daytime_stargazing_fails_and_after_dark_or_before_dawn_passes(): void
    {
        $t = $this->timing('14:00', '18:00');
        $this->assertSame('fail', $t['status']);
        $this->assertStringContainsString('Stargazing in Zion at 14:00 is in daylight', $t['reason']);

        $this->assertSame('pass', $this->timing('21:10', '22:30')['status']);
        $this->assertSame('pass', $this->timing('23:00', '00:15')['status']); // over midnight
        $this->assertSame('pass', $this->timing('04:30', '08:00')['status']);
        $this->assertSame('fail', $this->timing('23:50', '01:10')['status']);
    }

    public function test_other_outdoor_stops_still_must_end_before_sunset(): void
    {
        $t = $this->timing('20:30', '22:00', 60, 'Canyon Overlook');
        $this->assertSame('fail', $t['status']);
        $this->assertStringContainsString('after sunset', $t['reason']);
    }

    public function test_planner_moves_stargazing_after_dark_before_the_overnight_stop(): void
    {
        $place = fn ($ref, $name) => ['osm_ref' => $ref, 'name' => $name, 'lat' => 37.2, 'lon' => -112.98];
        $tools = new ToolBox(new Sources, ['S1' => ['tool' => 'nearby_places', 'input' => [], 'url' => 'x', 'fetched_at' => now()->toIso8601String(),
            'data' => [$place('N1', 'Motel'), $place('N2', 'Stargazing in Zion'), $place('N3', 'Cafe')]]]);
        $s = fn ($ref, $name, $kind, $at, $min) => ['ref' => $ref, 'name' => $name, 'kind' => $kind, 'arrive' => $at, 'minutes' => $min];
        [$plan, $problems] = (new PlanEnricher($tools))->enrich(['days' => [['day' => 1, 'stops' => [
            $s('N1', 'Motel', 'start', '09:00', 0), $s('N2', 'Stargazing in Zion', 'viewpoint', '14:00', 60),
            $s('N3', 'Cafe', 'restaurant', '18:00', 60), $s('N1', 'Motel', 'lodging', '19:30', 0)]]]], '2027-05-12');

        $this->assertSame([], $problems);
        $stops = $plan['days'][0]['stops'];
        $this->assertSame(['Motel', 'Cafe', 'Stargazing in Zion', 'Motel'], array_column($stops, 'name'));
        $this->assertSame(['09:00', '18:00', '21:10', '22:25'], array_column($stops, 'arrive'));
    }
}
