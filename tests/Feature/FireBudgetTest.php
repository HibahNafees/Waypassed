<?php

namespace Tests\Feature;

use App\Ai\BudgetExceeded;
use App\Ai\FireBudget;
use App\Ai\FireClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The $2/month Fire cap (owner decision 2026-12-08). No real Fire calls: HTTP is faked. */
class FireBudgetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'planner.vault_enabled' => false,
            'planner.model' => 'gpt-4o-mini',
            'planner.fallback_models' => [],
            'planner.fire.monthly_budget_usd' => 2.00,
            'planner.fire.max_usd_per_plan' => 0.15,
            'planner.fire.budget_timezone' => 'America/New_York',
        ]);
        putenv('FIRE_API_KEY=test-key');
        Carbon::setTestNow('2026-12-10 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        putenv('FIRE_API_KEY');
        parent::tearDown();
    }

    private function fakeFire(mixed $chat): void
    {
        Http::fake([
            '*/v1/models' => Http::response(['models' => [
                ['species_name' => 'gpt-4o-mini', 'price' => ['input_per_1k' => 0.000225, 'output_per_1k' => 0.0009]],
                ['species_name' => 'qwen-3-8-27b', 'price' => ['input_per_1k' => 0.000675, 'output_per_1k' => 0.0048]],
            ]]),
            '*/v1/chat' => $chat,
        ]);
    }

    private function spend(float $usd, string $at = '2026-12-05 12:00:00', string $status = 'done'): void
    {
        DB::table('fire_calls')->insert(['model' => 'gpt-4o-mini', 'status' => $status, 'reserved_usd' => $usd,
            'price_usd' => $status === 'done' ? $usd : null, 'created_at' => $at, 'updated_at' => $at]);
    }

    public function test_records_the_price_fire_charged(): void
    {
        $this->fakeFire(Http::response(['content' => 'ok', 'usage' => ['input' => 1000, 'output' => 2], 'meta' => ['price' => ['usd' => 0.00025]], 'call_id' => 'abc']));

        $r = (new FireClient)->chat('sys', [['role' => 'user', 'content' => 'hi']], 64);

        $this->assertSame('ok', $r['content']);
        $row = DB::table('fire_calls')->first();
        $this->assertSame('done', $row->status);
        $this->assertEqualsWithDelta(0.00025, (float) $row->price_usd, 1e-9);
        $this->assertEqualsWithDelta(0.00025, (new FireBudget)->committed(), 1e-9);
    }

    public function test_refuses_before_sending_when_the_call_could_pass_two_dollars(): void
    {
        $this->fakeFire(Http::response(['content' => 'ok']));
        $this->spend(1.999);

        try {
            (new FireClient)->chat('sys', [['role' => 'user', 'content' => 'hi']], 8192);
            $this->fail('Call should have been refused.');
        } catch (BudgetExceeded $e) {
            $this->assertStringContainsString('Jan 1, 2027', $e->getMessage());
        }
        Http::assertNotSent(fn ($req) => str_ends_with($req->url(), '/v1/chat'));
        $this->assertSame(1, DB::table('fire_calls')->count());
    }

    public function test_calls_in_flight_count_against_the_cap(): void
    {
        $this->fakeFire(Http::response(['content' => 'ok']));
        $this->spend(1.995, status: 'pending'); // another call running right now

        $this->expectException(BudgetExceeded::class);
        (new FireClient)->chat('sys', [['role' => 'user', 'content' => 'hi']], 8192);
    }

    public function test_last_months_spend_does_not_count_and_month_follows_new_york(): void
    {
        $this->spend(2.00, '2026-11-30 12:00:00');
        $this->spend(0.50, '2026-12-01 04:30:00'); // Nov 30, 23:30 in New York: still November
        $budget = new FireBudget;

        $this->assertEqualsWithDelta(0.0, $budget->committed(), 1e-9);
        $this->assertTrue($budget->canStartPlan());
        $this->assertSame('2027-01-01', $budget->nextReset()->toDateString());
    }

    public function test_unbilled_provider_errors_cost_nothing_but_other_5xx_count_worst_case(): void
    {
        $this->fakeFire(Http::sequence()
            ->push(['error_code' => 'PROVIDER_UNAVAILABLE', 'description' => 'EdenAI error'], 502)
            ->push(['error' => 'boom'], 500));
        $client = new FireClient;

        foreach ([1, 2] as $_) {
            try {
                $client->chat('sys', [['role' => 'user', 'content' => 'hi']], 64);
            } catch (\RuntimeException) {
            }
        }

        $rows = DB::table('fire_calls')->orderBy('id')->get();
        $this->assertSame(['failed', 'unknown'], $rows->pluck('status')->all());
        $this->assertEqualsWithDelta((float) $rows[1]->reserved_usd, (new FireBudget)->committed(), 1e-9);
    }

    public function test_one_plan_cannot_pass_its_own_cap(): void
    {
        $this->fakeFire(Http::response(['content' => 'ok']));
        DB::table('fire_calls')->insert(['trip_id' => 7, 'model' => 'gpt-4o-mini', 'status' => 'done', 'reserved_usd' => 0.149,
            'price_usd' => 0.149, 'created_at' => now(), 'updated_at' => now()]);

        $this->expectException(BudgetExceeded::class);
        (new FireClient)->chat('sys', [['role' => 'user', 'content' => 'hi']], 8192, tripId: 7);
    }

    public function test_form_closes_when_less_than_one_plan_is_left(): void
    {
        $this->spend(1.90);

        $this->get('/')->assertOk()->assertSee('The planner is at capacity right now')->assertDontSee('budget')->assertDontSee('plan my trip →</button>', false); // T-240: no budget on public pages
        $this->post('/trips', ['request' => 'Two days in Zion from Las Vegas please', 'travelers' => 2])
            ->assertSessionHasErrors('request');
        $this->assertSame(0, DB::table('trips')->count());
    }

    public function test_falls_back_when_upstream_refuses_the_main_model(): void
    {
        config(['planner.fallback_models' => ['qwen-3-8-27b']]);
        $unavailable = Http::response(['error_code' => 'PROVIDER_UNAVAILABLE', 'description' => 'EdenAI error'], 502);
        $this->fakeFire(function ($req) use ($unavailable) {
            return $req['species_name'] === 'gpt-4o-mini'
                ? $unavailable
                : Http::response(['content' => 'ok', 'usage' => ['input' => 900, 'output' => 2], 'meta' => ['price' => ['usd' => 0.0007]]]);
        });

        $r = (new FireClient)->chat('sys', [['role' => 'user', 'content' => 'hi']], 64);
        $this->assertSame('ok', $r['content']);
        $this->assertSame('qwen-3-8-27b', $r['model']);
        $this->assertSame([['gpt-4o-mini', 'failed'], ['qwen-3-8-27b', 'done']],
            DB::table('fire_calls')->orderBy('id')->get()->map(fn ($c) => [$c->model, $c->status])->all());
        $this->assertEqualsWithDelta(0.0007, (new FireBudget)->committed(), 1e-9);

        // The refused model is skipped on the next call instead of being retried first.
        (new FireClient)->chat('sys', [['role' => 'user', 'content' => 'hi']], 64);
        $this->assertSame(1, DB::table('fire_calls')->where('model', 'gpt-4o-mini')->count());
    }

    public function test_reports_unavailable_when_every_model_is_refused(): void
    {
        config(['planner.fallback_models' => ['qwen-3-8-27b']]);
        $this->fakeFire(Http::response(['error_code' => 'PROVIDER_UNAVAILABLE'], 502));

        try {
            (new FireClient)->chat('sys', [['role' => 'user', 'content' => 'hi']], 64);
            $this->fail('Should have thrown.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('unavailable', $e->getMessage());
        }
        $this->assertSame(2, DB::table('fire_calls')->where('status', 'failed')->count());
        $this->assertEqualsWithDelta(0.0, (new FireBudget)->committed(), 1e-9);
    }
}
