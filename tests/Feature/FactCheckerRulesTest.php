<?php

namespace Tests\Feature;

use App\Planner\FactChecker;
use App\Planner\Sources;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** T-194 / T-195 rules, from the 2026-12-08 test trips. No network: every source call fails. */
class FactCheckerRulesTest extends TestCase
{
    /** What the OSM lookup returns in a test; every other source call fails. */
    private array $osm = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(fn ($req) => str_contains($req->url(), '/lookup') && $this->osm !== []
            ? Http::response($this->osm)
            : Http::response([], 404));
    }

    private static function stop(string $name, string $kind, ?string $arrive = null, int $minutes = 60): array
    {
        return ['name' => $name, 'kind' => $kind, 'lat' => 37.0, 'lon' => -112.0, 'arrive' => $arrive, 'minutes' => $minutes, 'sources' => ['S1']];
    }

    private function check(array $days, ?string $request = null): array
    {
        return (new FactChecker(new Sources))->check(['days' => $days], $request)['items'];
    }

    public function test_requested_days_are_read_from_the_request(): void
    {
        $this->assertSame(2, FactChecker::requestedDays('A weekend in Yosemite from San Francisco'));
        $this->assertSame(3, FactChecker::requestedDays('a long weekend in Zion'));
        $this->assertSame(4, FactChecker::requestedDays("4 days visiting Utah's Mighty 5"));
        $this->assertSame(5, FactChecker::requestedDays('a five-day trip to Yellowstone'));
        $this->assertNull(FactChecker::requestedDays('Acadia for fall colors'));
    }

    public function test_weekend_that_became_three_days_fails(): void
    {
        $day = ['stops' => [self::stop('Tunnel View', 'viewpoint'), self::stop('Lower Yosemite Fall', 'hike')]];
        $items = $this->check([$day, $day, $day], 'A weekend in Yosemite from San Francisco');

        $this->assertSame('fail', $items['trip.length']['status']);
        $this->assertStringContainsString('asked for 2 days; the plan has 3', $items['trip.length']['reason']);
    }

    public function test_full_day_with_only_campgrounds_fails(): void
    {
        $camp = self::stop('Canyon Campground', 'campground');
        $items = $this->check([
            ['stops' => [self::stop('Salt Lake City', 'start'), self::stop('Old Faithful', 'sight'), self::stop('Grand Prismatic', 'viewpoint')]],
            ['title' => 'Geysers and Thermal Basins', 'stops' => [self::stop('Madison Campground', 'campground'), $camp]],
            ['stops' => [$camp, self::stop('Lamar Valley', 'viewpoint'), self::stop('Hayden Valley', 'viewpoint')]],
        ]);

        $this->assertSame('fail', $items['d1.content']['status']);
        $this->assertStringContainsString('"Geysers and Thermal Basins") has only 0 thing(s)', $items['d1.content']['reason']);
        $this->assertArrayNotHasKey('d0.content', $items);
        $this->assertArrayNotHasKey('d2.content', $items);
    }

    public function test_late_dinner_and_after_midnight_check_in_fail_timing(): void
    {
        $items = $this->check([['stops' => [
            self::stop('Bryce Canyon Lodge', 'start', '08:00', 0),
            self::stop('Rock Reef Cafe', 'restaurant', '23:00'),
            self::stop('Torrey Motel', 'lodging', '00:05', 0),
        ]]]);

        $reason = $items['d0.timing']['reason'];
        $this->assertSame('fail', $items['d0.timing']['status']);
        $this->assertStringContainsString('Rock Reef Cafe at 23:00 is too late', $reason);
        $this->assertStringContainsString('arrives at Torrey Motel at 00:05', $reason);
    }

    public function test_normal_evening_passes_the_late_rules(): void
    {
        $items = $this->check([['stops' => [
            self::stop('Springdale', 'start', '08:00', 0),
            self::stop('Oscar\'s Cafe', 'restaurant', '19:00'),
            self::stop('Zion Lodge', 'lodging', '21:00', 0),
        ]]]);

        $this->assertSame('pass', $items['d0.timing']['status']);
    }

    public function test_wishes_are_read_from_the_request(): void
    {
        $this->assertSame(['walks or hikes', 'views'], array_keys(FactChecker::wishes('easy walks and big views')));
        $this->assertSame(['geysers', 'wildlife'], array_keys(FactChecker::wishes('wildlife watching and geysers, camping')));
        $this->assertSame([], FactChecker::wishes('Acadia for fall colors'));
    }

    public function test_plan_without_what_was_asked_for_fails(): void
    {
        // The Yosemite rerun: "easy walks and big views", got a film, a visitor center and Junior Ranger.
        $items = $this->check([['stops' => [
            self::stop('Yosemite Exploration Center', 'sight'),
            self::stop('Spirit of Yosemite film', 'sight'),
        ]]], 'A weekend in Yosemite, easy walks and big views');

        $this->assertSame('fail', $items['trip.wishes']['status']);
        $this->assertStringContainsString('walks or hikes, views', $items['trip.wishes']['reason']);
    }

    public function test_geysers_count_when_a_thing_to_do_names_them_but_not_a_lodge(): void
    {
        $lodge = self::stop('Old Faithful Inn', 'lodging');
        $items = $this->check([['stops' => [$lodge, self::stop('Canyon Village', 'sight')]]], 'geysers please');
        $this->assertSame('fail', $items['trip.wishes']['status']);

        $geyser = self::stop('Upper Geyser Basin', 'hike') + ['details' => 'Boardwalk to Old Faithful'];
        $items = $this->check([['stops' => [$lodge, $geyser]]], 'geysers please');
        $this->assertSame('pass', $items['trip.wishes']['status']);
    }

    public function test_stop_kind_must_fit_what_osm_says_it_is(): void
    {
        // The Yellowstone rerun: a gas station, a cafeteria, a lodge and a village all labeled "sight".
        $this->assertStringContainsString('gas station', FactChecker::kindMismatch('sight', 'amenity/fuel'));
        $this->assertStringContainsString('restaurant', FactChecker::kindMismatch('sight', 'amenity/restaurant'));
        $this->assertStringContainsString('lodging', FactChecker::kindMismatch('sight', 'tourism/hotel'));
        $this->assertStringContainsString('town or village', FactChecker::kindMismatch('sight', 'place/village'));
        $this->assertStringContainsString('parking', FactChecker::kindMismatch('viewpoint', 'amenity/parking'));
        $this->assertStringContainsString('attraction', FactChecker::kindMismatch('restaurant', 'tourism/attraction'));

        $this->assertNull(FactChecker::kindMismatch('sight', 'natural/geyser'));
        $this->assertNull(FactChecker::kindMismatch('viewpoint', 'tourism/viewpoint'));
        $this->assertNull(FactChecker::kindMismatch('hike', 'highway/trailhead'));
        $this->assertNull(FactChecker::kindMismatch('fuel', 'amenity/fuel'));
        $this->assertNull(FactChecker::kindMismatch('lodging', 'tourism/motel'));
        $this->assertNull(FactChecker::kindMismatch('sight', ''));
    }

    public function test_mislabeled_stops_fail_and_do_not_fill_the_day(): void
    {
        $this->osm = [
            ['osm_type' => 'node', 'osm_id' => 1, 'category' => 'amenity', 'type' => 'fuel', 'lat' => '37.0', 'lon' => '-112.0', 'name' => 'Old Faithful Upper Service Station'],
            ['osm_type' => 'node', 'osm_id' => 2, 'category' => 'place', 'type' => 'village', 'lat' => '37.0', 'lon' => '-112.0', 'name' => 'Canyon Village'],
        ];
        $camp = self::stop('Canyon Campground', 'campground');
        $items = $this->check([
            ['stops' => [self::stop('Salt Lake City', 'start')]],
            ['title' => 'Geysers', 'stops' => [$camp,
                self::stop('Old Faithful Upper Service Station', 'sight') + ['osm_ref' => 'N1'],
                self::stop('Canyon Village', 'sight') + ['osm_ref' => 'N2'], $camp]],
            ['stops' => [$camp]],
        ], '3 days, geysers please');

        $this->assertSame('fail', $items['d1.s1']['status']);
        $this->assertStringContainsString('gas station', $items['d1.s1']['reason']);
        $this->assertSame('fail', $items['d1.s2']['status']);
        $this->assertSame('fail', $items['d1.content']['status']);
        $this->assertSame('fail', $items['trip.wishes']['status']); // "Old Faithful" in a gas station's name doesn't count
    }

    public function test_outdoor_places_without_hours_pass(): void
    {
        $this->osm = [['osm_type' => 'node', 'osm_id' => 3, 'category' => 'natural', 'type' => 'geyser', 'lat' => '37.0', 'lon' => '-112.0', 'name' => 'Old Faithful']];
        $items = $this->check([['stops' => [self::stop('Old Faithful', 'sight') + ['osm_ref' => 'N3']]]]);

        $this->assertSame('pass', $items['d0.s0']['status']);
        $this->assertStringContainsString('outdoor place', $items['d0.s0']['reason']);
    }
}
