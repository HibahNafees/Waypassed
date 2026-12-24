<?php

namespace App\Planner;

use App\Models\Trip;

/** Offline map downloads: GPX (Gaia GPS, Organic Maps, bike computers) and KML (Google My Maps, Google Earth). */
class MapExport
{
    public static function gpx(Trip $trip): string
    {
        $x = new \XMLWriter;
        $x->openMemory();
        $x->setIndent(true);
        $x->startDocument('1.0', 'UTF-8');
        $x->startElement('gpx');
        $x->writeAttribute('version', '1.1');
        $x->writeAttribute('creator', 'Waypassed');
        $x->writeAttribute('xmlns', 'http://www.topografix.com/GPX/1/1');
        $x->startElement('metadata');
        $x->writeElement('name', $trip->plan['title'] ?? 'Trip');
        $x->writeElement('time', ($trip->checked_at ?? now())->toIso8601ZuluString());
        $x->endElement();

        foreach (self::stops($trip) as [$day, $stop]) {
            $x->startElement('wpt');
            $x->writeAttribute('lat', (string) $stop['lat']);
            $x->writeAttribute('lon', (string) $stop['lon']);
            $x->writeElement('name', $stop['name']);
            $x->writeElement('desc', "Day $day · ".$stop['kind'].(isset($stop['details']) ? ' · '.$stop['details'] : ''));
            $x->writeElement('type', $stop['kind']);
            $x->endElement();
        }
        foreach ($trip->plan['days'] ?? [] as $di => $day) {
            $line = $trip->routes[$di] ?? null;
            if (! $line) {
                continue;
            }
            $x->startElement('trk');
            $x->writeElement('name', 'Day '.($day['day'] ?? $di + 1).': '.($day['title'] ?? ''));
            $x->startElement('trkseg');
            foreach ($line as $pt) {
                $x->startElement('trkpt');
                $x->writeAttribute('lat', (string) $pt[1]);
                $x->writeAttribute('lon', (string) $pt[0]);
                if (isset($pt[2])) {
                    $x->writeElement('ele', (string) $pt[2]); // T-244: bike routes carry elevation, for bike computers
                }
                $x->endElement();
            }
            $x->endElement();
            $x->endElement();
        }
        $x->endElement();

        return $x->outputMemory();
    }

    public static function kml(Trip $trip): string
    {
        $x = new \XMLWriter;
        $x->openMemory();
        $x->setIndent(true);
        $x->startDocument('1.0', 'UTF-8');
        $x->startElement('kml');
        $x->writeAttribute('xmlns', 'http://www.opengis.net/kml/2.2');
        $x->startElement('Document');
        $x->writeElement('name', $trip->plan['title'] ?? 'Trip');
        foreach ($trip->plan['days'] ?? [] as $di => $day) {
            $x->startElement('Folder');
            $x->writeElement('name', 'Day '.($day['day'] ?? $di + 1).': '.($day['title'] ?? ''));
            foreach ($day['stops'] ?? [] as $stop) {
                $x->startElement('Placemark');
                $x->writeElement('name', $stop['name']);
                $x->writeElement('description', $stop['kind'].(isset($stop['details']) ? ' · '.$stop['details'] : ''));
                $x->startElement('Point');
                $x->writeElement('coordinates', $stop['lon'].','.$stop['lat']);
                $x->endElement();
                $x->endElement();
            }
            if ($line = $trip->routes[$di] ?? null) {
                $x->startElement('Placemark');
                $x->writeElement('name', 'Route, day '.($day['day'] ?? $di + 1));
                $x->startElement('LineString');
                $x->writeElement('coordinates', implode(' ', array_map(fn ($p) => $p[0].','.$p[1].(isset($p[2]) ? ','.$p[2] : ''), $line)));
                $x->endElement();
                $x->endElement();
            }
            $x->endElement();
        }
        $x->endElement();
        $x->endElement();

        return $x->outputMemory();
    }

    /** @return iterable<array{int, array}> */
    private static function stops(Trip $trip): iterable
    {
        foreach ($trip->plan['days'] ?? [] as $di => $day) {
            foreach ($day['stops'] ?? [] as $stop) {
                yield [$day['day'] ?? $di + 1, $stop];
            }
        }
    }
}
