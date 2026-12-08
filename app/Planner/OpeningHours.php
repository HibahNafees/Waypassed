<?php

namespace App\Planner;

/**
 * Minimal reader for OpenStreetMap opening_hours: "24/7", and rules like
 * "Mo-Fr 08:00-17:00; Sa,Su 10:00-14:00; Tu off". Public-holiday parts are
 * ignored. Anything more complex returns null (= can't tell), never a guess.
 */
class OpeningHours
{
    private const DAYS = ['Mo' => 1, 'Tu' => 2, 'We' => 3, 'Th' => 4, 'Fr' => 5, 'Sa' => 6, 'Su' => 7];

    /** true = open for the whole visit, false = closed for part of it, null = unknown. */
    public static function isOpen(string $spec, string $date, string $arrive, int $minutes): ?bool
    {
        $spec = trim($spec);
        if ($spec === '24/7') {
            return true;
        }
        $dow = (int) (new \DateTimeImmutable($date))->format('N');
        if (! preg_match('/^(\d{1,2}):(\d{2})$/', $arrive, $m)) {
            return null;
        }
        $from = (int) $m[1] * 60 + (int) $m[2];
        $to = $from + max($minutes, 1);

        $intervals = null; // null = no rule for this day yet
        foreach (array_filter(array_map('trim', explode(';', $spec))) as $rule) {
            if (! preg_match('/^([A-Za-z,\- ]+?)\s+(off|closed|(?:\d{1,2}:\d{2}-\d{1,2}:\d{2}\s*,?\s*)+)$/', $rule, $r)) {
                return null;
            }
            $days = self::days($r[1]);
            if ($days === null) {
                return null;
            }
            if (! in_array($dow, $days, true)) {
                continue;
            }
            // In OSM, a later rule for the same day replaces the earlier one.
            $intervals = [];
            if (! in_array(strtolower($r[2]), ['off', 'closed'], true)) {
                preg_match_all('/(\d{1,2}):(\d{2})-(\d{1,2}):(\d{2})/', $r[2], $all, PREG_SET_ORDER);
                foreach ($all as $t) {
                    $open = (int) $t[1] * 60 + (int) $t[2];
                    $close = (int) $t[3] * 60 + (int) $t[4];
                    if ($close <= $open) {
                        $close += 24 * 60; // e.g. 18:00-02:00 or 07:00-00:00
                    }
                    $intervals[] = [$open, $close];
                }
            }
        }
        if ($intervals === null) {
            return false; // the spec lists days, and this day is not among them
        }
        foreach ($intervals as [$open, $close]) {
            if ($from >= $open && $to <= $close) {
                return true;
            }
        }

        return false;
    }

    /** @return list<int>|null */
    private static function days(string $spec): ?array
    {
        $out = [];
        foreach (array_map('trim', explode(',', $spec)) as $part) {
            if ($part === 'PH' || $part === 'SH') {
                continue;
            }
            if (preg_match('/^(Mo|Tu|We|Th|Fr|Sa|Su)-(Mo|Tu|We|Th|Fr|Sa|Su)$/', $part, $m)) {
                $a = self::DAYS[$m[1]];
                $b = self::DAYS[$m[2]];
                for ($d = $a; ; $d = $d % 7 + 1) {
                    $out[] = $d;
                    if ($d === $b) {
                        break;
                    }
                }
            } elseif (isset(self::DAYS[$part])) {
                $out[] = self::DAYS[$part];
            } else {
                return null;
            }
        }

        return $out === [] ? null : array_values(array_unique($out));
    }
}
