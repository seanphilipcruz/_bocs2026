<?php

namespace App\Support;

class SalesPeriod
{
    public static function months(int $first, int $last): array
    {
        $months = [];
        foreach (range($first, $last) as $month) {
            $months[] = (string) $month;
            $months[] = sprintf('%02d', $month);
        }

        return array_values(array_unique($months));
    }

    public static function quarterMonths(int $quarter): array
    {
        return self::months(($quarter - 1) * 3 + 1, $quarter * 3);
    }
}
