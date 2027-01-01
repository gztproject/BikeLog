<?php

namespace App\Refueling;

use Symfony\Component\Intl\Currencies as Names;

/**
 * What can be paid with at the pump. Everything is added up in euros; what
 * was paid in another currency gets its euros once the rider knows them.
 */
final class Currencies
{
    public const EURO = 'EUR';

    /**
     * In the order they are offered: the euro, the rest of Europe, a few from
     * further away, and two that the euro replaced, for entries from before.
     */
    public const OFFERED = [
        self::EURO,
        'ALL', 'BAM', 'CHF', 'CZK', 'DKK', 'GBP', 'GEL', 'HUF', 'ISK', 'MDL', 'MKD', 'NOK', 'PLN', 'RON', 'RSD', 'SEK', 'TRY', 'UAH',
        'AUD', 'CAD', 'MAD', 'NZD', 'TND', 'USD',
        'BGN', 'HRK',
    ];

    /**
     * @return array<string, string> "CHF, Swiss Franc" => "CHF", for a field to choose from
     */
    public static function choices(string $locale): array
    {
        $choices = [];
        foreach (self::OFFERED as $code) {
            $choices[$code.', '.Names::getName($code, $locale)] = $code;
        }

        return $choices;
    }
}
