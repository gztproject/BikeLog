<?php

namespace App\Tests\Controller\Maintenance;

use App\Entity\Bike\Bike;
use App\Entity\Maintenance\Maintenance;
use App\Entity\MaintenanceTask\MaintenanceTask;
use App\Entity\Task\Task;
use App\Entity\Workshop\Workshop;
use App\Tests\Support\CatalogueWebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * A maintenance entry and its tasks can be corrected and deleted by the owner
 * of the vehicle, and the vehicle keeps knowing which entry is the latest.
 */
class MaintenanceEditDeleteTest extends CatalogueWebTestCase
{
    private Bike $bike;
    private Task $oil;
    private Task $chain;
    private Task $brakes;
    private Maintenance $earlier;
    private Maintenance $later;

    protected function setUp(): void
    {
        $this->enforceForeignKeys();
        parent::setUp();

        // Bought at 10,000 km; an oil and chain service, and brakes twenty days later.
        $this->bike = $this->addBike('rider', null, 'Tracer');
        $this->oil = $this->addTask('Oil change');
        $this->chain = $this->addTask('Chain');
        $this->brakes = $this->addTask('Brake pads');
        $this->addService($this->bike, 'today -30 days', 10300, [$this->oil, $this->chain]);
        $this->addService($this->bike, 'today -10 days', 10800, [$this->brakes]);

        $entries = $this->entityManager()->getRepository(Maintenance::class)->findBy([], ['odometer' => 'ASC']);
        self::assertCount(2, $entries);
        [$this->earlier, $this->later] = $entries;
    }

    public function testEachEntryInAListOpensItsPageWhereItCanBeEditedAndDeleted(): void
    {
        $rider = $this->browserInEnglish('rider');
        foreach (['/dashboard/maintenance', '/dashboard/maintenance?bike='.$this->bike->getId(), '/dashboard/bike/'.$this->bike->getId().'/services'] as $url) {
            $crawler = $rider->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            self::assertSame(
                ['/dashboard/maintenance/'.$this->later->getId(), '/dashboard/maintenance/'.$this->earlier->getId()],
                $crawler->filter('.service-log__open')->each(static fn ($link): string => (string) $link->attr('href')),
                $url
            );
            self::assertCount(0, $crawler->filter('.service-log form, .service-log button'), 'nothing in the list deletes by a slip of the thumb');
        }

        foreach ([$this->earlier, $this->later] as $maintenance) {
            $crawler = $rider->request('GET', '/dashboard/maintenance/'.$maintenance->getId());
            self::assertResponseIsSuccessful();
            self::assertCount(1, $crawler->filter('a[href="/dashboard/maintenance/'.$maintenance->getId().'/edit"]'));
            $delete = $crawler->filter('form[action="/dashboard/maintenance/'.$maintenance->getId().'/delete"]');
            self::assertCount(1, $delete);
            self::assertCount(1, $delete->filter('input[name="_token"]'));
            self::assertStringContainsString('Delete this service and its tasks?', (string) $delete->attr('data-confirm'));
        }
    }

    public function testTheEditPageShowsWhatWasRecorded(): void
    {
        $rider = $this->browserInEnglish('rider');
        $crawler = $rider->request('GET', $this->editUrl($this->earlier));
        self::assertResponseIsSuccessful();

        self::assertSame('Edit service', trim($crawler->filter('h1')->text()));
        self::assertStringContainsString('Tracer', $crawler->filter('.entry__vehicle')->text());

        $values = $this->values($crawler);
        self::assertSame($this->day('today -30 days'), $values['date']);
        self::assertSame('10300', $values['odometer']);
        self::assertSame((string) $this->earlier->getWorkshop()->getId(), $values['workshop']);
        self::assertArrayNotHasKey('bike', $values, 'A correction stays with its vehicle.');
        self::assertEqualsCanonicalizing(
            [(string) $this->oil->getId(), (string) $this->chain->getId()],
            array_column($values['maintenanceTaskCommands'], 'task')
        );
        self::assertSame(['10.00', '10.00'], array_column($values['maintenanceTaskCommands'], 'cost'));

        // What was done is ticked, and each task keeps the place it has in the form.
        self::assertEqualsCanonicalizing(
            ['maintenance[maintenanceTaskCommands][0][task]', 'maintenance[maintenanceTaskCommands][1][task]'],
            $crawler->filter('input[data-job][checked]')->each(static fn ($box): string => (string) $box->attr('name'))
        );
    }

