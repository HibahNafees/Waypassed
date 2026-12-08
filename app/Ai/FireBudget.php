<?php

namespace App\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Hard monthly ceiling on Fire API spend (default $2.00 per calendar month,
 * i.e. the 1st through the last day, 28-31 days).
 *
 * Every call reserves its WORST-CASE cost (all input + the full max_tokens of
 * output) before it is sent. A call is refused if month-to-date spend, plus
 * every reservation still in flight, plus this reservation would exceed the
 * cap. So the cap can't be crossed, even by the call that's running.
 */
class FireBudget
{
    public function monthlyLimit(): float
    {
        return (float) config('planner.fire.monthly_budget_usd');
    }

    public function monthStart(): CarbonImmutable
    {
        return CarbonImmutable::now(config('planner.fire.budget_timezone'))->startOfMonth();
    }

    public function nextReset(): CarbonImmutable
    {
        return $this->monthStart()->addMonthNoOverflow();
    }

    /** Charged this month (done = actual price; unknown = reserved) plus calls in flight. */
    public function committed(): float
    {
        $rows = DB::table('fire_calls')
            ->where('created_at', '>=', $this->monthStart()->utc())
            ->whereIn('status', ['pending', 'done', 'unknown'])
            ->get(['status', 'reserved_usd', 'price_usd']);

        return (float) $rows->sum(fn ($r) => $r->status === 'done' ? (float) $r->price_usd : (float) $r->reserved_usd);
    }

    public function remaining(): float
    {
        return max(0.0, $this->monthlyLimit() - $this->committed());
    }

    /** Spent so far on one trip (charged + in flight). */
    public function tripCommitted(int $tripId): float
    {
        return (float) DB::table('fire_calls')->where('trip_id', $tripId)
            ->whereIn('status', ['pending', 'done', 'unknown'])
            ->get(['status', 'reserved_usd', 'price_usd'])
            ->sum(fn ($r) => $r->status === 'done' ? (float) $r->price_usd : (float) $r->reserved_usd);
    }

    /** Can a plan start now? Leaves room for at least one full-size plan. */
    public function canStartPlan(): bool
    {
        return $this->remaining() >= (float) config('planner.fire.max_usd_per_plan');
    }

    /**
     * Reserve a call's worst-case cost. Returns the ledger row id.
     *
     * @throws BudgetExceeded
     */
    public function reserve(string $model, float $worstCaseUsd, ?int $tripId): int
    {
        return Cache::lock('fire-budget', 10)->block(10, function () use ($model, $worstCaseUsd, $tripId) {
            $committed = $this->committed();
            if ($committed + $worstCaseUsd > $this->monthlyLimit()) {
                throw new BudgetExceeded(sprintf(
                    'Monthly AI budget reached ($%.2f of $%.2f used). New plans resume on %s.',
                    $committed, $this->monthlyLimit(), $this->nextReset()->toFormattedDateString()
                ));
            }
            if ($tripId !== null && $this->tripCommitted($tripId) + $worstCaseUsd > (float) config('planner.fire.max_usd_per_plan')) {
                throw new BudgetExceeded(sprintf('This plan reached its spending limit of $%.2f.', config('planner.fire.max_usd_per_plan')));
            }

            return DB::table('fire_calls')->insertGetId([
                'trip_id' => $tripId,
                'model' => $model,
                'status' => 'pending',
                'reserved_usd' => round($worstCaseUsd, 6),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }

    public function settle(int $id, string $status, ?float $priceUsd = null, array $extra = []): void
    {
        DB::table('fire_calls')->where('id', $id)->update([
            'status' => $status,
            'price_usd' => $priceUsd,
            'updated_at' => now(),
        ] + $extra);
    }
}
