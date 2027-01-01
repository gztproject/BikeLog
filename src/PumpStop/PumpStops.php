<?php

namespace App\PumpStop;

use App\Entity\Bike\Bike;
use App\Entity\PumpStop\PumpPhoto;
use App\Entity\PumpStop\PumpStop;
use App\Entity\PumpStop\PumpStopCommand;
use App\Entity\PumpStop\PumpTurn;
use App\Entity\Refueling\CreateRefuelingCommand;
use App\Entity\Refueling\Refueling;
use App\Entity\Refueling\UpdateRefuelingCommand;
use App\Entity\User\User;
use App\Refueling\RefuelingChain;
use App\Repository\PumpStop\PumpStopRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Takes stops at a pump and makes refuellings of them.
 *
 * All vehicles of a stop are recorded together or not at all: a wrong reading
 * of the pump is wrong for the one before it and the one after it.
 */
final class PumpStops
{
    /** A field of CreateRefuelingCommand => the field of the form. */
    private const FIELDS = [
        'bike' => 'vehicle',
        'datetime' => 'day',
        'odometer' => 'odometer',
        'fuelQuantity' => 'reading',
        'price' => 'paid',
        'currency' => 'currency',
        'euros' => 'euros',
    ];

    /** What the vehicles of a stop have in common. */
    private const SHARED = ['day', 'paid', 'currency', 'euros'];

    /** What cannot be told while a reading of the pump is missing or wrong. */
    private const DIVIDED = ['reading', 'paid', 'euros'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PumpStopRepository $stops,
        private readonly RefuelingChain $chain,
        private readonly ValidatorInterface $validator,
        private readonly TranslatorInterface $translator,
        private readonly PumpPhotoStore $photos,
    ) {
    }

    /**
     * @param bool $keep whether one that does not fit is kept to be corrected later. The form, which still shows what was
     *                   typed in, gets it back instead
     * @param bool $isLate whether it was entered later than at the pump, so that it can be the earlier of two on its day
     *
     * @throws \DomainException when somebody else entered it
     */
    public function accept(PumpStopCommand $command, User $user, bool $keep, bool $isLate = false): Outcome
    {
        $known = $this->stops->find($command->id);
        if ($known !== null && ! $known->isOf($user)) {
            throw new \DomainException('This stop was entered by somebody else.');
        }
        if ($known !== null && ! $known->isWaiting()) {
            // It arrived before, only the answer did not.
            return new Outcome(Outcome::RECORDED, $known);
        }

        $sent = new PumpStop($command, $user);
        $isLate = $isLate || $keep || $known !== null;
        $problems = $this->problems($sent, $isLate);
        if ($problems !== [] && ! $keep) {
            return new Outcome(Outcome::REJECTED, $sent, $problems);
        }

        $left = [];
        $this->entityManager->wrapInTransaction(function () use (&$known, &$left, $sent, $command, $user, $problems, $isLate): void {
            if ($known === null) {
                $known = $sent;
                $this->entityManager->persist($known);
            } else {
                $known->correct($command, $user);
            }
            // Before the refuellings: one that is sent twice at the same moment stops here.
            $this->entityManager->flush();
            if ($problems === []) {
                $left = $known->keepsPhotos() ? [] : $known->leavePhotos();
                $this->record($known, $user, $isLate);
            }
        });
        // The files go last: a photo that is still recorded always has one.
        $this->photos->discard($left);

        return new Outcome($problems === [] ? Outcome::RECORDED : Outcome::WAITING, $known, $problems);
    }

    /**
     * The stop a refuelling was recorded from, for as long as its fuel and its
     * price are what the pump showed there. Once one of its refuellings was
     * deleted or got other figures, each of them stands for itself.
     */
    public function behind(Refueling $refueling): ?PumpStop
    {
        $stop = $this->stops->ofRefuelling($refueling);
        if ($stop === null || $stop->isWaiting()) {
            return null;
        }
        $shares = $this->shares($stop);
        foreach ($stop->getTurns() as $position => $turn) {
            if ($turn->isOwn() && ! self::isAsRecorded($turn->getRefueling(), $stop, $shares[$position])) {
                return null;
            }
        }

        return $stop;
    }