    public function testCorrectingAnEntryChangesItAndItsTasks(): void
    {
        $rider = $this->browserInEnglish('rider');
        $crawler = $rider->request('GET', $this->editUrl($this->earlier));
        $values = $this->values($crawler);
        $oilPlace = array_search((string) $this->oil->getId(), array_column($values['maintenanceTaskCommands'], 'task'), true);
        $oilRow = $this->taskRow($this->earlier, $this->oil);

        // The oil change cost more, the chain was not done after all, the brakes were.
        $this->post($rider, $crawler, [
            'date' => $this->day('today -28 days'),
            'odometer' => '10350',
            'spentTime' => '2.5',
            'unspecifiedCosts' => '7',
            'maintenanceTaskCommands' => [
                $oilPlace => ['task' => (string) $this->oil->getId(), 'cost' => '33'],
                2 => ['task' => (string) $this->brakes->getId(), 'cost' => '5'],
            ],
        ]);

        self::assertResponseRedirects('/dashboard/maintenance/'.$this->earlier->getId());
        self::assertSame(['Service updated.'], $this->flashes($rider));

        $earlier = $this->reload(Maintenance::class, $this->earlier);
        self::assertSame((new \DateTime('today -28 days'))->format('Y-m-d'), $earlier->getDate()->format('Y-m-d'));
        self::assertSame(10350, $earlier->getOdometer());
        self::assertSame(2.5, (float) $earlier->getSpentTime());
        self::assertSame(7.0, (float) $earlier->getUnspecifiedCosts());
        self::assertNotNull($earlier->getUpdatedBy());

        $recorded = [];
        foreach ($earlier->getMaintenanceTasks() as $row) {
            $recorded[$row->getTask()->getName()] = (float) $row->getCost();
        }
        ksort($recorded);
        self::assertSame(['Brake pads' => 5.0, 'Oil change' => 33.0], $recorded);
        self::assertSame(45.0, $earlier->getTotalCost());

        // The oil change is the row it was, corrected; the chain row is gone from the database.
        self::assertSame((string) $oilRow->getId(), (string) $this->taskRow($earlier, $this->oil)->getId());
        self::assertCount(3, $this->entityManager()->getRepository(MaintenanceTask::class)->findAll());
        self::assertCount(1, $this->reload(Maintenance::class, $this->later)->getMaintenanceTasks());
    }

    public function testNotesAndWordsAreCorrectedAndWhatIsLeftAloneStaysAsItWas(): void
    {
        $oilRow = $this->taskRow($this->earlier, $this->oil);
        $chainRow = $this->taskRow($this->earlier, $this->chain);
        (new \ReflectionProperty(MaintenanceTask::class, 'comment'))->setValue($chainRow, 'DID 525');
        $this->entityManager()->flush();
        $rider = $this->browserInEnglish('rider');

        $crawler = $rider->request('GET', $this->editUrl($this->earlier));
        $commands = $this->values($crawler)['maintenanceTaskCommands'];
        $places = array_flip(array_column($commands, 'task'));
        self::assertSame('DID 525', $commands[$places[(string) $this->chain->getId()]]['comment']);
        // The oil change turns out to have been something else, which is no task.
        $commands[$places[(string) $this->oil->getId()]] = ['task' => '', 'cost' => '10', 'comment' => 'Topped up the oil'];
        $this->post($rider, $crawler, ['maintenanceTaskCommands' => $commands]);
        self::assertSame(['Service updated.'], $this->flashes($rider));

        $this->entityManager()->clear();
        $rows = $this->entityManager()->getRepository(MaintenanceTask::class);
        $oil = $rows->find($oilRow->getId());
        self::assertSame([null, 'Topped up the oil'], [$oil->getTask(), $oil->getDescription()]);
        self::assertNotNull($oil->getUpdatedBy());
        $chain = $rows->find($chainRow->getId());
        self::assertSame(['Chain', 'DID 525', null], [$chain->getTask()->getName(), $chain->getNote(), $chain->getUpdatedBy()]);

        // On the next correction the words are there to be changed, and a note can be taken away.
        $crawler = $rider->request('GET', $this->editUrl($this->earlier));
        $values = $this->values($crawler);
        self::assertSame('Topped up the oil', $crawler->filter('.job--other [data-note]')->attr('value'));
        foreach ($values['maintenanceTaskCommands'] as $place => $command) {
            $values['maintenanceTaskCommands'][$place]['comment'] = '' === $command['task'] ? 'Changed the oil' : '';
        }
        $this->post($rider, $crawler, ['maintenanceTaskCommands' => $values['maintenanceTaskCommands']]);
        self::assertSame(['Service updated.'], $this->flashes($rider));
        $this->entityManager()->clear();
        self::assertSame('Changed the oil', $rows->find($oilRow->getId())->getDescription());
        self::assertSame('', $rows->find($chainRow->getId())->getNote());
    }

