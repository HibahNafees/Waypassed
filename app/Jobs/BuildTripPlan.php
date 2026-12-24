<?php

namespace App\Jobs;

use App\Models\Trip;
use App\Planner\FactChecker;
use App\Planner\PlanBuilder;
use App\Planner\PlanRejected;
use App\Planner\Sources;
use App\Planner\ToolBox;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Build -> fact-check -> (fix -> re-check) -> save. Runs on the queue; the page polls its progress. */
class BuildTripPlan implements ShouldQueue
{
    use Queueable;

    public int $timeout = 1800;

    public int $tries = 1;

    public function __construct(public Trip $trip) {}

    public function handle(): void
    {
        $trip = $this->trip;
        $sources = new Sources;
        $tools = new ToolBox($sources);
        $builder = null;

        try {
            $builder = new PlanBuilder($tools, tripId: $trip->id);
            $trip->setProgress('building', 'Reading your request');
            $plan = $builder->build($trip->request, $trip->start_date?->toDateString(), $trip->travelers,
                fn (string $step) => $trip->setProgress('building', $step));

            $checker = new FactChecker($sources);
            $trip->setProgress('checking', 'Fact-checking every item against live sources');
            $result = $checker->check($plan, $trip->request);

            for ($round = 0; $round < config('planner.max_fix_rounds') && ($failures = FactChecker::failures($result)) !== []; $round++) {
                $trip->setProgress('fixing', count($failures).' item(s) failed the check: replacing them');
                $plan = $builder->fix($failures, fn (string $step) => $trip->setProgress('fixing', $step));
                $trip->setProgress('checking', 'Re-checking the corrected plan');
                $result = $checker->check($plan, $trip->request);
            }

            $trip->forceFill([
                'plan' => $plan,
                'evidence' => $tools->evidence,
                'checks' => ['items' => $result['items'], 'weather' => $result['weather'], 'fuel' => $result['fuel'] ?? []],
                'routes' => $result['routes'],
                'checked_at' => now(),
                'usage' => $builder->usage(),
                'status' => 'done',
                'progress' => null,
            ])->save();
        } catch (Throwable $e) {
            // Keep why the plan was rejected (T-196), so a failure can be diagnosed later.
            $problems = $e instanceof PlanRejected ? $e->problems : null;
            Log::error('Trip plan failed', ['trip' => $trip->id, 'error' => $e->getMessage(), 'rejected' => $problems]);
            $trip->forceFill([
                'status' => 'failed',
                'error' => $e->getMessage(),
                'evidence' => $tools->evidence ?: null,
                'usage' => $builder?->usage(),
                'checks' => $problems !== null ? ['rejected' => $problems] : null,
            ])->save();
        }
    }
}
