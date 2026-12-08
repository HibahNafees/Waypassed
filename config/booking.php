<?php

/*
 * "Book it" links on a plan. With no affiliate ids these are plain search links (free, no
 * commission). After the owner joins Travelpayouts (free), set the marker and each program's
 * ids from its dashboard: links then go through tp.media and earn a commission, and the
 * plan page shows the affiliate disclosure.
 */
return [
    'travelpayouts' => [
        'marker' => env('TRAVELPAYOUTS_MARKER'),
        // Program ids per provider: ['trs' => ..., 'p' => ...] from Travelpayouts > Tools > Links.
        'programs' => [
            'booking' => ['trs' => env('TP_BOOKING_TRS'), 'p' => env('TP_BOOKING_P')],
            'flights' => ['trs' => env('TP_FLIGHTS_TRS'), 'p' => env('TP_FLIGHTS_P')],
            'cars' => ['trs' => env('TP_CARS_TRS'), 'p' => env('TP_CARS_P')],
        ],
    ],
];
