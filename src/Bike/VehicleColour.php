<?php

namespace App\Bike;

use App\Entity\Bike\Bike;

/**
 * Each vehicle of a garage has its own colour, so that it is recognised before
 * its name is read. The colours are in assets/scss/_tokens.scss.
 *
 * A new vehicle gets one that is not taken yet; its owner can choose another.
 */
final class VehicleColour
{
    /** number => what it is called: label.colour.… */
    public const NAMES = [
        1 => 'blue',
        2 => 'plum',
        3 => 'ochre',
        4 => 'green',
        5 => 'pink',
        6 => 'navy',
    ];

    /** number => [as a ground under white, as text on white]; emails cannot read the style sheet. */
    public const HEX = [
        1 => ['#436cc8', '#345bb3'],
        2 => ['#620054', '#620054'],
        3 => ['#8a6d2c', '#755a1d'],
        4 => ['#144316', '#144316'],
        5 => ['#b73884', '#a42c74'],
        6 => ['#032593', '#032593'],
    ];

    /**
     * The first colour that the fewest of these vehicles have.
     *
     * @param iterable<Bike> $bikes
     */
    public static function next(iterable $bikes): int
    {
        $taken = array_fill_keys(array_keys(self::NAMES), 0);
        foreach ($bikes as $bike) {
            ++$taken[$bike->getColour()];
        }

        return (int) array_search(min($taken), $taken, true);
    }
}
