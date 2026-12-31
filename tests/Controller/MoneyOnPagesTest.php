<?php

namespace App\Tests\Controller;

use App\Entity\Bike\Bike;
use App\Entity\Maintenance\Maintenance;
use App\Entity\MaintenanceTask\MaintenanceTask;
use App\Tests\Support\CatalogueWebTestCase;

/**
 * Amounts as a rider sees them: euros with cents, on the pages and in the
 * fields, and a comma is as good as a point when typing one.
 */
class MoneyOnPagesTest extends CatalogueWebTestCase
{
    private Bike $bike;
    private Maintenance $maintenance;

    protected function setUp(): void
    {
        parent::setUp();

        // Bought at 10,000 km, serviced ten days ago.
        $this->bike = $this->addBike('rider', null, 'Tracer');
        $this->addService($this->bike, 'today -10 days', 10300, [$this->addTask('Oil change')]);

        $this->maintenance = $this->entityManager()->getRepository(Maintenance::class)->findOneBy(['bike' => $this->bike]);
        $this->entityManager()->getConnection()->executeStatement('UPDATE maintenance_task SET cost = 1514.5');
        $this->entityManager()->clear();
    }

    public function testATaskIsShownWithItsCents(): void
    {
        $client = $this->browserInEnglish('rider');

        $client->request('GET', '/dashboard/maintenance/'.$this->maintenance->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table', "1,514.50\u{00A0}€");

        $client->request('GET', '/dashboard/maintenance?bike='.$this->bike->getId());
        self::assertSelectorTextContains('tr.maintenance-main', "1,514.50\u{00A0}€");

        $client->request('GET', '/dashboard/bike');
        self::assertStringContainsString("1,514.50\u{00A0}€", (string) $client->getResponse()->getContent());
        self::assertStringNotContainsString('EUR', (string) $client->getResponse()->getContent());
    }

    public function testAFieldShowsCentsAndTakesACommaInSlovenian(): void
    {
        $client = $this->browser('rider');
        $url = '/dashboard/maintenance/'.$this->maintenance->getId().'/edit';

        $crawler = $client->request('GET', $url.'?_locale=sl');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="maintenance"]')->form();
        self::assertSame('1514,50', $form['maintenance[maintenanceTaskCommands][0][cost]']->getValue());
        self::assertSame('0,00', $form['maintenance[unspecifiedCosts]']->getValue());

        foreach (['14,75' => 14.75, '15.25' => 15.25] as $typed => $stored) {
            $crawler = $client->request('GET', $url);
            $form = $crawler->filter('form[name="maintenance"]')->form();
            $form['maintenance[maintenanceTaskCommands][0][cost]'] = $typed;
            $client->submit($form);
            self::assertResponseRedirects();

            $this->entityManager()->clear();
            $task = $this->entityManager()->getRepository(MaintenanceTask::class)->findOneBy(['maintenance' => $this->maintenance->getId()]);
            self::assertEqualsWithDelta($stored, $task->getCost(), 0.0001, $typed);
        }
    }
}