    /**
     * Corrects a stop after it became refuellings, and all of them with it. A
     * vehicle can be added or left out.
     *
     * @throws \DomainException when it is not as it was recorded any more
     */
    public function correct(PumpStopCommand $command, User $user): Outcome
    {
        $stop = $this->stops->find($command->id);
        $first = $stop === null ? null : ($stop->getOwnTurns()[0] ?? null)?->getRefueling();
        if ($first === null || ! $stop->isOf($user) || $this->behind($first) === null) {
            throw new \DomainException('This stop cannot be corrected as a whole.');
        }

        $recorded = [];
        foreach ($stop->getOwnTurns() as $turn) {
            $recorded[(string) $turn->getBike()->getId()] = $turn->getRefueling();
        }
        $sent = new PumpStop($command, $user);
        $problems = $this->problems($sent, true, $recorded);
        if ($problems !== []) {
            return new Outcome(Outcome::REJECTED, $sent, $problems);
        }

        $photos = [];
        $this->entityManager->wrapInTransaction(function () use ($stop, &$photos, $command, $user, $recorded): void {
            $comment = $stop->getComment();
            $stop->correct($command, $user);
            $photos = $stop->keepsPhotos() ? [] : $stop->leavePhotos();
            // No two vehicles may have the same refuelling, not even for a moment.
            $this->entityManager->flush();

            foreach ($this->refuellings($stop, true, true, $recorded) as $position => $refuelling) {
                $bike = (string) $refuelling->bike->getId();
                if (isset($recorded[$bike])) {
                    if ($refuelling->comment === $comment) {
                        $refuelling->comment = $recorded[$bike]->getComment();
                    }
                    $this->chain->correct($recorded[$bike], $refuelling, $user);
                    $stop->getTurns()[$position]->became($recorded[$bike]);
                    unset($recorded[$bike]);
                } else {
                    $stop->getTurns()[$position]->became($this->chain->add($refuelling->bike, $refuelling, $user));
                }
            }
            foreach ($recorded as $left) {
                $this->chain->remove($left, $user);
            }
            $this->entityManager->flush();
        });
        $this->photos->discard($photos);

        return new Outcome(Outcome::RECORDED, $stop);
    }

    /**
     * Enters what a stop that was paid in another currency came to in euros,
     * for everybody together, the way it is on the statement of a card.
     */
    public function enterEuros(PumpStop $stop, float $euros, User $user): void
    {
        $stop->enterEuros($euros, $user);
        $shares = $this->shares($stop);
        foreach ($stop->getTurns() as $position => $turn) {
            if ($turn->isOwn()) {
                $turn->getRefueling()->enterEuros($shares[$position]['euros'], $user);
            }
        }
        $this->entityManager->flush();
    }

