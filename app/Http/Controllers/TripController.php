<?php

namespace App\Http\Controllers;

use App\Ai\ChatRouter;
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
            'canPlan' => ChatRouter::canStartPlan(),
            'closedMessage' => self::closedMessage(),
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
        if (! ChatRouter::canStartPlan()) {
            return back()->withInput()->withErrors(['request' => self::closedMessage()]);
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

    /** T-252: what the planning page asks for every few seconds, instead of reloading itself. */
    public function status(Trip $trip)
    {
        return response()->json(['finished' => $trip->isFinished(), 'progress' => $trip->progress ?? 'Queued'])->header('Cache-Control', 'no-store');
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

    private static function closedMessage(): string
    {
        // T-240: no budget figures or dates on public pages; the owner sees them on /admin.
        return 'The planner is at capacity right now. Please try again in an hour.';
    }
}
