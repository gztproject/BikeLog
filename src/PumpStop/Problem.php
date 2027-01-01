<?php

namespace App\PumpStop;

/**
 * Something that keeps a stop from becoming refuellings.
 */
final class Problem
{
    /**
     * @param int|null $turn  the vehicle it is about, counted from 0; null when it is about the stop
     * @param string   $field the field of the form it belongs to: vehicle, odometer, reading, paid, currency, euros or day
     */
    public function __construct(
        public readonly ?int $turn,
        public readonly string $field,
        public readonly string $message,
    ) {
    }
}
