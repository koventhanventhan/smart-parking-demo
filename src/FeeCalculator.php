<?php
declare(strict_types=1);

/**
 * Parking fee rules.
 * - First $graceMinutes are free.
 * - After grace, every started hour is charged at $hourlyRate.
 * - Total is capped at $dailyCap per 24 hours (simplified for the demo).
 */
final class FeeCalculator
{
    public static function fee(int $durationMinutes, float $hourlyRate, int $graceMinutes = 15, float $dailyCap = 50.0): float
    {
        if ($durationMinutes <= $graceMinutes) {
            return 0.0;
        }
        $billable = $durationMinutes - $graceMinutes;
        $hours = (int) ceil($billable / 60);
        return min($hours * $hourlyRate, $dailyCap);
    }
}
