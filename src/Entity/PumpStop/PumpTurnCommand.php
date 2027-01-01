<?php

namespace App\Entity\PumpStop;

use App\Entity\Bike\Bike;

/**
 * A vehicle that was filled, as it was typed in.
 */
final class PumpTurnCommand
{
    public bool $isOwn = false;
    public ?Bike $bike = null;
    public string $name = '';
    public ?int $odometer = null;
    public ?float $reading = null;
    public bool $isTankFull = true;
    public bool $followsOn = true;
}
