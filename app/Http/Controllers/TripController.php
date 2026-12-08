<?php

namespace App\Http\Controllers;

use App\Ai\FireBudget;
use App\Jobs\BuildTripPlan;
use App\Models\Trip;
use App\Planner\MapExport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class TripController extends Controller
{
    public function create()
    {
        return view('trips.create', [
            'recent' => Trip::where('status', 'done')->latest()->limit(5)->get(),
            'budget' => new FireBudget,
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'request' => ['required', 'string', 'min:15', 'max:2000'],
            'start_date' => ['nullable', 'date', 'after_or_equal:today'],
            'travelers' => ['required', 'integer', 'min:1', 'max:20'],
        ]);

        // Hard monthly AI spending cap: refuse up front rather than fail halfway.
        $budget = new FireBudget;
        if (! $budget->canStartPlan()) {
            return back()->withInput()->withErrors(['request' => 'This month\'s AI budget is used up. New plans open again on '.$budget->nextReset()->toFormattedDateString().'.']);
        }

        // Each plan costs real API money: a few per hour per visitor.
        $key = 'plan:'.$request->ip();
        $dayKey = 'plan-day:'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 3) || RateLimiter::tooManyAttempts($dayKey, 5)) {
            return back()->withInput()->withErrors(['request' => 'You have started the most plans allowed for now (3 an hour, 5 a day). Try again later.']);
        }
        RateLimiter::hit($key, 3600);
        RateLimiter::hit($dayKey, 86400);

        $trip = Trip::create($data);
        BuildTripPlan::dispatch($trip);

        return redirect()->route('trips.show', $trip);
    }

    public function show(Trip $trip)
    {
        return view('trips.show', ['trip' => $trip]);
    }

    public function download(Trip $trip, string $format)
    {
        abort_unless($trip->status === 'done', 404);
        $slug = str($trip->plan['title'] ?? 'trip')->slug()->limit(60, '');

        return match ($format) {
            'gpx' => response(MapExport::gpx($trip), 200, ['Content-Type' => 'application/gpx+xml', 'Content-Disposition' => "attachment; filename=\"$slug.gpx\""]),
            'kml' => response(MapExport::kml($trip), 200, ['Content-Type' => 'application/vnd.google-earth.kml+xml', 'Content-Disposition' => "attachment; filename=\"$slug.kml\""]),
            default => abort(404),
        };
    }
}
