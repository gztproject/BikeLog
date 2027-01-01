<?php

namespace App\Refueling;

use App\Entity\PumpStop\PumpStop;
use App\Entity\Refueling\Refueling;
use App\Entity\User\User;
use App\PumpStop\Problem;
use App\PumpStop\PumpStops;
use App\Repository\PumpStop\PumpStopRepository;

/**
 * What the app still needs from a rider: stops at a pump that do not fit what
 * is recorded, and refuellings that were paid in another currency and have no
 * euros yet.
 */
final class WaitingList
{
    public function __construct(private readonly EuroRates $rates, private readonly PumpStopRepository $stops, private readonly PumpStops $pumpStops)
    {
    }

    /**
     * @return array{stops: int, withoutFigures: int, withoutEuros: int}
     */
    public function count(User $user): array
    {
        $waiting = $this->stops->waitingOf($user);
        $withoutFigures = count(array_filter($waiting, static fn (PumpStop $stop): bool => $stop->isWithoutFigures()));

        return ['stops' => count($waiting) - $withoutFigures, 'withoutFigures' => $withoutFigures, 'withoutEuros' => count($this->withoutEurosOf($user))];
    }

    /**
     * Stops that did not become refuellings, and why. One that only has its
     * photos so far has no fault. The oldest first: a later one is measured
     * from it.
     *
     * @return list<array{stop: PumpStop, problems: list<Problem>}>
     */
    public function stopsOf(User $user): array
    {
        return array_map(fn (PumpStop $stop): array => ['stop' => $stop, 'problems' => $stop->isWithoutFigures() ? [] : $this->pumpStops->problems($stop, true)], $this->stops->waitingOf($user));
    }

    /**
     * The oldest first, the way they stand on a statement of a card. What was
     * paid for several vehicles at once stands there once.
     *
     * @return list<array{refuelings: list<Refueling>, amount: float, currency: string, suggestion: ?float, suggestedFrom: ?string}>
     */
    public function withoutEurosOf(User $user): array
    {
        $rates = $this->rates->of($user);
        $waiting = [];
        foreach ($this->withoutEuros($user) as $refueling) {
            $stop = $this->pumpStops->behind($refueling);
            $key = (string) ($stop ?? $refueling)->getId();
            if (isset($waiting[$key])) {
                $waiting[$key]['refuelings'][] = $refueling;
                continue;
            }
            $amount = $stop?->getPaid() ?? $refueling->getPaidAmount();
            $rate = $rates[$refueling->getPaidCurrency()] ?? null;
            $waiting[$key] = [
                'refuelings' => [$refueling],
                'amount' => $amount,
                'currency' => $refueling->getPaidCurrency(),
                'suggestion' => $rate === null ? null : round($amount * $rate['rate'], 2),
                'suggestedFrom' => $rate['day'] ?? null,
            ];
        }

        return array_values($waiting);
    }

    /**
     * @return list<Refueling>
     */
    private function withoutEuros(User $user): array
    {
        $waiting = [];
        foreach ($user->getBikes() as $bike) {
            foreach ($bike->getRefuelings() as $refueling) {
                if ($refueling->getPrice() === null) {
                    $waiting[] = $refueling;
                }
            }
        }
        usort($waiting, static fn (Refueling $a, Refueling $b): int => [$a->getDate()->format('Y-m-d'), $a->getCreatedOn()] <=> [$b->getDate()->format('Y-m-d'), $b->getCreatedOn()]);

        return $waiting;
    }
}
