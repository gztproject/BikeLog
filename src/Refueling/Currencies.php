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
     * The euro, the rest of Europe, a few from further away, and two that the
     * euro replaced, for entries from before.
     */
    public const OFFERED = [
        self::EURO,
        'ALL', 'BAM', 'CHF', 'CZK', 'DKK', 'GBP', 'GEL', 'HUF', 'ISK', 'MDL', 'MKD', 'NOK', 'PLN', 'RON', 'RSD', 'SEK', 'TRY', 'UAH',
        'AUD', 'CAD', 'MAD', 'NZD', 'TND', 'USD',
        'BGN', 'HRK',
    ];

    /**
     * Those that were used before come first, and the others follow by the alphabet.
     *
     * @param list<string> $used from the latest to the oldest (EuroRates::usedCurrencies())
     *
     * @return array<string, string> "CHF, Swiss Franc" => "CHF", for a field to choose from
     */
    public static function choices(string $locale, array $used = []): array
    {
        $others = array_diff(self::OFFERED, $used);
        sort($others);

        $choices = [];
        foreach ([...array_intersect($used, self::OFFERED), ...$others] as $code) {
            $choices[$code.', '.Names::getName($code, $locale)] = $code;
        }

        return $choices;
    }
}
