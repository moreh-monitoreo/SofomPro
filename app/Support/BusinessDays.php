<?php

namespace App\Support;

use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Días hábiles en México: sin sábados, domingos ni días de descanso obligatorio de la Ley Federal del Trabajo
 * (art. 74): 1 de enero, primer lunes de febrero, tercer lunes de marzo, 1 de mayo, 16 de septiembre,
 * tercer lunes de noviembre, 1 de octubre cada seis años (cambio de Poder Ejecutivo) y 25 de diciembre.
 */
class BusinessDays
{
    public static function add(CarbonInterface $from, int $days): Carbon
    {
        $date = Carbon::instance($from)->startOfDay();
        while ($days > 0) {
            $date->addDay();
            if (self::isBusinessDay($date)) {
                $days--;
            }
        }

        return $date;
    }

    /** Días hábiles desde $from (exclusivo) hasta $to (inclusivo); negativo si $to ya pasó. */
    public static function between(CarbonInterface $from, CarbonInterface $to): int
    {
        $start = Carbon::instance($from)->startOfDay();
        $end = Carbon::instance($to)->startOfDay();
        if ($start->equalTo($end)) {
            return 0;
        }
        $sign = $end->greaterThan($start) ? 1 : -1;
        [$a, $b] = $sign > 0 ? [$start, $end] : [$end, $start];

        $count = 0;
        for ($d = $a->copy()->addDay(); $d->lte($b); $d->addDay()) {
            if (self::isBusinessDay($d)) {
                $count++;
            }
        }

        return $sign * $count;
    }

    public static function isBusinessDay(CarbonInterface $date): bool
    {
        return ! $date->isWeekend() && ! in_array($date->format('Y-m-d'), self::holidays($date->year), true);
    }

    /** @return list<string> */
    public static function holidays(int $year): array
    {
        $nthMonday = fn (int $month, int $n) => Carbon::create($year, $month, 1)->nthOfMonth($n, Carbon::MONDAY)->format('Y-m-d');

        $days = [
            "{$year}-01-01",
            $nthMonday(2, 1),
            $nthMonday(3, 3),
            "{$year}-05-01",
            "{$year}-09-16",
            $nthMonday(11, 3),
            "{$year}-12-25",
        ];
        // Transmisión del Poder Ejecutivo Federal (2024, 2030, 2036…)
        if (($year - 2024) % 6 === 0) {
            $days[] = "{$year}-10-01";
        }

        return $days;
    }
}