    /**
     * Whether the refuelling right before this one waits. It cannot be
     * measured until then. Once the other one is corrected, it is put in its
     * place and this one follows on from it (RefuelingChain). Those after this
     * one are measured from this one, whatever waits before it.
     */
    private function isOneWaitingBefore(PumpStop $stop, PumpTurn $turn): bool
    {
        $previous = null;
        foreach ($turn->getBike()->getRefuelingsInOrder() as $refueling) {
            $days = $refueling->getDate()->format('Y-m-d') <=> $stop->getHappenedOn()->format('Y-m-d');
            if ($days < 0 || ($days === 0 && $refueling->getOdometer() < $turn->getOdometer())) {
                $previous = $refueling;
            }
        }

        foreach ($this->stops->waitingOf($turn->getBike()->getOwner()) as $other) {
            if ($other === $stop) {
                continue;
            }
            foreach ($other->getOwnTurns() as $waiting) {
                if ($waiting->getBike() === $turn->getBike() && self::isBefore($other, $waiting, $stop, $turn) && ! $this->isFollowedBy($other, $waiting, $previous)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether a stop that waits comes before a refuelling that is recorded.
     * Without its odometer only the time tells two of the same day apart.
     */
    private function isFollowedBy(PumpStop $waiting, PumpTurn $turn, ?Refueling $recorded): bool
    {
        if ($recorded === null) {
            return false;
        }
        $days = $waiting->getHappenedOn()->format('Y-m-d') <=> $recorded->getDate()->format('Y-m-d');
        if ($days !== 0) {
            return $days < 0;
        }
        if ($turn->getOdometer() !== null) {
            return $turn->getOdometer() < $recorded->getOdometer();
        }
        $stop = $this->stops->ofRefuelling($recorded);

        return $stop !== null && $stop->hasTime() && $waiting->hasTime() && $waiting->getHappenedOn() < $stop->getHappenedOn();
    }

    private static function isBefore(PumpStop $one, PumpTurn $turnOfOne, PumpStop $other, PumpTurn $turnOfOther): bool
    {
        $days = $one->getHappenedOn()->format('Y-m-d') <=> $other->getHappenedOn()->format('Y-m-d');
        if ($days !== 0) {
            return $days < 0;
        }
        // To the minute, so they can be the same.
        $times = $one->hasTime() && $other->hasTime() ? $one->getHappenedOn() <=> $other->getHappenedOn() : 0;
        if ($times !== 0) {
            return $times < 0;
        }

        return $turnOfOne->getOdometer() === null || $turnOfOne->getOdometer() < $turnOfOther->getOdometer();
    }

    /**
     * Gives up on a stop that waits.
     */
    public function discard(PumpStop $stop): void
    {
        if (! $stop->isWaiting()) {
            throw new \LogicException('It became refuellings already.');
        }
        $photos = $stop->getPhotos()->getValues();
        $this->entityManager->remove($stop);
        $this->entityManager->flush();
        $this->photos->discard($photos);
    }

    /**
     * The photos that were kept with a refuelling, and with those that were
     * entered together with it.
     *
     * @return list<PumpPhoto>
     */
    public function photosOf(Refueling $refueling): array
    {
        return $this->stops->ofRefuelling($refueling)?->getPhotos()->getValues() ?? [];
    }

    /**
     * Deletes a refuelling, and the photos that were kept with it unless
     * another one from the same stop still has them.
     */
    public function delete(Refueling $refueling, User $user): void
    {
        $stop = $this->stops->ofRefuelling($refueling);
        $others = $stop === null ? [] : array_filter($stop->getOwnTurns(), static fn (PumpTurn $turn): bool => $turn->getRefueling() !== null && $turn->getRefueling() !== $refueling);
        $photos = $stop === null || $others !== [] ? [] : $stop->leavePhotos();

        $this->chain->remove($refueling, $user);
        $this->photos->discard($photos);
    }

    /**
     * The day of the earliest stop of a vehicle that waits and is not followed
     * by a refuelling yet. What comes after it cannot be measured.
     *
     * @param PumpStop|null $except the one that is being corrected
     */
    public function waitsSince(Bike $bike, ?PumpStop $except = null): ?\DateTimeInterface
    {
        foreach ($this->stops->waitingOf($bike->getOwner()) as $stop) {
            foreach ($stop === $except ? [] : $stop->getOwnTurns() as $turn) {
                if ($turn->getBike() === $bike && ! $this->isFollowedBy($stop, $turn, $bike->getLastRefueling())) {
                    return $stop->getHappenedOn();
                }
            }
        }

        return null;
    }

    /**
     * What is missing or does not fit, in the language of the page.
     *
     * @param array<string, Refueling> $recorded by the id of the vehicle, when they are corrected
     *
     * @return list<Problem>
     */
    public function problems(PumpStop $stop, bool $isLate, array $recorded = []): array
    {
        $problems = [];
        $say = function (?int $turn, string $field, string $text, array $parameters = []) use (&$problems): void {
            // One thing at a time for each field.
            $problems[$turn.'.'.$field] ??= new Problem($turn, $field, $this->translator->trans($text, $parameters, 'validators'));
        };

        $before = 0.0;
        $areReadingsRight = true;
        $vehicles = [];
        foreach ($stop->getTurns() as $position => $turn) {
            $reading = $turn->getReading();
            if ($reading === null) {
                $say($position, 'reading', 'refueling.fuel_quantity_required');
            } elseif (PumpShares::hundredths($reading) <= PumpShares::hundredths($before)) {
                $say($position, 'reading', $before > 0 ? 'refueling.reading_not_above' : 'refueling.fuel_quantity_positive', ['%before%' => number_format($before, 2)]);
            }
            $areReadingsRight = $areReadingsRight && ! isset($problems[$position.'.reading']);
            $before = max($before, $reading ?? 0.0);

            if ($turn->isOwn() && $turn->getBike() === null) {
                $say($position, 'vehicle', 'refueling.vehicle_gone');
            } elseif ($turn->isOwn() && in_array($turn->getBike(), $vehicles, true)) {
                $say($position, 'vehicle', 'refueling.vehicle_twice');
            }
            $vehicles[] = $turn->getBike();
        }
        if ($stop->getOwnTurns() === []) {
            $say(0, 'vehicle', 'refueling.bike_required');
        }
        if ($stop->getPaid() === null) {
            $say(null, 'paid', 'refueling.price_required');
        }

        foreach ($this->refuellings($stop, $areReadingsRight, $isLate, $recorded) as $position => $command) {
            foreach ($this->validator->validate($command) as $violation) {
                $field = self::FIELDS[$violation->getPropertyPath()] ?? 'odometer';
                if ($areReadingsRight || ! in_array($field, self::DIVIDED, true)) {
                    $problems[(in_array($field, self::SHARED, true) ? '' : $position).'.'.$field] ??= new Problem(in_array($field, self::SHARED, true) ? null : $position, $field, (string) $violation->getMessage());
                }
            }
            if ($areReadingsRight && $this->isRecordedAlready($command)) {
                $say($position, 'odometer', 'refueling.recorded_already');
            }
        }

        return array_values($problems);
    }

    private function record(PumpStop $stop, User $user, bool $isLate): void
    {
        foreach ($this->refuellings($stop, true, $isLate) as $position => $command) {
            $turn = $stop->getTurns()[$position];
            if ($this->isOneWaitingBefore($stop, $turn)) {
                $command->isNotBreakingContinuum = false;
            }
            $turn->became($this->chain->add($command->bike, $command, $user));
        }
        $stop->becameRefuellings();
        $this->entityManager->flush();
    }

    /**
     * What would be recorded for each vehicle of the rider, by its place in the line.
     *
     * @param array<string, Refueling> $recorded what there is already, by the id of the vehicle
     *
     * @return array<int, CreateRefuelingCommand>
     */
    private function refuellings(PumpStop $stop, bool $areReadingsRight, bool $isLate, array $recorded = []): array
    {
        $shares = $areReadingsRight ? $this->shares($stop) : [];

        $refuellings = [];
        foreach ($stop->getTurns() as $position => $turn) {
            if (! $turn->isOwn() || $turn->getBike() === null) {
                continue;
            }
            $there = $recorded[(string) $turn->getBike()->getId()] ?? null;
            $command = $refuellings[$position] = $there === null ? new CreateRefuelingCommand() : new UpdateRefuelingCommand();
            if ($there !== null) {
                $command->refueling = $there;
            }
            $command->bike = $turn->getBike();
            $command->datetime = new \DateTime($stop->getHappenedOn()->format('Y-m-d'));
            $command->odometer = $turn->getOdometer();
            $command->fuelQuantity = $shares[$position]['litres'] ?? null;
            $command->price = $shares[$position]['paid'] ?? null;
            $command->currency = $stop->getCurrency();
            $command->euros = $shares[$position]['euros'] ?? null;
            $command->isTankFull = $turn->isTankFull();
            $command->isNotBreakingContinuum = $turn->followsOn();
            $command->comment = $stop->getComment();
            $command->latitude = $stop->getLatitude();
            $command->longitude = $stop->getLongitude();
            $command->isLate = $isLate;
        }

        return $refuellings;
    }

    /**
     * @return list<array{litres: float, paid: ?float, euros: ?float}> by the place in the line
     */
    private function shares(PumpStop $stop): array
    {
        return PumpShares::of(array_map(static fn (PumpTurn $turn): float => (float) $turn->getReading(), $stop->getTurns()->getValues()), $stop->getPaid(), $stop->getEuros());
    }

    /**
     * @param array{litres: float, paid: ?float, euros: ?float} $share
     */
    private static function isAsRecorded(?Refueling $refueling, PumpStop $stop, array $share): bool
    {
        $same = static fn (?float $one, ?float $other): bool => $one === null || $other === null ? $one === $other : abs($one - $other) < 0.005;

        return $refueling !== null
            && $refueling->getDate()->format('Y-m-d') === $stop->getHappenedOn()->format('Y-m-d')
            && $refueling->getPaidCurrency() === $stop->getCurrency()
            && $same($refueling->getFuelQuantity(), $share['litres'])
            && $same($refueling->getPaidAmount(), $share['paid'])
            && ($refueling->isPaidInEuros() || $same($refueling->getPrice(), $share['euros']));
    }

    /**
     * Entered twice, for example on the phone without a signal and then at home on the computer.
     */
    private function isRecordedAlready(CreateRefuelingCommand $command): bool
    {
        $itself = $command instanceof UpdateRefuelingCommand ? $command->refueling : null;
        foreach ($command->bike->getRefuelings() as $refueling) {
            if ($refueling !== $itself
                && $refueling->getOdometer() === $command->odometer
                && $refueling->getDate()->format('Y-m-d') === $command->datetime->format('Y-m-d')
                && abs($refueling->getFuelQuantity() - (float) $command->fuelQuantity) < 0.005) {
                return true;
            }
        }

        return false;
    }
}
