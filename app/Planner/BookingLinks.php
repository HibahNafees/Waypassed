<?php

namespace App\Planner;

/**
 * Search links to book the parts of a plan we don't sell: lodging, flights, rental cars.
 * Plain links by default; affiliate links (Travelpayouts) once ids are configured.
 * Links only search: prices are never stated by us, so nothing here is presented as checked.
 */
class BookingLinks
{
    public static function affiliateActive(): bool
    {
        return filled(config('booking.travelpayouts.marker'));
    }

    /** @return list<array{label: string, url: string, provider: string}> */
    public static function forPlan(array $plan, ?string $startDate): array
    {
        $links = [];
        $days = $plan['days'] ?? [];
        foreach ($days as $di => $day) {
            $stops = $day['stops'] ?? [];
            $last = end($stops) ?: null;
            if ($last && in_array($last['kind'] ?? '', ['lodging', 'campground'], true) && $di < count($days) - 1) {
                $date = $day['date'] ?? null;
                $out = $date ? date('Y-m-d', strtotime("$date +1 day")) : null;
                if (($last['kind'] ?? '') === 'lodging') {
                    $links[] = ['label' => 'Night '.($di + 1).': '.$last['name'], 'provider' => 'booking',
                        'url' => self::wrap('booking', 'https://www.booking.com/searchresults.html?'.http_build_query(array_filter([
                            'ss' => $last['name'], 'checkin' => $date, 'checkout' => $out,
                            'latitude' => $last['lat'] ?? null, 'longitude' => $last['lon'] ?? null, 'group_adults' => 2,
                        ])))];
                } elseif (! empty($last['url'])) {
                    $links[] = ['label' => 'Night '.($di + 1).': reserve '.$last['name'], 'provider' => 'nps', 'url' => $last['url']];
                }
            }
        }

        $first = $days[0]['stops'][0] ?? null;
        if ($first && isset($first['lat'], $first['lon'])) {
            $pickup = $days[0]['date'] ?? $startDate;
            $links[] = ['label' => 'Rental cars near '.$first['name'], 'provider' => 'cars',
                'url' => self::wrap('cars', 'https://www.google.com/maps/search/car+rental/@'.round($first['lat'], 4).','.round($first['lon'], 4).',12z')];
            $links[] = ['label' => 'Flights to '.$first['name'].($pickup ? ' around '.date('M j', strtotime($pickup)) : ''), 'provider' => 'flights',
                'url' => self::wrap('flights', 'https://www.google.com/travel/flights?q='.rawurlencode('Flights to '.$first['name'].($pickup ? ' on '.$pickup : '')))];
        }

        return $links;
    }

    private static function wrap(string $program, string $url): string
    {
        $marker = config('booking.travelpayouts.marker');
        $ids = config("booking.travelpayouts.programs.$program", []);
        if (! filled($marker) || ! filled($ids['trs'] ?? null) || ! filled($ids['p'] ?? null)) {
            return $url;
        }

        return 'https://tp.media/r?'.http_build_query(['marker' => $marker, 'trs' => $ids['trs'], 'p' => $ids['p'], 'u' => $url]);
    }
}
