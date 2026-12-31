<?php

namespace App\Tests\Notification;

use App\Entity\Bike\Bike;
use App\Entity\Bike\CreateBikeCommand;
use App\Entity\Model\Model;
use App\Entity\Notification\SentNotification;
use App\Entity\Refueling\CreateRefuelingCommand;
use App\Entity\Reminder\Reminder;
use App\Entity\Reminder\ReminderDoneCommand;
use App\Entity\User\User;
use App\Tests\Support\CatalogueWebTestCase;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * What the notification tests share: vehicles with a history, users with
 * settings, the daily command, and a look at the emails it handed over.
 */
abstract class NotificationTestCase extends CatalogueWebTestCase
{
    /**
     * A vehicle bought long enough ago that last year's entries come after the purchase.
     */
    protected function vehicle(string $owner, string $nickname, ?Model $model = null, int $odometer = 10000): Bike
    {
        $command = new CreateBikeCommand();
        $command->model = $model;
        $command->nickname = $nickname;
        $command->purchasePrice = 1000;
        $command->purchaseOdometer = $odometer;
        $command->purchaseDate = new \DateTime('today -3 years');
        $command->year = 2020;
        $command->vin = '';
        $command->fuelTanksize = 14;
        $command->pictureFilename = '';

        return $this->save($this->user($owner)->createBike($command));
    }

    protected function refuel(Bike $bike, string $date, int $odometer, float $litres, float $price, bool $full = true): void
    {
        $command = new CreateRefuelingCommand();
        $command->datetime = new \DateTime($date.' 12:00');
        $command->odometer = $odometer;
        $command->fuelQuantity = $litres;
        $command->price = $price;
        $command->isTankFull = $full;
        $command->isNotBreakingContinuum = true;
        $command->comment = '';

        $this->save($bike->createRefueling($command, $bike->getOwner()));
    }

    protected function done(Reminder $reminder, string $date, float $cost, ?string $next = null): void
    {
        $command = new ReminderDoneCommand();
        $command->date = new \DateTimeImmutable($date);
        $command->cost = $cost;
        $command->nextDueDate = null === $next ? null : new \DateTimeImmutable($next);

        $this->save($reminder->markDone($command, $reminder->getBike()->getOwner()));
        $this->entityManager()->flush();
    }

    protected function settings(string $username, bool $reminders, bool $monthly = false, bool $yearly = false, ?string $locale = 'en'): User
    {
        $user = $this->user($username);
        $user->changeEmailSettings($reminders, $monthly, $yearly, $locale, $user);
        $this->entityManager()->flush();

        return $user;
    }

    /**
     * Runs the daily command.
     *
     * @param array<string, mixed> $options
     */
    protected function send(array $options = []): CommandTester
    {
        $tester = new CommandTester((new Application(static::$kernel))->find('app:notifications:send'));
        $tester->execute($options);

        return $tester;
    }

    /**
     * The emails handed to the mailer since the last look.
     *
     * @return TemplatedEmail[]
     */
    protected function mails(): array
    {
        $logger = static::getContainer()->get('mailer.message_logger_listener');
        $messages = $logger->getEvents()->getMessages();
        $logger->reset();

        foreach ($messages as $message) {
            self::assertInstanceOf(TemplatedEmail::class, $message);
        }

        return $messages;
    }

    /**
     * @return string[] what is recorded as sent to a user, as "kind reference"
     */
    protected function recorded(string $username): array
    {
        $rows = $this->entityManager()->getRepository(SentNotification::class)->findBy(['user' => $this->user($username)]);
        $out = array_map(static fn (SentNotification $n): string => $n->getKind().' '.$n->getReference(), $rows);
        sort($out);

        return $out;
    }

    protected static function day(string $relative): string
    {
        return (new \DateTimeImmutable($relative))->format('Y-m-d');
    }
}
