<?php

namespace App\Tests\Controller\Bike;

use App\Bike\VehicleRemover;
use App\Entity\Bike\Bike;
use App\Entity\Maintenance\Maintenance;
use App\Entity\MaintenanceTask\MaintenanceTask;
use App\Entity\Refueling\Refueling;
use App\Entity\Reminder\Reminder;
use App\Entity\Reminder\ReminderDoneCommand;
use App\Entity\Reminder\ReminderEvent;
use App\Entity\ServicePlan\PlanLine;
use App\Entity\ServicePlan\PlanLineCommand;
use App\Entity\Task\Task;
use App\PumpStop\PumpPhotoStore;
use App\Receipt\ReceiptStore;
use App\Tests\Support\CatalogueWebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * The owner can correct what was entered for a vehicle, and delete the
 * vehicle together with everything recorded for it, and nothing else.
 */
class BikeEditDeleteTest extends CatalogueWebTestCase
{
    protected function setUp(): void
    {
        $this->enforceForeignKeys();
        parent::setUp();
    }

    public function testTheVehiclePageLeadsToEditingAndEditingToDeleting(): void
    {
        $bike = $this->addBike('rider', null, 'Tracer');
        $rider = $this->browserInEnglish('rider');

        $crawler = $rider->request('GET', '/dashboard/bike/'.$bike->getId().'/details');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('a[href="/dashboard/bike/'.$bike->getId().'/edit"]'));

        $crawler = $rider->request('GET', '/dashboard/bike/'.$bike->getId().'/edit');
        self::assertResponseIsSuccessful();
        self::assertSame('Edit vehicle', trim($crawler->filter('h1')->text()));
        self::assertCount(1, $crawler->filter('a[href="/dashboard/bike/'.$bike->getId().'/delete"]'));

