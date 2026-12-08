<?php

namespace Tests\Feature;

use App\Ai\ChatClient;
use App\Planner\PlanBuilder;
use App\Planner\PlanRejected;
use App\Planner\ToolBox;
use App\Planner\Sources;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** T-196: when no usable plan comes out, the reasons are kept. No network, scripted model. */
class PlanFailureTest extends TestCase
{
    use RefreshDatabase;

    public function test_rejection_reasons_are_kept_when_no_usable_plan_comes_out(): void
    {
        Http::fake(['*' => Http::response([], 404)]);
        $model = new class implements ChatClient
        {
            public function chat(string $system, array $messages, int $maxTokens, ?int $tripId = null): array
            {
                return ['content' => 'not json at all', 'input' => 10, 'output' => 3, 'usd' => 0.0];
            }
        };

        try {
            (new PlanBuilder(new ToolBox(new Sources), $model))->build('Two easy days in Zion from Las Vegas', null, 2);
            $this->fail('Should have been rejected.');
        } catch (PlanRejected $e) {
            $this->assertCount((int) config('planner.max_compose_rounds'), $e->problems);
            $this->assertSame(['reply was not one valid JSON object'], $e->problems[0]['problems']);
        }
    }
}
