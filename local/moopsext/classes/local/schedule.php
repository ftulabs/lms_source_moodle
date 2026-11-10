<?php
namespace local_moopsext\local;

/**
 * Pure session-calendar maths for template clones (no Moodle dependencies, so it is
 * unit-testable with plain PHP).
 *
 * A schedule is a start date, a set of weekly slots (ISO weekday 1=Mon..7=Sun + "HH:MM")
 * and a session count. Sessions are generated in chronological order from the start date,
 * skipping any dates listed in $skipdates (holidays).
 */
class schedule {

    /** Hard cap so a typo can't make the generator walk for years. */
    const MAX_SESSIONS = 60;
    const MAX_DAYS = 730;

    /**
     * @param string $startdate YYYY-MM-DD
     * @param array $slots list of ['weekday' => int 1..7, 'time' => 'HH:MM']
     * @param int $count number of sessions to generate
     * @param string[] $skipdates YYYY-MM-DD dates with no class
     * @param \DateTimeZone $tz timezone the times are expressed in
     * @return int[] unix timestamps of each session start, ascending
     */
    public static function sessions(string $startdate, array $slots, int $count, array $skipdates,
            \DateTimeZone $tz): array {
        if ($count < 1 || $count > self::MAX_SESSIONS) {
            throw new \InvalidArgumentException("sessions must be 1.." . self::MAX_SESSIONS . ", got {$count}");
        }
        $normalised = self::normalise_slots($slots);
        $skip = array_flip(array_map([self::class, 'parse_date_string'], $skipdates));

        $day = self::parse_date($startdate, $tz);
        $out = [];
        for ($i = 0; $i < self::MAX_DAYS && count($out) < $count; $i++) {
            $ymd = $day->format('Y-m-d');
            if (!isset($skip[$ymd])) {
                $weekday = (int)$day->format('N');
                foreach ($normalised as $slot) {
                    if ($slot['weekday'] === $weekday && count($out) < $count) {
                        $out[] = (new \DateTimeImmutable("{$ymd} {$slot['time']}", $tz))->getTimestamp();
                    }
                }
            }
            $day = $day->modify('+1 day');
        }
        if (count($out) < $count) {
            throw new \InvalidArgumentException("could not fit {$count} sessions within " . self::MAX_DAYS . " days");
        }
        return $out;
    }

    /**
     * Midnight (local) that is $daysbefore days before $ts.
     */
    public static function midnight_before(int $ts, int $daysbefore, \DateTimeZone $tz): int {
        $d = (new \DateTimeImmutable('@' . $ts))->setTimezone($tz)->setTime(0, 0);
        return $d->modify("-{$daysbefore} days")->getTimestamp();
    }

    /**
     * Midnight (local) of the day of $ts.
     */
    public static function midnight_of(int $ts, \DateTimeZone $tz): int {
        return self::midnight_before($ts, 0, $tz);
    }

    /**
     * Validate + sort slots by (weekday, time). Rejects duplicates and bad formats.
     */
    public static function normalise_slots(array $slots): array {
        if (!$slots) {
            throw new \InvalidArgumentException('at least one weekly slot is required');
        }
        $seen = [];
        $out = [];
        foreach ($slots as $slot) {
            $weekday = (int)($slot['weekday'] ?? 0);
            $time = trim((string)($slot['time'] ?? ''));
            if ($weekday < 1 || $weekday > 7) {
                throw new \InvalidArgumentException("weekday must be 1 (Mon) .. 7 (Sun), got {$weekday}");
            }
            if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $time, $m)) {
                throw new \InvalidArgumentException("time must be HH:MM, got '{$time}'");
            }
            $time = sprintf('%02d:%02d', (int)$m[1], (int)$m[2]);
            $key = "{$weekday} {$time}";
            if (isset($seen[$key])) {
                throw new \InvalidArgumentException("duplicate slot {$key}");
            }
            $seen[$key] = true;
            $out[] = ['weekday' => $weekday, 'time' => $time];
        }
        usort($out, fn($a, $b) => [$a['weekday'], $a['time']] <=> [$b['weekday'], $b['time']]);
        return $out;
    }

    public static function parse_date(string $ymd, \DateTimeZone $tz): \DateTimeImmutable {
        $ymd = self::parse_date_string($ymd);
        return new \DateTimeImmutable("{$ymd} 00:00", $tz);
    }

    private static function parse_date_string(string $ymd): string {
        $ymd = trim($ymd);
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $ymd);
        if (!$d || $d->format('Y-m-d') !== $ymd) {
            throw new \InvalidArgumentException("date must be YYYY-MM-DD, got '{$ymd}'");
        }
        return $ymd;
    }
}
