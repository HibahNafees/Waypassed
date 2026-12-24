<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\TripController;
use App\Http\Middleware\AdminOnly;
use Illuminate\Support\Facades\Route;

Route::get('/', [TripController::class, 'create'])->name('trips.create');
Route::post('/trips', [TripController::class, 'store'])->name('trips.store');
Route::get('/trips/{trip}', [TripController::class, 'show'])->name('trips.show');
Route::get('/trips/{trip}/status', [TripController::class, 'status'])->name('trips.status');
Route::view('/about', 'pages.about')->name('about');
// Owner-only (T-240): Basic auth, rate-limited against password guessing.
Route::get('/admin', [AdminController::class, 'index'])->middleware(['throttle:10,1', AdminOnly::class])->name('admin');
Route::view('/privacy', 'pages.privacy')->name('privacy');
Route::get('/trips/{trip}/map.{format}', [TripController::class, 'download'])->whereIn('format', ['gpx', 'kml'])->name('trips.download');
