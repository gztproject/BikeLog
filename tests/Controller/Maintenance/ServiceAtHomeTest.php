<?php

namespace App\Tests\Controller\Maintenance;

use App\Entity\Bike\Bike;
use App\Entity\Maintenance\Maintenance;
use App\Entity\Workshop\Workshop;
use App\Tests\Support\CatalogueWebTestCase;

/**
 * A service without a workshop was done at home. Nobody has to add a workshop
 * for it.
 */
final class ServiceAtHomeTest extends CatalogueWebTestCase
{
    private string $bike;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bike = (string) $this->addBike('rider', null, 'Tracer')->getId();
    }

    public function testAServiceIsRecordedWithoutAnyWorkshop(): void
    {
        $rider = $this->browserInEnglish('rider');
        $page = $rider->request('GET', '/dashboard/maintenance/new/'.$this->bike);
        self::assertResponseIsSuccessful();
        self::assertSame(['At home (no workshop)'], $page->filter('select[name="maintenance[workshop]"] option')->each(static fn ($option): string => $option->text()));
        $form = $page->filter('form[name="maintenance"]')->form();
        $form['maintenance[odometer]'] = '11000';
        $form['maintenance[unspecifiedCosts]'] = '12';
        $rider->submit($form);
        self::assertSame(['Service saved.'], $this->flashes($rider));

        $service = $this->entityManager()->getRepository(Maintenance::class)->findOneBy([]);
        self::assertNull($service->getWorkshop());
        self::assertSame(0, $this->entityManager()->getRepository(Workshop::class)->count([]));
        foreach (['/dashboard/maintenance/'.$service->getId(), '/dashboard/maintenance', '/dashboard/bike/'.$this->bike.'/services', '/dashboard/bike/'.$this->bike.'/book'] as $url) {
            $text = $rider->request('GET', $url)->filter('main')->text();
            self::assertResponseIsSuccessful($url);
            self::assertStringContainsString('11,000', $text, $url);
        }
        foreach (['/dashboard/maintenance/'.$service->getId(), '/dashboard/maintenance', '/dashboard/bike/'.$this->bike.'/book'] as $url) {
            self::assertStringContainsString('At home', $rider->request('GET', $url)->filter('main')->text(), $url);
        }
        $rider->request('GET', '/dashboard/bike/'.$this->bike.'/export/services');
        self::assertResponseIsSuccessful();
    }

    /**
     * The page with the services also says how each part was looked after, and a
     * workshop that the vehicle is shared with sees its services as well.
     */
    public function testEveryPageOfTheVehicleShowsATaskThatWasDoneAtHome(): void
    {
        $bike = $this->reload(Bike::class, $this->bike);
        $oil = $this->addTask('Replace engine oil', $this->addComponent('Oil system'));
        $this->addService($bike, 'today -10 days', 11000, [$oil]);
        $this->addService($bike, 'today -5 days', 12000, [$oil]);
        $this->entityManager()->getConnection()->executeStatement('UPDATE maintenance SET workshop_id = NULL');

        $rider = $this->browserInEnglish('rider');
        foreach (['/dashboard', '/dashboard/maintenance', ...array_map(fn (string $page): string => '/dashboard/bike/'.$this->bike.$page, ['', '/fuel', '/services', '/service-plan', '/details', '/book', '/export/services', '/edit', '/delete'])] as $url) {
            $rider->request('GET', $url);
            self::assertResponseIsSuccessful($url);
        }
        self::assertStringContainsString('Oil system', $rider->request('GET', '/dashboard/bike/'.$this->bike.'/services')->filter('main')->text());
    }

    public function testHomeIsChosenUntilTheRiderChoosesAWorkshopAndCanBeChosenLater(): void
    {
        $this->addService($this->reload(Bike::class, $this->bike), 'today -10 days', 11000, []);
        $service = $this->entityManager()->getRepository(Maintenance::class)->findOneBy([]);
        $rider = $this->browserInEnglish('rider');

        $new = $rider->request('GET', '/dashboard/maintenance/new/'.$this->bike);
        self::assertSame(['At home (no workshop)', 'Home garage'], $new->filter('select[name="maintenance[workshop]"] option')->each(static fn ($option): string => $option->text()));
        self::assertSame('', $new->filter('form[name="maintenance"]')->form()['maintenance[workshop]']->getValue());
        self::assertCount(0, $new->filter('form[name="maintenance"]')->selectLink('Add workshop'));

        $form = $rider->request('GET', '/dashboard/maintenance/'.$service->getId().'/edit')->filter('form[name="maintenance"]')->form();
        self::assertSame((string) $service->getWorkshop()->getId(), $form['maintenance[workshop]']->getValue());
        $form['maintenance[workshop]']->select('');
        $rider->submit($form);
        self::assertSame(['Service updated.'], $this->flashes($rider));
        self::assertNull($this->reload(Maintenance::class, $service)->getWorkshop());
    }
}
