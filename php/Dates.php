<?php

declare(strict_types=1);

namespace Saves;

use DateTimeImmutable;
use DateTimeZone;

/**
 * When a plan is due. Counted on the clock on the wall of its time zone, so 19:00 stays 19:00 when the clocks change.
 *
 * A rule: {type: weekly|biweekly|monthly, zone, time: "19:00", weekday: 0-6 (0 Sunday), nth: 1-4 or -1 for the last, first: "2027-01-07"}
 */
final class Dates
{
    private const array DAYS = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];

    /** @param array<string, mixed> $rule */
    public static function next(array $rule, DateTimeImmutable $after): DateTimeImmutable
    {
        $zone = new DateTimeZone($rule['zone']);
        [$hour, $minute] = array_map(intval(...), explode(':', $rule['time']));
        $at = fn (DateTimeImmutable $day): DateTimeImmutable => $day->setTime($hour, $minute);
        $here = $after->setTimezone($zone);

        if ($rule['type'] === 'monthly') {
            $month = $here->modify('first day of this month')->setTime(0, 0);
            for (;; $month = $month->modify('+1 month')) {
                $day = $at(self::nth($month, (int) $rule['weekday'], (int) $rule['nth']));
                if ($day > $after) {
                    return self::utc($day);
                }
            }
        }
        if ($rule['type'] === 'biweekly') {
            $first = new DateTimeImmutable($rule['first'], $zone);
            // Whole days between two dates, whatever the clocks did in between.
            $days = (int) $first->diff($here->setTime(0, 0))->format('%r%a');
            $round = max(0, intdiv($days, 14) - 1);
            for (;; $round++) {
                $day = $at($first->modify('+'.($round * 14).' days'));
                if ($day > $after) {
                    return self::utc($day);
                }
            }
        }
        $ahead = ((int) $rule['weekday'] - (int) $here->format('w') + 7) % 7;
        $day = $at($here->modify("+$ahead days"));

        return self::utc($day > $after ? $day : $at($here->modify('+'.($ahead + 7).' days')));
    }

    /** @param array<string, mixed> $rule @return list<DateTimeImmutable> */
    public static function several(array $rule, DateTimeImmutable $after, int $count): array
    {
        $all = [];
        while (count($all) < $count) {
            $all[] = $after = self::next($rule, $after);
        }

        return $all;
    }

    private static function nth(DateTimeImmutable $month, int $weekday, int $nth): DateTimeImmutable
    {
        $which = [1 => 'first', 2 => 'second', 3 => 'third', 4 => 'fourth', -1 => 'last'][$nth];

        return $month->modify("$which ".self::DAYS[$weekday].' of this month');
    }

    private static function utc(DateTimeImmutable $date): DateTimeImmutable
    {
        return $date->setTimezone(new DateTimeZone('UTC'));
    }
}
