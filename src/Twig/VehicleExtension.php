<?php

namespace App\Twig;

use App\Bike\VehicleColour;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * {{ vehicle_colour(bike) }}: which of the colours is the vehicle's, for data-vehicle.
 */
final class VehicleExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [new TwigFunction('vehicle_colour', VehicleColour::of(...))];
    }
}
