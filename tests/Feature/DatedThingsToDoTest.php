<?php

namespace Tests\Feature;

use App\Planner\Digest;
use App\Planner\FactChecker;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** T-200: NPS things-to-do that name a year (events, exhibitions) only fit trips in that year. */
class DatedThingsToDoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-08');
    }

    public function test_entry_for_another_year_does_not_fit(): void
    {
        $why = FactChecker::wrongYear('Grand Canyon Celebration of Art Exhibition 2026', '2027-03-20');
        $this->assertSame('Dated 2026 event, but the trip is in 2027.', $why);
    }

    public function test_entry_for_the_trip_year_or_undated_fits(): void
    {
        $this->assertNull(FactChecker::wrongYear('Celebration of Art 2027', '2027-03-20'));
        $this->assertNull(FactChecker::wrongYear('Star Party 2026-2027', [2027]));
        $this->assertNull(FactChecker::wrongYear('Hike the Bright Angel Trail', '2027-03-20'));
        $this->assertNull(FactChecker::wrongYear('Route 66 Drive', '2027-03-20'), 'non-year numbers are ignored');
    }

    public function test_without_a_date_only_past_years_are_dropped(): void
    {
        $this->assertSame('Dated 2025 event: it is in the past.', FactChecker::wrongYear('Art Show 2025', null));
        $this->assertNull(FactChecker::wrongYear('Art Show 2026', null));
    }

    public function test_digest_hides_other_year_entries_from_the_model(): void
    {
        $thing = fn ($id, $title) => ['id' => $id, 'title' => $title, 'lat' => 36.06, 'lon' => -112.14, 'activities' => [], 'season' => []];
        $park = ['park_code' => 'grca', 'name' => 'Grand Canyon National Park', 'things_to_do' => [
            $thing('a', 'Celebration of Art Exhibition 2026'),
            $thing('b', 'Watch Sunset at Hopi Point'),
        ]];

        $refs = array_column(Digest::of('S1', 'park_details', $park, [], [2027])['data']['things_to_do'], 'ref');
        $this->assertSame(['b'], $refs);
    }
}