    public function testAnOdometerThatDoesNotFitBetweenTheOtherEntriesIsRefused(): void
    {
        // A refuelling between the two entries counts as well.
        $this->addRefueling($this->bike, 'today -20 days', 10500);
        $rider = $this->browserInEnglish('rider');

        $crawler = $rider->request('GET', $this->editUrl($this->earlier));
        $crawler = $this->post($rider, $crawler, ['odometer' => '10600']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            'Odometer can be at most 10500 km, the reading recorded on '.$this->day('today -20 days').'.',
            $crawler->filter('.field--wrong .form-error-list')->text()
        );

        $crawler = $rider->request('GET', $this->editUrl($this->later));
        $crawler = $this->post($rider, $crawler, ['odometer' => '10400']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            'Odometer must be at least 10500 km, the reading recorded on '.$this->day('today -20 days').'.',
            $crawler->filter('.field--wrong .form-error-list')->text()
        );

        $crawler = $rider->request('GET', $this->editUrl($this->earlier));
        $crawler = $this->post($rider, $crawler, ['odometer' => '9999']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Odometer must be at least 10000 km, the reading at purchase.', $crawler->filter('.field--wrong .form-error-list')->text());

        self::assertSame(10300, $this->reload(Maintenance::class, $this->earlier)->getOdometer());
        self::assertSame(10800, $this->entityManager()->find(Maintenance::class, $this->later->getId())->getOdometer());
    }

    public function testMovingAnEntryToALaterDayMakesItTheLatest(): void
    {
        self::assertSame((string) $this->later->getId(), (string) $this->reload(Bike::class, $this->bike)->getLastMaintenance()->getId());

        $rider = $this->browserInEnglish('rider');
        $crawler = $rider->request('GET', $this->editUrl($this->earlier));
        $this->post($rider, $crawler, ['date' => $this->day('today -2 days'), 'odometer' => '11000']);
        self::assertSame(['Service updated.'], $this->flashes($rider));

        $bike = $this->reload(Bike::class, $this->bike);
        self::assertSame((string) $this->earlier->getId(), (string) $bike->getLastMaintenance()->getId());
        self::assertSame(11000, $bike->getOdometer());
        self::assertSame(11000, $bike->getLastTaskOdometer($this->entityManager()->find(Task::class, $this->oil->getId())));
    }

    public function testTheWorkshopAnEntryWasRecordedAtStaysOnOffer(): void
    {
        // The rider is no longer a client there.
        $workshop = $this->entityManager()->find(Workshop::class, $this->earlier->getWorkshop()->getId());
        $workshop->getClients()->clear();
        $this->entityManager()->flush();

        $rider = $this->browserInEnglish('rider');
        $crawler = $rider->request('GET', $this->editUrl($this->earlier));
        self::assertResponseIsSuccessful();
        $selected = $crawler->filter('select[name="maintenance[workshop]"] option[selected]');
        self::assertCount(1, $selected);
        self::assertSame((string) $workshop->getId(), $selected->attr('value'));

        $this->post($rider, $crawler, ['spentTime' => '3']);
        self::assertSame(['Service updated.'], $this->flashes($rider));
        self::assertSame((string) $workshop->getId(), (string) $this->reload(Maintenance::class, $this->earlier)->getWorkshop()->getId());
    }

    public function testDeletingAnEntryTakesItsTasksAndMovesTheLatestBack(): void
    {
        $rider = $this->browserInEnglish('rider');
        $this->delete($rider, $this->later);

        self::assertResponseRedirects('/dashboard/maintenance?bike='.$this->bike->getId());
        self::assertSame(['Service deleted.'], $this->flashes($rider));

        $this->entityManager()->clear();
        self::assertNull($this->entityManager()->find(Maintenance::class, $this->later->getId()));
        self::assertCount(1, $this->entityManager()->getRepository(Maintenance::class)->findAll());
        self::assertCount(2, $this->entityManager()->getRepository(MaintenanceTask::class)->findAll());

        $bike = $this->entityManager()->find(Bike::class, $this->bike->getId());
        self::assertSame((string) $this->earlier->getId(), (string) $bike->getLastMaintenance()->getId());
        self::assertSame(10300, $bike->getOdometer());
        self::assertSame(0, $bike->getLastTaskOdometer($this->entityManager()->find(Task::class, $this->brakes->getId())));

        // The last one too: nothing is left, and the tasks themselves are still in the catalogue.
        $this->delete($rider, $this->earlier);
        self::assertSame(['Service deleted.'], $this->flashes($rider));

        $bike = $this->reload(Bike::class, $this->bike);
        self::assertNull($bike->getLastMaintenance());
        self::assertCount(0, $bike->getMaintenances());
        self::assertSame(10000, $bike->getOdometer());
        self::assertCount(0, $this->entityManager()->getRepository(MaintenanceTask::class)->findAll());
        self::assertCount(3, $this->entityManager()->getRepository(Task::class)->findAll());
    }

    public function testToAnyoneElseTheEntryDoesNotExist(): void
    {
        $other = $this->browserInEnglish('other-rider');
        $other->request('GET', $this->editUrl($this->earlier));
        self::assertResponseStatusCodeSame(404);
        $other->request('POST', $this->editUrl($this->earlier), ['maintenance' => ['odometer' => '10301']]);
        self::assertResponseStatusCodeSame(404);

        // With a token of their own, from an entry of their own.
        $ownBike = $this->addBike('other-rider', null, 'Vespa');
        $this->addService($ownBike, 'today -3 days', 10100, [$this->entityManager()->find(Task::class, $this->oil->getId())]);
        $other = $this->browserInEnglish('other-rider');
        $list = $other->request('GET', '/dashboard/maintenance?bike='.$ownBike->getId());
        $token = (string) $other->click($list->filter('.service-log__open')->link())->filter('form[action$="/delete"] input[name="_token"]')->attr('value');
        self::assertNotEmpty($token);
        $other->request('POST', '/dashboard/maintenance/'.$this->earlier->getId().'/delete', ['_token' => $token]);
        self::assertResponseStatusCodeSame(404);

        $anonymous = $this->browser(null);
        $anonymous->request('GET', $this->editUrl($this->earlier));
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $anonymous->getResponse()->headers->get('Location'));
        $anonymous->request('POST', '/dashboard/maintenance/'.$this->earlier->getId().'/delete');
        self::assertResponseRedirects();

        $earlier = $this->reload(Maintenance::class, $this->earlier);
        self::assertNotNull($earlier);
        self::assertSame(10300, $earlier->getOdometer());
        self::assertCount(2, $earlier->getMaintenanceTasks());
    }

