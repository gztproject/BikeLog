<?php

namespace App\Refueling;

use App\Entity\Refueling\Refueling;
use App\Entity\User\User;

/**
 * What a currency was worth the last time its rider paid with it and entered
 * the euros: a suggestion for the next one. No exchange rate is asked for
 * anywhere else, and a bank would count its own anyway. Also which currencies
 * the rider used, and which one is likely to be next.
 */
final class EuroRates
{
    /**
     * @return array<string, array{rate: float, day: string}> by currency; the rate is in euros for one, the day 2026-12-31
     */
    public function of(User $user): array
    {
        $rates = [];
        foreach ($user->getBikes() as $bike) {
            foreach ($bike->getRefuelings() as $refueling) {
                if ($refueling->isPaidInEuros() || $refueling->getPrice() === null || $refueling->getPaidAmount() <= 0 || $refueling->getPrice() <= 0) {
                    continue;
                }
                $currency = $refueling->getPaidCurrency();
                $day = $refueling->getDate()->format('Y-m-d');
                if (! isset($rates[$currency]) || $day >= $rates[$currency]['day']) {
                    $rates[$currency] = ['rate' => $refueling->getPrice() / $refueling->getPaidAmount(), 'day' => $day];
                }
            }
        }

        return $rates;
    }

    /**
     * The currency the rider is likely to pay with now: the one of the
     * refuelling that was entered last, unless that is more than a week ago.
     * A trip is over by then, and at home it would be the wrong one.
     */
    public function likelyCurrency(User $user): string
    {
        $last = null;
        foreach ($user->getBikes() as $bike) {
            foreach ($bike->getRefuelings() as $refueling) {
                if ($last === null || self::isEnteredAfter($refueling, $last)) {
                    $last = $refueling;
                }
            }
        }

        return $last !== null && $last->getCreatedOn() >= new \DateTime('-7 days') ? $last->getPaidCurrency() : Currencies::EURO;
    }

    /**
     * What the rider paid with so far, the currency of the latest refuelling first. Several that were sent from the phone
     * at once were entered in the same second, and then the odometer tells which is the latest.
     *
     * @return list<string>
     */
    public function usedCurrencies(User $user): array
    {
        $last = [];
        foreach ($user->getBikes() as $bike) {
            foreach ($bike->getRefuelings() as $refueling) {
                $currency = $refueling->getPaidCurrency();
                $when = [$refueling->getDate(), $refueling->getCreatedOn(), $refueling->getOdometer()];
                if (! isset($last[$currency]) || $when > $last[$currency]) {
                    $last[$currency] = $when;
                }
            }
        }
        arsort($last);

        return array_keys($last);
    }

    private static function isEnteredAfter(Refueling $one, Refueling $other): bool
    {
        return [$one->getCreatedOn(), $one->getDate(), $one->getOdometer()] > [$other->getCreatedOn(), $other->getDate(), $other->getOdometer()];
    }
}
