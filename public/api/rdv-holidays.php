<?php
declare(strict_types=1);

/**
 * Jours fériés de la France métropolitaine, calculés pour n’importe quelle année.
 * Dimanche de Pâques : algorithme de Meeus/Jones/Butcher (calendrier grégorien),
 * sans extension PHP « calendar ».
 */

/**
 * Dimanche de Pâques (grégorien) au format Y-m-d.
 */
function rdv_easter_sunday(int $year): string
{
    $a = $year % 19;
    $b = intdiv($year, 100);
    $c = $year % 100;
    $d = intdiv($b, 4);
    $e = $b % 4;
    $f = intdiv($b + 8, 25);
    $g = intdiv($b - $f + 1, 3);
    $h = (19 * $a + $b - $d - $g + 15) % 30;
    $i = intdiv($c, 4);
    $k = $c % 4;
    $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
    $m = intdiv($a + 11 * $h + 22 * $l, 451);
    $month = intdiv($h + $l - 7 * $m + 114, 31);
    $day = (($h + $l - 7 * $m + 114) % 31) + 1;

    return sprintf('%04d-%02d-%02d', $year, $month, $day);
}

/**
 * @return list<string> Dates Y-m-d (jour de l’an, lundi de Pâques, 1er mai,
 * 8 mai, Ascension, lundi de Pentecôte, 14 juillet, 15 août, Toussaint,
 * 11 novembre, Noël), triées et uniques.
 */
function rdv_french_metropolitan_holidays(int $year): array
{
    static $cache = [];
    if (isset($cache[$year])) {
        return $cache[$year];
    }

    $easter = new DateTimeImmutable(rdv_easter_sunday($year));
    $dates = [
        sprintf('%04d-01-01', $year),
        $easter->modify('+1 day')->format('Y-m-d'),
        sprintf('%04d-05-01', $year),
        sprintf('%04d-05-08', $year),
        $easter->modify('+39 days')->format('Y-m-d'),
        $easter->modify('+50 days')->format('Y-m-d'),
        sprintf('%04d-07-14', $year),
        sprintf('%04d-08-15', $year),
        sprintf('%04d-11-01', $year),
        sprintf('%04d-11-11', $year),
        sprintf('%04d-12-25', $year),
    ];
    sort($dates, SORT_STRING);
    $cache[$year] = array_values(array_unique($dates));

    return $cache[$year];
}

function rdv_is_french_public_holiday(string $ymd): bool
{
    if (!preg_match('/^(\d{4})-\d{2}-\d{2}$/', $ymd, $m)) {
        return false;
    }

    return in_array($ymd, rdv_french_metropolitan_holidays((int) $m[1]), true);
}
