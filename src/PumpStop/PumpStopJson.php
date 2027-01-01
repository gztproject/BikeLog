<?php

namespace App\PumpStop;

use App\Entity\Bike\Bike;
use App\Entity\PumpStop\PumpStop;
use App\Entity\PumpStop\PumpStopCommand;
use App\Entity\PumpStop\PumpTurn;
use App\Entity\PumpStop\PumpTurnCommand;
use App\Entity\User\User;
use App\Refueling\Currencies;
use Ramsey\Uuid\Uuid;

/**
 * A stop at a pump the way the form sends it and is filled in with it
 * (assets/js/refueling/stop.js).
 *
 * A figure that is missing or cannot be used is left empty: the stop is taken
 * all the same, and the rider is asked for it. Only what the form never sends
 * is refused.
 */
final class PumpStopJson
{
    /** More than stand around one pump. */
    public const MAX_TURNS = 8;

    private const MAX_ODOMETER = 9999999;
    private const MAX_READING = 99999.99;
    private const MAX_PAID = 9999999999.99;
    private const MAX_EUROS = 99999999.99;
    private const MAX_COMMENT = 2048;

    /**
     * @param array<string, mixed> $sent
     *
     * @throws \UnexpectedValueException when it is not a stop
     */
    public static function read(array $sent, User $user): PumpStopCommand
    {
        $command = new PumpStopCommand();
        $command->id = is_string($sent['id'] ?? null) && Uuid::isValid($sent['id']) ? strtolower($sent['id']) : throw new \UnexpectedValueException('A stop needs an id.');
        $command->happenedOn = self::moment($sent['day'] ?? null, $sent['time'] ?? null);
        $command->latitude = self::number($sent['latitude'] ?? null, -90, 90, 6);
        $command->longitude = self::number($sent['longitude'] ?? null, -180, 180, 6);
        if ($command->latitude === null || $command->longitude === null) {
            $command->latitude = $command->longitude = null;
        }
        $command->currency = in_array($sent['currency'] ?? null, Currencies::OFFERED, true) ? $sent['currency'] : Currencies::EURO;
        $command->paid = self::number($sent['paid'] ?? null, 0, $command->currency === Currencies::EURO ? self::MAX_EUROS : self::MAX_PAID);
        $command->euros = self::number($sent['euros'] ?? null, 0, self::MAX_EUROS);
        $command->comment = self::text($sent['comment'] ?? null, self::MAX_COMMENT);
        $command->keepsPhotos = ($sent['keepsPhotos'] ?? false) === true;

        $turns = $sent['turns'] ?? null;
        if (! is_array($turns) || $turns === [] || count($turns) > self::MAX_TURNS) {
            throw new \UnexpectedValueException('A stop needs at least one vehicle, and not a queue of them.');
        }
        foreach ($turns as $turn) {
            $command->turns[] = self::turn(is_array($turn) ? $turn : throw new \UnexpectedValueException('A vehicle is missing.'), $user);
        }

        return $command;
    }

    /**
     * What has been corrected on a refuelling since is taken from there.
     *
     * @return array<string, mixed>
     */
    public static function write(PumpStop $stop): array
    {
        return [
            'id' => (string) $stop->getId(),
            'day' => $stop->getHappenedOn()->format('Y-m-d'),
            'time' => $stop->getTime(),
            'latitude' => $stop->getLatitude(),
            'longitude' => $stop->getLongitude(),
            'paid' => $stop->getPaid(),
            'currency' => $stop->getCurrency(),
            'euros' => $stop->getEuros(),
            'comment' => $stop->getComment(),
            'keepsPhotos' => $stop->keepsPhotos(),
            'turns' => array_map(static fn (PumpTurn $turn): array => [
                'vehicle' => $turn->isOwn() ? (string) $turn->getBike()?->getId() : null,
                'name' => $turn->getName(),
                'odometer' => $turn->getRefueling()?->getOdometer() ?? $turn->getOdometer(),
                'reading' => $turn->getReading(),
                'full' => $turn->getRefueling()?->isTankFull() ?? $turn->isTankFull(),
                'follows' => $turn->followsOn(),
            ], $stop->getTurns()->getValues()),
        ];
    }

    private static function turn(array $sent, User $user): PumpTurnCommand
    {
        $turn = new PumpTurnCommand();
        $turn->isOwn = is_string($sent['vehicle'] ?? null);
        $turn->bike = $turn->isOwn ? self::vehicle($sent['vehicle'], $user) : null;
        $turn->name = self::text($sent['name'] ?? null, 100);
        $odometer = self::number($sent['odometer'] ?? null, 0, self::MAX_ODOMETER);
        $turn->odometer = $odometer === null ? null : (int) $odometer;
        $turn->reading = self::number($sent['reading'] ?? null, 0, self::MAX_READING);
        $turn->isTankFull = ($sent['full'] ?? true) === true;
        $turn->followsOn = ($sent['follows'] ?? true) === true;

        return $turn;
    }

    /**
     * One of the rider's own. Anybody else's is as good as deleted.
     */
    private static function vehicle(string $id, User $user): ?Bike
    {
        foreach ($user->getBikes() as $bike) {
            if ((string) $bike->getId() === strtolower($id)) {
                return $bike;
            }
        }

        return null;
    }

    private static function moment(mixed $day, mixed $time): \DateTime
    {
        $moment = is_string($day) ? \DateTime::createFromFormat('!Y-m-d', $day) : false;
        if ($moment === false || $moment->format('Y-m-d') !== $day) {
            throw new \UnexpectedValueException('A stop needs a day.');
        }
        if (is_string($time) && preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $time, $parts)) {
            $moment->setTime((int) $parts[1], (int) $parts[2]);
        }

        return $moment;
    }

    private static function number(mixed $value, float $least, float $most, int $decimals = 2): ?float
    {
        if (! is_int($value) && ! is_float($value)) {
            return null;
        }
        $value = round((float) $value, $decimals);

        return $value >= $least && $value <= $most ? $value : null;
    }

    private static function text(mixed $value, int $most): string
    {
        return is_string($value) ? mb_substr(trim(mb_scrub($value)), 0, $most) : '';
    }
}
