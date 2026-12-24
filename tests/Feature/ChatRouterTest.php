<?php

namespace Tests\Feature;

use App\Ai\BudgetExceeded;
use App\Ai\ChatRouter;
use App\Ai\FireBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/** Free Gemini first, free Groq second, paid Fire last (owner, 2026-12-08). HTTP is faked: no real calls. */
class ChatRouterTest extends TestCase
{
    use RefreshDatabase;

    private const KEYS = ['GEMINI_API_KEY', 'GROQ_API_KEY', 'FIRE_API_KEY'];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'planner.vault_enabled' => false,
            'planner.providers' => ['gemini', 'groq', 'fire'],
            'planner.free_max_wait_seconds' => 30,
            'planner.model' => 'gpt-4o-mini',
            'planner.fallback_models' => [],
            'planner.fire.monthly_budget_usd' => 2.00,
            'planner.fire.max_usd_per_plan' => 0.15,
        ]);
        foreach (self::KEYS as $k) {
            putenv("$k=test-key");
        }
        Sleep::fake();
    }

    protected function tearDown(): void
    {
        foreach (self::KEYS as $k) {
            putenv($k);
        }
        parent::tearDown();
    }

    private static function ok(string $text): array
    {
        return ['choices' => [['message' => ['content' => $text], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 500, 'completion_tokens' => 20]];
    }

    /** @param array<string, mixed> $free  'gemini' / 'groq' => response */
    private function fake(array $free, mixed $fire = null): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => $free['gemini'] ?? Http::response(self::ok('from gemini')),
            'api.groq.com/*' => $free['groq'] ?? Http::response(self::ok('from groq')),
            '*/v1/models' => Http::response(['models' => [
                ['species_name' => 'gpt-4o-mini', 'price' => ['input_per_1k' => 0.000225, 'output_per_1k' => 0.0009]],
            ]]),
            '*/v1/chat' => $fire ?? Http::response(['content' => 'from fire', 'usage' => ['input' => 900, 'output' => 3], 'meta' => ['price' => ['usd' => 0.0003]]]),
        ]);
    }

    private function ask(): array
    {
        return (new ChatRouter)->chat('sys', [['role' => 'user', 'content' => 'hi']], 256, tripId: 1);
    }

    public function test_gemini_answers_first_for_free(): void
    {
        $this->fake([]);

        $r = $this->ask();

        $this->assertSame('from gemini', $r['content']);
        $this->assertSame(0.0, $r['usd']);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $req) => $req->url() === 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions'
            && $req['model'] === 'gemini-3.5-flash' && $req['messages'][0] === ['role' => 'system', 'content' => 'sys']
            && $req['reasoning_effort'] === 'minimal');
        $row = DB::table('fire_calls')->first();
        $this->assertSame(['gemini/gemini-3.5-flash', 'done', 1], [$row->model, $row->status, (int) $row->trip_id]);
        $this->assertEqualsWithDelta(0.0, (new FireBudget)->committed(), 1e-9);
    }

    public function test_rate_limited_gemini_falls_to_groq_and_is_skipped_next_time(): void
    {
        $this->fake(['gemini' => Http::response(['error' => ['message' => 'Quota exceeded: requests per minute']], 429, ['Retry-After' => '40'])]);

        $this->assertSame('from groq', $this->ask()['content']);
        $this->assertTrue(ChatRouter::isDown('gemini'));

        Http::fake(); // reset recorded requests
        $this->fake(['gemini' => Http::response(self::ok('gemini is back'))]);
        $this->assertSame('from groq', $this->ask()['content']);
        Http::assertNotSent(fn (Request $req) => str_contains($req->url(), 'googleapis'));
    }

    public function test_fire_is_used_only_when_both_free_providers_fail(): void
    {
        $this->fake([
            'gemini' => Http::response(['error' => 'boom'], 503),
            'groq' => Http::response(['error' => ['message' => 'Rate limit reached: tokens per day (TPD)']], 429),
        ]);

        $r = $this->ask();

        $this->assertSame('from fire', $r['content']);
        $this->assertEqualsWithDelta(0.0003, (new FireBudget)->committed(), 1e-9);
        $this->assertTrue(ChatRouter::isDown('gemini') && ChatRouter::isDown('groq'));
    }

    public function test_empty_free_reply_moves_on_without_marking_down(): void
    {
        $this->fake(['gemini' => Http::response(['choices' => [['message' => ['content' => ''], 'finish_reason' => 'length']]])]);

        $this->assertSame('from groq', $this->ask()['content']);
        $this->assertFalse(ChatRouter::isDown('gemini'));
    }

    public function test_provider_without_a_key_is_skipped(): void
    {
        putenv('GEMINI_API_KEY');
        putenv('GROQ_API_KEY');
        $this->fake([]);

        $this->assertSame('from fire', $this->ask()['content']);
        Http::assertNotSent(fn (Request $req) => str_contains($req->url(), 'googleapis') || str_contains($req->url(), 'groq'));
    }

    public function test_free_providers_keep_the_form_open_when_fire_budget_is_used_up(): void
    {
        DB::table('fire_calls')->insert(['model' => 'gpt-4o-mini', 'status' => 'done', 'reserved_usd' => 1.95,
            'price_usd' => 1.95, 'created_at' => now(), 'updated_at' => now()]);

        $this->assertTrue(ChatRouter::canStartPlan());
        $this->get('/')->assertOk()->assertSee('plan my trip →</button>', false);
    }

    public function test_everything_failing_with_fire_budget_used_up_is_a_budget_error(): void
    {
        DB::table('fire_calls')->insert(['model' => 'gpt-4o-mini', 'status' => 'done', 'reserved_usd' => 2.00,
            'price_usd' => 2.00, 'created_at' => now(), 'updated_at' => now()]);
        $this->fake(['gemini' => Http::response([], 500), 'groq' => Http::response([], 500)]);

        $this->expectException(BudgetExceeded::class);
        $this->ask();
    }

    public function test_form_closes_only_when_free_ones_are_out_and_fire_budget_too(): void
    {
        DB::table('fire_calls')->insert(['model' => 'gpt-4o-mini', 'status' => 'done', 'reserved_usd' => 1.95,
            'price_usd' => 1.95, 'created_at' => now(), 'updated_at' => now()]);
        $this->fake([
            'gemini' => Http::response(['error' => 'quota per day'], 429),
            'groq' => Http::response(['error' => 'quota per day'], 429),
        ]);
        try {
            $this->ask();
        } catch (\Throwable) {
        }

        $this->assertFalse(ChatRouter::canStartPlan());
        $this->get('/')->assertOk()->assertSee('The planner is at capacity right now')->assertDontSee('budget')->assertDontSee('plan my trip →</button>', false);
    }

    public function test_short_per_minute_limit_waits_once_instead_of_paying(): void
    {
        $this->fake(['gemini' => Http::sequence()
            ->push(['error' => ['message' => 'Resource exhausted: requests per minute']], 429, ['Retry-After' => '7'])
            ->push(self::ok('gemini after waiting'))]);

        $this->assertSame('gemini after waiting', $this->ask()['content']);
        Sleep::assertSleptTimes(1);
        Http::assertNotSent(fn (Request $req) => str_contains($req->url(), 'groq') || str_ends_with($req->url(), '/v1/chat'));
        $this->assertFalse(ChatRouter::isDown('gemini'));
    }

    public function test_daily_limit_does_not_wait(): void
    {
        $this->fake(['gemini' => Http::response(['error' => ['message' => 'Quota exceeded: requests per day']], 429, ['Retry-After' => '5'])]);

        $this->assertSame('from groq', $this->ask()['content']);
        Sleep::assertNeverSlept();
    }

    public function test_overloaded_model_is_retried_after_short_waits(): void
    {
        $this->fake(['gemini' => Http::sequence()
            ->push(['error' => ['message' => 'high demand']], 503)
            ->push(['error' => ['message' => 'high demand']], 503)
            ->push(self::ok('gemini on third try'))]);

        $this->assertSame('gemini on third try', $this->ask()['content']);
        Sleep::assertSequence([Sleep::for(5)->seconds(), Sleep::for(15)->seconds()]);
    }

    public function test_backup_gemini_lite_uses_the_same_key_and_answers_when_flash_is_overloaded(): void
    {
        config([
            'planner.providers' => ['gemini', 'gemini-lite', 'groq', 'fire'],
            'planner.free.gemini.model' => 'gemini-3.5-flash',
            'planner.free.gemini-lite.model' => 'gemini-3.5-flash-lite',
        ]);
        Http::fake([
            'generativelanguage.googleapis.com/*' => fn (Request $req) => $req['model'] === 'gemini-3.5-flash-lite'
                ? Http::response(self::ok('from gemini lite'))
                : Http::response(['error' => ['message' => 'high demand']], 503),
            '*' => Http::response(['error' => 'should not be called'], 500),
        ]);

        $this->assertSame('from gemini lite', $this->ask()['content']);
        $this->assertEqualsWithDelta(0.0, (new FireBudget)->committed(), 1e-9);
    }

    public function test_too_large_for_groq_moves_on_without_marking_it_down(): void
    {
        config(['planner.providers' => ['groq', 'fire']]);
        $this->fake(['groq' => Http::response(['error' => ['message' => 'Request too large ... tokens per minute (TPM): Limit 8000, Requested 18270']], 413)]);

        $this->assertSame('from fire', $this->ask()['content']);
        $this->assertFalse(ChatRouter::isDown('groq'));
    }
}
