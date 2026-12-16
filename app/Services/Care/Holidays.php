<?php

namespace App\Services\Care;

use Carbon\CarbonImmutable;

/** Dni wolne od pracy w Polsce – do przesuwania terminów zadań na dzień roboczy. */
class Holidays
{
    private const FIXED = ['01-01', '01-06', '05-01', '05-03', '08-15', '11-01', '11-11', '12-24', '12-25', '12-26'];

    public static function isHoliday(CarbonImmutable $d): bool
    {
        if (in_array($d->format('m-d'), self::FIXED, true)) {
            return true;
        }
        $easter = self::easter($d->year);

        // Poniedziałek Wielkanocny i Boże Ciało (Wielkanoc i Zielone Świątki wypadają w niedzielę)
        return $d->isSameDay($easter->addDay()) || $d->isSameDay($easter->addDays(60));
    }

    /** Niedziela Wielkanocna (algorytm gregoriański – bez rozszerzenia calendar). */
    private static function easter(int $y): CarbonImmutable
    {
        $a = $y % 19;
        $b = intdiv($y, 100);
        $c = $y % 100;
        $h = (19 * $a + $b - intdiv($b, 4) - intdiv($b - intdiv($b + 8, 25) + 1, 3) + 15) % 30;
        $l = (32 + 2 * ($b % 4) + 2 * intdiv($c, 4) - $h - $c % 4) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);

        return CarbonImmutable::create($y, intdiv($h + $l - 7 * $m + 114, 31), ($h + $l - 7 * $m + 114) % 31 + 1)->startOfDay();
    }

    public static function isWorkday(CarbonImmutable $d): bool
    {
        return $d->isWeekday() && ! self::isHoliday($d);
    }

    public static function nextWorkday(CarbonImmutable $d): CarbonImmutable
    {
        while (! self::isWorkday($d)) {
            $d = $d->addDay();
        }

        return $d;
    }

    /**
     * Zadanie tygodniowe w dzień wolny: najbliższy dzień roboczy w tym samym tygodniu;
     * jeśli takiego nie ma (np. wolny piątek) – zadanie w tym tygodniu nie wypada.
     */
    public static function shiftWithinWeek(CarbonImmutable $d): ?CarbonImmutable
    {
        $next = self::nextWorkday($d);

        return $next->isSameWeek($d) ? $next : null;
    }

    public static function lastWorkdayOfMonth(CarbonImmutable $month): CarbonImmutable
    {
        $d = $month->endOfMonth()->startOfDay();
        while (! self::isWorkday($d)) {
            $d = $d->subDay();
        }

        return $d;
    }
}
