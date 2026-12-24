<?php

namespace App\Console\Commands;

use App\Jobs\BuildTripPlan;
use App\Models\Trip;
use Illuminate\Console\Command;

class PlanTrip extends Command
{
    protected $signature = 'trip:plan {request : The trip, in plain words} {--date= : Start date YYYY-MM-DD} {--travelers=2}';

    protected $description = 'Build and fact-check one trip plan now (no queue), and print the result';

    public function handle(): int
    {
        $trip = Trip::create([
            'request' => $this->argument('request'),
            'start_date' => $this->option('date'),
            'travelers' => (int) $this->option('travelers'),
        ]);
        $this->info("Trip {$trip->public_id}: planning...");
        BuildTripPlan::dispatchSync($trip);
        $trip->refresh();

        if ($trip->status !== 'done') {
            $this->error("Failed: {$trip->error}");
            foreach ($trip->checks['rejected'] ?? [] as $r) {
                $this->line("  Round {$r['round']}: ".implode(' | ', $r['problems']));
            }

            return self::FAILURE;
        }
        $this->line("\n<options=bold>{$trip->plan['title']}</>\n{$trip->plan['summary']}\n");
        foreach ($trip->plan['days'] as $di => $day) {
            $this->line("<options=bold>Day {$day['day']}: {$day['title']}</>");
            foreach ($day['stops'] as $si => $s) {
                $c = $trip->checks['items']["d$di.s$si"] ?? null;
                $this->line(sprintf('  %-5s %-11s %s  [%s] %s', $s['arrive'] ?? '', $s['kind'], $s['name'], $c['status'] ?? 'no check', $c['reason'] ?? ''));
            }
            foreach (['drive', 'ride', 'transit', 'timing', 'weather'] as $k) {
                if ($c = $trip->checks['items']["d$di.$k"] ?? null) {
                    $this->line("  $k: [{$c['status']}] {$c['reason']}");
                }
            }
        }
        $counts = collect($trip->checks['items'])->countBy('status')->all();
        $this->line("\nChecks: ".json_encode($counts).'   Usage: '.json_encode($trip->usage));
        $calls = \Illuminate\Support\Facades\DB::table('fire_calls')->where('trip_id', $trip->id)
            ->selectRaw('model, status, count(*) as n')->groupBy('model', 'status')->get()
            ->map(fn ($r) => "$r->model $r->status x$r->n")->implode(', ');
        $this->line('AI calls: '.($calls ?: 'none'));
        $budget = new \App\Ai\FireBudget;
        $this->line(sprintf('Fire spend this month: $%.4f of $%.2f', $budget->monthlyLimit() - $budget->remaining(), $budget->monthlyLimit()));
        $this->line('Open: '.url("/trips/{$trip->public_id}"));

        return self::SUCCESS;
    }
}
