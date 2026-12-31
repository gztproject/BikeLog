<?php

namespace App\Bike;

use App\Entity\Bike\Bike;

/**
 * Each vehicle of a garage has its own colour, so that it is recognised before
 * its name is read. The colours are in assets/scss/_tokens.scss.
 *
 * They are given out in the order the vehicles were added; after the last one
 * they start over.
 */
final class VehicleColour
{
    public const COUNT = 6;

    /**
     * @return int from 1 to COUNT
     */
    public static function of(Bike $bike): int
    {
        $bikes = $bike->getOwner()->getBikes()->toArray();
        usort($bikes, static fn (Bike $a, Bike $b): int => [$a->getCreatedOn()->getTimestamp(), (string) $a->getId()] <=> [$b->getCreatedOn()->getTimestamp(), (string) $b->getId()]);

        return ((int) array_search($bike, $bikes, true)) % self::COUNT + 1;
    }
}
