<?php

namespace App\PumpStop;

/**
 * Divides what a pump showed at the end among those who filled one after
 * another, from what it showed after each of them.
 *
 * A litre costs everybody the same. Each amount is the difference of two
 * rounded ones, so that together they come to exactly what was paid.
 * shares() in assets/js/refueling/figures.js works out the same.
 */
final class PumpShares
{
    /**
     * @param list<float> $readings in litres, each one higher than the one before
     *
     * @return list<array{litres: float, paid: ?float, euros: ?float}>
     */
    public static function of(array $readings, ?float $paid, ?float $euros): array
    {
        $total = self::hundredths($readings[array_key_last($readings)]);
        $until = static fn (?float $amount, int $reading): ?int => $amount === null ? null : intdiv(2 * self::hundredths($amount) * $reading + $total, 2 * $total);

        $shares = [];
        $before = 0;
        foreach ($readings as $shown) {
            $reading = self::hundredths($shown);
            $shares[] = [
                'litres' => ($reading - $before) / 100,
                'paid' => $paid === null ? null : ($until($paid, $reading) - $until($paid, $before)) / 100,
                'euros' => $euros === null ? null : ($until($euros, $reading) - $until($euros, $before)) / 100,
            ];
            $before = $reading;
        }

        return $shares;
    }

    public static function hundredths(float $value): int
    {
        return (int) round($value * 100);
    }
}
