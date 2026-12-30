<?php

namespace App\Services\ChinaCaja;

use Carbon\CarbonImmutable;

/** Horas hábiles en Perú: lunes a viernes, las 24 horas, sin feriados. */
final class BusinessHours
{
    public const TIMEZONE = 'America/Lima';

    /** Vencimiento en hora de Lima. Un feriado o fin de semana no consume plazo. */
    public static function deadline(CarbonImmutable $from, int $hours): CarbonImmutable
    {
        $cursor = $from->setTimezone(self::TIMEZONE);
        $pending = $hours * 3600;
        while (true) {
            $tomorrow = $cursor->startOfDay()->addDay();
            if (!self::isBusinessDay($cursor)) {
                $cursor = $tomorrow;
                continue;
            }
            $available = $tomorrow->getTimestamp() - $cursor->getTimestamp();
            if ($pending <= $available) {
                return $cursor->addSeconds($pending);
            }
            $pending -= $available;
            $cursor = $tomorrow;
        }
    }

    public static function isBusinessDay(CarbonImmutable $day): bool
    {
        if ($day->isWeekend()) {
            return false;
        }
        $easter = self::easter($day->year);
        $holyDays = [$easter->subDays(3)->toDateString(), $easter->subDays(2)->toDateString()];

        return !in_array($day->format('m-d'), (array) config('etapas_contenedor.feriados', []), true)
            && !in_array($day->toDateString(), array_merge($holyDays, (array) config('etapas_contenedor.feriados_extra', [])), true);
    }

    /** Domingo de Pascua (algoritmo gregoriano de Meeus). */
    private static function easter(int $year): CarbonImmutable
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $h = (19 * $a + $b - intdiv($b, 4) - intdiv($b - intdiv($b + 8, 25) + 1, 3) + 15) % 30;
        $l = (32 + 2 * ($b % 4) + 2 * intdiv($c, 4) - $h - $c % 4) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = ($h + $l - 7 * $m + 114) % 31 + 1;

        return CarbonImmutable::create($year, $month, $day, 0, 0, 0, self::TIMEZONE);
    }
}