    public function testDeletingNeedsTheTokenOfThePageAndAPost(): void
    {
        $rider = $this->browserInEnglish('rider');
        $rider->request('POST', '/dashboard/maintenance/'.$this->earlier->getId().'/delete', ['_token' => 'made-up']);
        self::assertResponseStatusCodeSame(403);
        $rider->request('POST', '/dashboard/maintenance/'.$this->earlier->getId().'/delete');
        self::assertResponseStatusCodeSame(403);
        $rider->request('GET', '/dashboard/maintenance/'.$this->earlier->getId().'/delete');
        self::assertResponseStatusCodeSame(405);

        self::assertNotNull($this->reload(Maintenance::class, $this->earlier));
        self::assertCount(3, $this->entityManager()->getRepository(MaintenanceTask::class)->findAll());
    }

    private function editUrl(Maintenance $maintenance): string
    {
        return '/dashboard/maintenance/'.$maintenance->getId().'/edit';
    }

    private function day(string $when): string
    {
        return (new \DateTime($when))->format('j. n. Y');
    }

    /**
     * What the form of the page would send as it stands.
     *
     * @return array<string, mixed>
     */
    private function values($crawler): array
    {
        return $crawler->filter('form[name="maintenance"]')->form()->getPhpValues()['maintenance'];
    }

    /**
     * Sends the form of the page with the given fields changed. The tasks, when given, replace the ones on the form.
     *
     * @param array<string, mixed> $changes
     */
    private function post(KernelBrowser $client, $crawler, array $changes)
    {
        $form = $crawler->filter('form[name="maintenance"]')->form();
        $values = $form->getPhpValues();
        $values['maintenance'] = $changes + $values['maintenance'];

        return $client->request($form->getMethod(), $form->getUri(), $values);
    }

    private function delete(KernelBrowser $client, Maintenance $maintenance): void
    {
        $crawler = $client->request('GET', '/dashboard/maintenance/'.$maintenance->getId());
        self::assertResponseIsSuccessful();
        $token = (string) $crawler->filter('form[action="/dashboard/maintenance/'.$maintenance->getId().'/delete"] input[name="_token"]')->attr('value');
        $client->request('POST', '/dashboard/maintenance/'.$maintenance->getId().'/delete', ['_token' => $token]);
    }

    private function taskRow(Maintenance $maintenance, Task $task): MaintenanceTask
    {
        foreach ($maintenance->getMaintenanceTasks() as $row) {
            if ((string) $row->getTask()->getId() === (string) $task->getId()) {
                return $row;
            }
        }

        self::fail('The entry has no such task.');
    }
}