        $form = $crawler->filter('form[name="bike"]')->form();
        self::assertSame('Tracer', $form['bike[nickname]']->getValue());
        self::assertSame('motorcycle', $form['bike[kind]']->getValue());
        self::assertSame('', $form['bike[model]']->getValue());
        self::assertSame((new \DateTime('today -2 months'))->format('j. n. Y'), $form['bike[purchaseDate]']->getValue());
        self::assertSame('1000.00', $form['bike[purchasePrice]']->getValue());
        self::assertSame('10000', $form['bike[purchaseOdometer]']->getValue());
        self::assertSame('2024', $form['bike[year]']->getValue());
        self::assertSame('14', $form['bike[fuelTanksize]']->getValue());
    }

    public function testCorrectingAVehicleSavesEveryField(): void
    {
        $model = $this->addModel('MT-09');
        $bike = $this->addBike('rider', null, 'Tracer');
        $rider = $this->browserInEnglish('rider');

        $this->correct($rider, $bike, [
            'bike[nickname]' => 'Family car',
            'bike[kind]' => 'car',
            'bike[model]' => (string) $model->getId(),
            'bike[purchaseDate]' => '1. 3. 2020',
            'bike[purchasePrice]' => '5200.5',
            'bike[purchaseOdometer]' => '9500',
            'bike[year]' => '2012',
            'bike[vin]' => 'VF7GJWJYB93123456',
            'bike[fuelTanksize]' => '60',
            'bike[colour]' => '4',
        ]);

        self::assertResponseRedirects('/dashboard/bike/'.$bike->getId().'/details');
        self::assertSame(['Vehicle updated.'], $this->flashes($rider));

        $bike = $this->reload(Bike::class, $bike);
        self::assertSame('Family car', $bike->getNickname());
        self::assertSame('car', $bike->getKind());
        self::assertSame((string) $model->getId(), (string) $bike->getModel()->getId());
        self::assertSame('2020-03-01', $bike->getPurchaseDate()->format('Y-m-d'));
        self::assertSame(5200.5, (float) $bike->getPurchasePrice());
        self::assertSame(9500, $bike->getPurchaseOdometer());
        self::assertSame(2012, $bike->getYear());
        self::assertSame('VF7GJWJYB93123456', $bike->getVin());
        self::assertSame(60.0, $bike->getFuelTankSize());
        self::assertSame(4, $bike->getColour());
        self::assertNotNull($bike->getUpdatedBy());
        self::assertSame('rider', $bike->getOwner()->getUsername());
    }

    public function testAVehicleStillNeedsANameOrAModel(): void
    {
        $bike = $this->addBike('rider', null, 'Tracer');
        $rider = $this->browserInEnglish('rider');

        $crawler = $this->correct($rider, $bike, ['bike[nickname]' => '']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Give the vehicle a nickname, or choose its model.', $crawler->filter('form[name="bike"]')->text());
        self::assertSame('Tracer', $this->reload(Bike::class, $bike)->getNickname());
    }

    public function testTheModelIsEnoughOfAName(): void
    {
        $bike = $this->addBike('rider', $this->addModel('Tracer 700', 'Yamaha'), 'My Tracer');
        $rider = $this->browserInEnglish('rider');

        $crawler = $rider->request('GET', '/dashboard/bike/'.$bike->getId().'/edit');
        self::assertNull($crawler->filter('#bike_nickname')->attr('required'), 'the browser lets it be left empty');
        $this->correct($rider, $bike, ['bike[nickname]' => '']);
        self::assertSame(['Vehicle updated.'], $this->flashes($rider));
        self::assertSame('Tracer 700', $this->reload(Bike::class, $bike)->getName());
    }

    public function testThePictureStaysUnlessANewOneIsSent(): void
    {
        $bike = $this->addBike('rider', null, 'Tracer');
        (new \ReflectionProperty(Bike::class, 'pictureFilename'))->setValue($bike, 'tracer-123.jpg');
        $this->entityManager()->flush();

        $rider = $this->browserInEnglish('rider');
        $this->correct($rider, $bike, ['bike[year]' => '2023']);
        self::assertSame(['Vehicle updated.'], $this->flashes($rider));

        $bike = $this->reload(Bike::class, $bike);
        self::assertSame(2023, $bike->getYear());
        self::assertSame('tracer-123.jpg', $bike->getOwnPictureFilename());
    }

    public function testTheReadingAtPurchaseCannotMoveAboveTheLowestOneRecorded(): void
    {
        $bike = $this->addBike('rider', null, 'Tracer');
        $this->addRefueling($bike, 'today -20 days', 10200);
        $this->addService($bike, 'today -10 days', 10400, [$this->addTask('Oil change')]);
        $rider = $this->browserInEnglish('rider');

        $crawler = $this->correct($rider, $bike, ['bike[purchaseOdometer]' => '10201']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            'Odometer at purchase can be at most 10200 km, the lowest reading recorded for this vehicle.',
            $crawler->filter('form[name="bike"]')->text()
        );
        self::assertSame(10000, $this->reload(Bike::class, $bike)->getPurchaseOdometer());

        $this->correct($rider, $bike, ['bike[purchaseOdometer]' => '10200']);
        self::assertSame(['Vehicle updated.'], $this->flashes($rider));
        self::assertSame(10200, $this->reload(Bike::class, $bike)->getPurchaseOdometer());
    }

    public function testDeletingAsksFirstAndSaysWhatGoesWithTheVehicle(): void
    {
        $bike = $this->vehicleWithEverything('rider', 'Tracer');
        $rider = $this->browserInEnglish('rider');

        $crawler = $rider->request('GET', '/dashboard/bike/'.$bike->getId().'/delete');
        self::assertResponseIsSuccessful();
        self::assertSame('Delete vehicle', trim($crawler->filter('h1')->text()));
        self::assertStringContainsString('Tracer', $crawler->filter('.entry__vehicle')->text());
        self::assertSame(
            [
                'Refuellings: 3',
                'Services, with their tasks: 2',
                'Reminders, with what was recorded for them: 1',
                'The changes made to the service plan for this vehicle',
            ],
            $crawler->filter('.vehicle-delete__counts li')->each(static fn ($item): string => trim($item->text()))
        );
        self::assertStringContainsString('This cannot be undone.', $crawler->filter('.form-alert')->text());
        self::assertCount(1, $crawler->filter('form[action="/dashboard/bike/'.$bike->getId().'/delete"][method="post"] input[name="_token"]'));

        // Looking at the page deletes nothing.
        self::assertNotNull($this->reload(Bike::class, $bike));
        self::assertCount(3, $this->entityManager()->getRepository(Refueling::class)->findAll());
    }

    public function testDeletingAVehicleDeletesEverythingRecordedForItAndNothingElse(): void
    {
        $tracer = $this->vehicleWithEverything('rider', 'Tracer');
        $berlingo = $this->vehicleWithEverything('rider', 'Berlingo');
        $vespa = $this->vehicleWithEverything('other-rider', 'Vespa');
        $modelLines = count($this->entityManager()->getRepository(PlanLine::class)->findBy(['bike' => null]));
        self::assertGreaterThan(0, $modelLines);
        self::assertSame([9, 6, 9, 3, 3], $this->rows());

        $rider = $this->browserInEnglish('rider');
        $token = (string) $rider->request('GET', '/dashboard/bike/'.$tracer->getId().'/delete')->filter('input[name="_token"]')->attr('value');
        $rider->request('POST', '/dashboard/bike/'.$tracer->getId().'/delete', ['_token' => $token]);

        self::assertResponseRedirects('/dashboard/bike');
        self::assertSame(['Vehicle deleted, with everything recorded for it.'], $this->flashes($rider));

        $this->entityManager()->clear();
        self::assertNull($this->entityManager()->find(Bike::class, $tracer->getId()));
        self::assertSame([6, 4, 6, 2, 2], $this->rows());
        self::assertCount($modelLines, $this->entityManager()->getRepository(PlanLine::class)->findBy(['bike' => null]));
        self::assertCount(2, $this->entityManager()->getRepository(PlanLine::class)->findBy(['model' => null]));

        // The other vehicles are as they were, chains and latest entries included.
        foreach ([$berlingo, $vespa] as $kept) {
            $kept = $this->entityManager()->find(Bike::class, $kept->getId());
            self::assertCount(3, $kept->getRefuelings());
            self::assertCount(2, $kept->getMaintenances());
            self::assertCount(1, $kept->getReminders());
            self::assertSame(10900, $kept->getLastRefueling()->getOdometer());
            self::assertSame(400, $kept->getLastRefueling()->getDistance());
            self::assertSame(10800, $kept->getLastMaintenance()->getOdometer());
        }

        // The rider's list no longer shows it, and its pages are gone.
        $list = $rider->request('GET', '/dashboard/bike')->filter('body')->text();
        self::assertStringNotContainsString('Tracer', $list);
        self::assertStringContainsString('Berlingo', $list);
        $rider->request('GET', '/dashboard/bike/'.$tracer->getId());
        self::assertResponseStatusCodeSame(404);
    }

    public function testAVehicleWithNothingRecordedCanBeDeleted(): void
    {
        $bike = $this->addBike('rider', null, 'Tracer');
        $rider = $this->browserInEnglish('rider');
        $token = (string) $rider->request('GET', '/dashboard/bike/'.$bike->getId().'/delete')->filter('input[name="_token"]')->attr('value');
        $rider->request('POST', '/dashboard/bike/'.$bike->getId().'/delete', ['_token' => $token]);

        self::assertSame(['Vehicle deleted, with everything recorded for it.'], $this->flashes($rider));
        self::assertCount(0, $this->entityManager()->getRepository(Bike::class)->findAll());
    }

    public function testOnlyTheOwnerCanCorrectOrDeleteAVehicle(): void
    {
        $bike = $this->vehicleWithEverything('rider', 'Tracer');
        $own = $this->addBike('other-rider', null, 'Vespa');

        $other = $this->browserInEnglish('other-rider');
        $other->request('GET', '/dashboard/bike/'.$bike->getId().'/edit');
        self::assertResponseStatusCodeSame(403);
        $other->request('POST', '/dashboard/bike/'.$bike->getId().'/edit', ['bike' => ['nickname' => 'Mine now']]);
        self::assertResponseStatusCodeSame(403);
        $other->request('GET', '/dashboard/bike/'.$bike->getId().'/delete');
        self::assertResponseStatusCodeSame(403);

        // With a token of their own, from the page of their own vehicle.
        $token = (string) $other->request('GET', '/dashboard/bike/'.$own->getId().'/delete')->filter('input[name="_token"]')->attr('value');
        self::assertNotEmpty($token);
        $other->request('POST', '/dashboard/bike/'.$bike->getId().'/delete', ['_token' => $token]);
        self::assertResponseStatusCodeSame(403);

        $anonymous = $this->browser(null);
        $anonymous->request('GET', '/dashboard/bike/'.$bike->getId().'/edit');
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $anonymous->getResponse()->headers->get('Location'));
        $anonymous->request('POST', '/dashboard/bike/'.$bike->getId().'/delete');
        self::assertResponseRedirects();

        $bike = $this->reload(Bike::class, $bike);
        self::assertNotNull($bike);
        self::assertSame('Tracer', $bike->getNickname());
        self::assertSame([3, 2, 3, 1, 1], $this->rows());
    }

    public function testDeletingNeedsTheTokenOfThePage(): void
    {
        $bike = $this->vehicleWithEverything('rider', 'Tracer');
        $rider = $this->browserInEnglish('rider');

        $rider->request('POST', '/dashboard/bike/'.$bike->getId().'/delete', ['_token' => 'made-up']);
        self::assertResponseStatusCodeSame(403);
        $rider->request('POST', '/dashboard/bike/'.$bike->getId().'/delete');
        self::assertResponseStatusCodeSame(403);

        self::assertNotNull($this->reload(Bike::class, $bike));
        self::assertSame([3, 2, 3, 1, 1], $this->rows());
    }

    public function testAPictureThatIsNoLongerUsedIsRemovedFromItsFolderOnly(): void
    {
        $folder = sys_get_temp_dir().'/bikelog-pictures-'.bin2hex(random_bytes(4));
        mkdir($folder.'/bikes', 0777, true);
        file_put_contents($folder.'/bikes/tracer.jpg', 'picture');
        file_put_contents($folder.'/outside.jpg', 'not a vehicle picture');

        try {
            $remover = new VehicleRemover($this->entityManager(), new ReceiptStore($folder.'/receipts'), new PumpPhotoStore($folder.'/pump-photos'), $folder.'/bikes');
            $remover->removePicture('../outside.jpg');
            $remover->removePicture('');
            $remover->removePicture('..');
            $remover->removePicture('missing.jpg');
            self::assertFileExists($folder.'/outside.jpg');
            self::assertFileExists($folder.'/bikes/tracer.jpg');

            $remover->removePicture('tracer.jpg');
            self::assertFileDoesNotExist($folder.'/bikes/tracer.jpg');
            self::assertFileExists($folder.'/outside.jpg');
        } finally {
            @unlink($folder.'/bikes/tracer.jpg');
            @unlink($folder.'/outside.jpg');
            @rmdir($folder.'/bikes');
            @rmdir($folder);
        }
    }

    /**
     * A vehicle on a model with a plan, with three chained refuellings, two
     * maintenance entries (three tasks), a reminder that was done once, and
     * one plan line of its own.
     */
    private function vehicleWithEverything(string $owner, string $nickname): Bike
    {
        $entityManager = $this->entityManager();
        $oil = $entityManager->getRepository(Task::class)->findOneBy(['name' => 'Oil change']) ?? $this->addTask('Oil change');
        $chain = $entityManager->getRepository(Task::class)->findOneBy(['name' => 'Chain']) ?? $this->addTask('Chain');
        $model = $this->addModel('Model of '.$nickname);
        $this->addModelLine($model, $oil, 10000);

        $bike = $this->addBike($owner, $model, $nickname);
        $this->addRefueling($bike, 'today -30 days', 10200, 12);
        $this->addRefueling($bike, 'today -20 days', 10500, 15);
        $this->addRefueling($bike, 'today -10 days', 10900, 20);
        $this->addService($bike, 'today -25 days', 10300, [$oil, $chain]);
        $this->addService($bike, 'today -12 days', 10800, [$chain]);

        $reminder = $this->addReminder($bike, 'Registration', 'today +20 days', null, 12);
        $done = new ReminderDoneCommand();
        $done->date = new \DateTimeImmutable('today -1 day');
        $done->cost = 35;
        $done->nextDueDate = new \DateTimeImmutable('today +1 year');
        $reminder->markDone($done, $bike->getOwner());

        $line = new PlanLineCommand();
        $line->task = $chain;
        $line->distance = 800;
        $entityManager->persist($bike->createPlanLine($line, $bike->getOwner()));
        $entityManager->flush();

        return $bike;
    }

    /**
     * How many refuellings, maintenance entries, their tasks, reminders and reminder events there are.
     *
     * @return list<int>
     */
    private function rows(): array
    {
        $entityManager = $this->entityManager();

        return array_map(
            static fn (string $class): int => $entityManager->getRepository($class)->count([]),
            [Refueling::class, Maintenance::class, MaintenanceTask::class, Reminder::class, ReminderEvent::class]
        );
    }

    /**
     * @param array<string, string> $values
     */
    private function correct(KernelBrowser $client, Bike $bike, array $values)
    {
        $crawler = $client->request('GET', '/dashboard/bike/'.$bike->getId().'/edit');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="bike"]')->form();
        foreach ($values as $field => $value) {
            $form[$field] = $value;
        }

        return $client->submit($form);
    }
}
