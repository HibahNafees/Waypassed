<?php

namespace App\Http\Controllers;

use App\Ai\FireBudget;
use App\Models\Trip;
use Illuminate\Support\Facades\DB;

/** Owner-only overview (T-240): paid AI spend this month and recent plans. Never linked from public pages. */
class AdminController extends Controller
{
    public function index()
    {
        $budget = new FireBudget;

        return view('admin.index', [
            'limit' => $budget->monthlyLimit(),
            'used' => $budget->monthlyLimit() - $budget->remaining(),
            'reset' => $budget->nextReset(),
            'canPlan' => $budget->canStartPlan(),
            'calls' => DB::table('fire_calls')->where('created_at', '>=', $budget->monthStart()->utc())->count(),
            'trips' => Trip::latest()->take(25)->get(['public_id', 'request', 'status', 'plan', 'usage', 'error', 'created_at']),
            'counts' => Trip::where('created_at', '>=', $budget->monthStart()->utc())->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status'),
        ]);
    }
}
