<?php

namespace App\Tests\Controller;

use App\Entity\Bike\Bike;
use App\Entity\Maintenance\Maintenance;
use App\Entity\Workshop\CreateWorkshopCommand;
use App\Tests\Support\CatalogueWebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Saving says that it worked, and "Add maintenance" works without a vehicle
 * chosen first: it asks which one.
 */
class SaveConfirmationTest extends CatalogueWebTestCase
{
    public function testAddMaintenanceAsksWhichVehicleWhenThereIsMoreThanOne(): void
    {
        $rider = $this->english('rider');

        // Nothing to log maintenance on yet: on to adding a vehicle, with the reason.
        $rider->request('GET', '/dashboard/maintenance/new');
        self::assertResponseRedirects('/dashboard/bike/new');
        self::assertSame(['Add a vehicle first; maintenance is always recorded on one.'], $this->flashes($rider));

        // One vehicle: there is nothing to choose.
        $tracer = $this->addBike('rider', null, 'Tracer');
        $rider->request('GET', '/dashboard/maintenance/new');
        self::assertResponseRedirects('/dashboard/maintenance/new/'.$tracer->getId());

        // Several: the page asks, and offers the rider's own vehicles only.
        $car = $this->addBike('rider', null, 'Berlingo');
        $this->addBike('other-rider', null, 'Vespa');
        $crawler = $rider->request('GET', '/dashboard/maintenance/new');
        self::assertResponseIsSuccessful();
        self::assertSame('Which vehicle?', trim($crawler->filter('h1')->text()));
        self::assertSame(
            ['/dashboard/maintenance/new/'.$car->getId(), '/dashboard/maintenance/new/'.$tracer->getId()],
            $crawler->filter('.vehicle-choice__item')->each(static fn ($link): string => (string) $link->attr('href'))
        );
        self::assertStringNotContainsString('Vespa', $crawler->filter('.vehicle-choice')->text());

        // The button on the list of maintenance leads there, with no vehicle filtered.
        $crawler = $rider->request('GET', '/dashboard/maintenance');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('a[href="/dashboard/maintenance/new"]'));
    }

    public function testSavingAVehicleSaysSo(): void
    {
        $rider = $this->english('rider');
        $crawler = $rider->request('GET', '/dashboard/bike/new');
        self::assertResponseIsSuccessful();

        $rider->submit($crawler->filter('form[name="bike"]')->form(), [
            'bike[kind]' => 'car',
            'bike[model]' => '',
            'bike[nickname]' => 'Family car',
            'bike[purchaseDate]' => '1. 3. 2020',
            'bike[purchasePrice]' => '5000',
            'bike[purchaseOdometer]' => '120000',
            'bike[year]' => '2012',
            'bike[vin]' => '',
            'bike[fuelTanksize]' => '60',
        ]);

        self::assertSame(['Vehicle added.'], $this->flashes($rider));
        self::assertCount(1, $this->entityManager()->getRepository(Bike::class)->findAll());
    }

    public function testSavingARefuellingSaysSoAndWhatTheTankCameTo(): void
    {
        $bike = $this->addBike('rider', null, 'Tracer');
        $rider = $this->english('rider');

        // The first fill-up has nothing before it to measure from.
        $this->refuel($rider, $bike, '1. 6. 2026', 10200, '12');
        self::assertSame(['Refuelling saved.'], $this->flashes($rider));

        // 15 litres over 300 km.
        $this->refuel($rider, $bike, '8. 6. 2026', 10500, '15');
        self::assertSame(['Refuelling saved. This tank: 5 l/100 km.'], $this->flashes($rider));

        // The list shows the dates the way they were typed.
        $list = $rider->request('GET', '/dashboard/refueling?bike='.$bike->getId())->filter('table')->text();
        self::assertStringContainsString('8. 6. 2026', $list);
        self::assertStringContainsString('1. 6. 2026', $list);
    }

    public function testSavingMaintenanceSaysSo(): void
    {
        $bike = $this->addBike('rider', null, 'Tracer');
        $task = $this->addTask('Oil change');
        $owner = $bike->getOwner();
        $command = new CreateWorkshopCommand();
        $command->name = 'Home garage';
        $workshop = $owner->createWorkshop($command);
        $workshop->addClient($owner, $owner);
        $this->save($workshop);

        $rider = $this->english('rider');
        $crawler = $rider->request('GET', '/dashboard/maintenance/new/'.$bike->getId());
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form')->form();
        $values = $form->getPhpValues();
        $name = (string) array_key_first($values);
        $values[$name] = [
            'workshop' => (string) $workshop->getId(),
            'bike' => (string) $bike->getId(),
            'date' => '5. 6. 2026',
            'odometer' => '10400',
            'spentTime' => '1',
            'unspecifiedCosts' => '0',
            'maintenanceTaskCommands' => [['task' => (string) $task->getId(), 'cost' => '25']],
        ] + $values[$name];

        $rider->request($form->getMethod(), $form->getUri(), $values);

        self::assertSame(['Maintenance saved.'], $this->flashes($rider));
        $saved = $this->entityManager()->getRepository(Maintenance::class)->findAll();
        self::assertCount(1, $saved);
        self::assertSame('2026-06-05', $saved[0]->getDate()->format('Y-m-d'));
    }

    /**
     * A browser signed in as the user, reading the pages in English.
     */
    private function english(string $username): KernelBrowser
    {
        $client = $this->browser($username);
        $client->request('GET', '/dashboard?_locale=en');
        self::assertResponseIsSuccessful();

        return $client;
    }

    private function refuel(KernelBrowser $client, Bike $bike, string $date, int $odometer, string $litres): void
    {
        $crawler = $client->request('GET', '/dashboard/refueling/new/'.$bike->getId());
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form')->form();
        $form['refueling[datetime]'] = $date;
        $form['refueling[odometer]'] = (string) $odometer;
        $form['refueling[fuelQuantity]'] = $litres;
        $form['refueling[price]'] = '20';
        $form['refueling[isTankFull]']->tick();
        $form['refueling[isNotBreakingContinuum]']->tick();
        $client->submit($form);
    }
}
