<?php

namespace App\Tests\Unit;

use App\Bike\VehicleColour;
use PHPUnit\Framework\TestCase;

/**
 * An email cannot read the style sheet of the app, so the colours of the
 * vehicles are written down twice. They have to be the same ones.
 */
class MailColourTest extends TestCase
{
    public function testAVehicleHasTheSameColourInAnEmailAsOnThePages(): void
    {
        $tokens = (string) file_get_contents(dirname(__DIR__, 2).'/assets/scss/_tokens.scss');
        // Emails are light; the light theme comes first in the file.
        $light = substr($tokens, 0, (int) strpos($tokens, "[data-theme='dark']"));

        $pages = [];
        foreach (array_keys(VehicleColour::NAMES) as $number) {
            foreach (['', '-text'] as $use) {
                self::assertSame(1, preg_match('/--theme-vehicle-'.$number.$use.': (#[0-9a-f]{6});/', $light, $match), 'Colour '.$number.$use);
                $pages[$number][] = $match[1];
            }
        }

        self::assertSame($pages, VehicleColour::HEX);
    }
}
