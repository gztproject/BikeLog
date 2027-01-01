<?php

namespace App\PumpStop;

use App\Entity\PumpStop\PumpStop;

/**
 * What became of a stop that was sent.
 */
final class Outcome
{
    /** It became refuellings. */
    public const RECORDED = 'recorded';
    /** It is kept, and waits for the rider. */
    public const WAITING = 'waiting';
    /** It was sent back to the form, and is not kept. */
    public const REJECTED = 'rejected';

    /**
     * @param list<Problem> $problems
     */
    public function __construct(
        public readonly string $state,
        public readonly PumpStop $stop,
        public readonly array $problems = [],
    ) {
    }
}
